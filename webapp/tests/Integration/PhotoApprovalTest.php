<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/JpegFixture.php';
require_once __DIR__ . '/../Support/TesztKepkonyvtarPhoto.php';

/**
 * #946: a feltöltött kép jóváhagyás előtt sehol nem jelenhet meg.
 *
 * Eddig bárki feltölthetett bejelentkezés nélkül (webes űrlap, /api/vN/upload), és a kép
 * azonnal kint volt: templomoldal, API, sqlite-export, nyitólap. Mostantól csak annak a
 * képe jelenik meg azonnal, akinek írási joga van a templomhoz. Minden más jóváhagyásra
 * vár, a fájlja `.fuggo` néven, amit az Apache nem ad ki.
 *
 * Tranzakcióban fut, ideiglenes képkönyvtárral (TesztKepkonyvtarPhoto).
 */
final class PhotoApprovalTest extends TestCase {

    private int $ehmId;
    private int $szuloId;
    private int $churchId;
    private string $gyoker;
    /** A bootstrap ide vendéget tesz, és a kérés-tömbökre is számít: vissza kell tenni. */
    private array $elozo = [];
    /** @var string[] a feltöltésre szánt ideiglenes fájlok, ha a feltöltés nem vitte el őket */
    private array $ideiglenesek = [];

    protected function setUp(): void {
        $this->elozo = [
            'user' => $GLOBALS['user'] ?? null,
            'request' => $_REQUEST,
            'post' => $_POST,
            'metodus' => $_SERVER['REQUEST_METHOD'] ?? null,
        ];
        DB::beginTransaction();

        $this->ehmId = (int) DB::table('egyhazmegye')->insertGetId(['nev' => 'Teszt egyházmegye 946', 'felelos' => '']);
        $this->szuloId = $this->templom('Teszt plébánia 946');
        $this->churchId = $this->templom('Teszt fília 946');
        DB::table('church_relationships')->insert([
            'parent_church_id' => $this->szuloId,
            'child_church_id' => $this->churchId,
        ]);

        $this->gyoker = sys_get_temp_dir() . '/miserend-946-' . bin2hex(random_bytes(6));
        mkdir($this->gyoker, 0775, true);
        TesztKepkonyvtarPhoto::$gyoker = $this->gyoker;

        // A Photo::uploadFile() ezt megköveteli.
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }

    protected function tearDown(): void {
        DB::rollBack();
        $this->torol($this->gyoker);
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        foreach ($this->ideiglenesek as $fajl) {
            if (is_file($fajl)) @unlink($fajl);
        }
        $GLOBALS['user'] = $this->elozo['user'];
        $_REQUEST = $this->elozo['request'];
        $_POST = $this->elozo['post'];
        if ($this->elozo['metodus'] === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->elozo['metodus'];
        }
        \Csrf::reset();
    }

    /** Ami az állapotot elfelejti megadni, rejtett képet hoz létre, nem nyilvánosat. */
    public function testARowInsertedWithoutStatusIsHidden(): void {
        $id = $this->sor(null);

        self::assertSame('pending', DB::table('photos')->where('id', $id)->value('status'));
        self::assertNotContains($id, $this->nyilvanosKepek());
    }

    /**
     * A LÉNYEG: függő kép egyik nyilvános kimeneten sincs — templomoldal (és og:image,
     * gyűjtőoldal, sqlite `kep`), térkép-végpont, nyitólap, sqlite `kepek`. A szerkesztő
     * viszont látja, elöl.
     */
    public function testOnlyApprovedPhotosReachThePublicOutputs(): void {
        $jo = $this->sor('approved');
        $fuggo = $this->sor('pending');
        $templom = \Eloquent\Church::find($this->churchId);

        self::assertSame([$jo], self::idk($templom->photos));
        self::assertSame([$fuggo, $jo], self::idk($templom->allPhotos), 'a szerkesztő mindet látja, a függőt elöl');
        self::assertSame([$fuggo], self::idk($templom->pendingPhotos));
        self::assertTrue($templom->hasPendingPhotos);

        // A térkép-végpont (ajax/churchesinbbox) előtöltéssel kéri.
        $elotoltve = \Eloquent\Church::where('id', $this->churchId)->with('photos')->first();
        self::assertSame([$jo], self::idk($elotoltve->photos));

        // A nyitólap véletlen képe (html/home.php).
        self::assertSame([$jo], self::idk(\Eloquent\Photo::approved()->big()->vertical()->where('flag', 'i')
            ->where('church_id', $this->churchId)->get()));

        // Az sqlite-export `kepek` táblája.
        self::assertSame([$jo], self::idk(\Api\Sqlite::kepekForras()->where('church_id', $this->churchId)->get()));
    }

    /** Az API (v4: teljes cím, v5: rövid út) sem küld függő képet. */
    public function testTheApiSendsOnlyApprovedPhotos(): void {
        $this->sor('approved', ['filename' => 'jovahagyott.jpg']);
        $this->sor('pending', ['filename' => 'fuggo.jpg']);
        $templom = \Eloquent\Church::find($this->churchId);

        try {
            $v4 = $templom->toAPIArray('full', false, 4)['photos'];
            $v5 = $templom->toAPIArray('full', false, 5)['photos'];
        } catch (\Throwable $e) {
            self::markTestSkipped('a teljes API-válaszhoz kell a keresőindex: ' . $e->getMessage());
        }

        self::assertSame(['/kepek/templomok/' . $this->churchId . '/jovahagyott.jpg'], $v4);
        self::assertSame([$this->churchId . '/jovahagyott.jpg'], $v5);
    }

    /** Csak annak a képe megy ki azonnal, akinek írási joga van a templomhoz. */
    public function testOnlyThoseWithWriteAccessBypassTheReview(): void {
        $templom = \Eloquent\Church::find($this->churchId);
        $allapot = fn(\User $u) => \Eloquent\Photo::kezdoAllapot($u, $templom);

        self::assertSame('pending', $allapot(new \User()), 'vendég');
        self::assertSame('pending', $allapot($this->felhasznalo()), 'jogosultság nélküli felhasználó');
        foreach (['asked', 'denied', 'revoked'] as $nemAktiv) {
            $u = $this->felhasznalo();
            $this->gondnok($u, $this->churchId, $nemAktiv);
            self::assertSame('pending', $allapot(new \User($u->uid)), "gondnokság: $nemAktiv");
        }

        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);
        self::assertSame('approved', $allapot(new \User($gondnok->uid)), 'gondnok');

        $plebanos = $this->felhasznalo();
        $this->gondnok($plebanos, $this->szuloId);
        self::assertSame('approved', $allapot(new \User($plebanos->uid)), 'a plébánia gondnoka (#819)');

        $felelos = $this->felhasznalo();
        DB::table('egyhazmegye')->where('id', $this->ehmId)->update(['felelos' => $felelos->username]);
        self::assertSame('approved', $allapot(new \User($felelos->uid)), 'egyházmegyei felelős');

        self::assertSame('approved', $allapot($this->felhasznalo('miserend')), 'admin');
    }

    /**
     * A LÉNYEG: a vendég képe vár, és a fájlja egy pillanatig sem áll a nyilvános címén —
     * csak `.fuggo` néven, amit az Apache nem ad ki. A címe a bejelentkezéshez kötött előnézet.
     */
    public function testAGuestUploadWaitsAndIsNeverServedPublicly(): void {
        $photo = $this->feltolt(new \User());

        $sor = DB::table('photos')->where('id', $photo->id)->first();
        self::assertSame('pending', $sor->status);
        self::assertNull($sor->uploaded_by_user_id);

        [$nagy, $kicsi] = $this->fajlok($photo);
        self::assertFileDoesNotExist($nagy, 'a nyilvános címén nincs semmi');
        self::assertFileDoesNotExist($kicsi);
        self::assertFileExists($nagy . '.fuggo');
        self::assertFileExists($kicsi . '.fuggo');

        self::assertSame('/templom/' . $this->churchId . '/fuggokep/' . $photo->id, $photo->url);
        self::assertSame('/templom/' . $this->churchId . '/fuggokep/' . $photo->id . '/kicsi', $photo->smallUrl);
        self::assertNotContains((int) $photo->id, $this->nyilvanosKepek());
    }

    /** A gondnok képe azonnal kint van, a nyilvános nevén. */
    public function testAHolderUploadIsPublicAtOnce(): void {
        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);

        $photo = $this->feltolt(new \User($gondnok->uid));

        $sor = DB::table('photos')->where('id', $photo->id)->first();
        self::assertSame('approved', $sor->status);
        self::assertSame((int) $gondnok->uid, (int) $sor->uploaded_by_user_id);
        [$nagy, $kicsi] = $this->fajlok($photo);
        self::assertFileExists($nagy);
        self::assertFileExists($kicsi);
        self::assertFileDoesNotExist($nagy . '.fuggo');
        self::assertContains((int) $photo->id, $this->nyilvanosKepek());
    }

    /** A jóváhagyás a nyilvános nevükre teszi a fájlokat, és rögzíti, ki és mikor. */
    public function testApprovalPublishesTheFilesAndRecordsTheReviewer(): void {
        $photo = $this->feltolt(new \User());
        $kezelo = $this->felhasznalo('miserend');

        $photo->approve($kezelo);

        $sor = DB::table('photos')->where('id', $photo->id)->first();
        self::assertSame('approved', $sor->status);
        self::assertSame((int) $kezelo->uid, (int) $sor->reviewed_by_user_id);
        self::assertNotNull($sor->reviewed_at);

        [$nagy, $kicsi] = $this->fajlok($photo);
        self::assertFileExists($nagy);
        self::assertFileExists($kicsi);
        self::assertFileDoesNotExist($nagy . '.fuggo');
        self::assertFileDoesNotExist($kicsi . '.fuggo');
        self::assertSame('/kepek/templomok/' . $this->churchId . '/' . $photo->filename, $photo->url);
        self::assertContains((int) $photo->id, $this->nyilvanosKepek());
    }

    /** Az elutasítás a törlés: a sor és a `.fuggo` fájlok is eltűnnek. */
    public function testRejectionDeletesThePendingFiles(): void {
        $photo = $this->feltolt(new \User());
        [$nagy, $kicsi] = $this->fajlok($photo);

        $photo->delete();

        self::assertFileDoesNotExist($nagy . '.fuggo');
        self::assertFileDoesNotExist($kicsi . '.fuggo');
        self::assertNull(DB::table('photos')->find($photo->id));
    }

    /**
     * A migráció és a kódtelepítés között a régi kód tölthet fel: a sor függő lesz, a fájl
     * viszont a nyilvános nevén áll. Ezt is meg kell tudni nézni és jóváhagyni.
     */
    public function testAPendingPhotoStoredUnderItsPublicNameCanStillBeApproved(): void {
        $konyvtar = $this->gyoker . '/' . $this->churchId;
        mkdir($konyvtar . '/kicsi', 0775, true);
        file_put_contents($konyvtar . '/regi.jpg', JpegFixture::negyszinu(40, 20));
        file_put_contents($konyvtar . '/kicsi/regi.jpg', JpegFixture::negyszinu(20, 10));
        $photo = TesztKepkonyvtarPhoto::find($this->sor(null, ['filename' => 'regi.jpg']));

        self::assertSame($konyvtar . '/regi.jpg', $photo->fajlUt());
        $photo->approve($this->felhasznalo('miserend'));

        self::assertSame('approved', DB::table('photos')->where('id', $photo->id)->value('status'));
        self::assertFileExists($konyvtar . '/regi.jpg');
        self::assertFileExists($konyvtar . '/kicsi/regi.jpg');
    }

    /** Az előnézet csak annak nyílik meg, aki jóvá is hagyhatja; utána a nyilvános címre küld. */
    public function testThePreviewIsOnlyForThoseWhoMayApprove(): void {
        $photo = $this->feltolt(new \User());
        $valasz = fn(\User $u, bool $kicsi = false, ?int $tid = null, ?int $id = null) => \Html\Church\FuggoKep::valasz(
            $tid ?? $this->churchId, $id ?? (int) $photo->id, $kicsi, $u, TesztKepkonyvtarPhoto::class);

        // 404, nem 403: a jogosulatlan ne tudja meg, hogy az azonosító mögött függő kép áll.
        $nincsIlyen = $valasz(new \User(), false, null, 999999999)['kod'];
        self::assertSame(404, $nincsIlyen);
        self::assertSame($nincsIlyen, $valasz(new \User())['kod'], 'vendég');
        self::assertSame($nincsIlyen, $valasz($this->felhasznalo())['kod'], 'jogosultság nélkül');
        self::assertSame(404, $valasz($this->felhasznalo('miserend'), false, $this->szuloId)['kod'],
            'más templom címén nem érhető el (#870)');

        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);
        $nagy = $valasz(new \User($gondnok->uid));
        self::assertSame(200, $nagy['kod']);
        self::assertSame('image/jpeg', $nagy['tipus']);
        self::assertSame($this->fajlok($photo)[0] . '.fuggo', $nagy['ut']);
        self::assertSame($this->fajlok($photo)[1] . '.fuggo', $valasz(new \User($gondnok->uid), true)['ut']);

        $photo->approve(new \User($gondnok->uid));
        $utana = $valasz(new \User());
        self::assertSame(302, $utana['kod']);
        self::assertSame('/kepek/templomok/' . $this->churchId . '/' . $photo->filename, $utana['hely']);
    }

    /**
     * A NULL állapot is függő: az oszlop csak az additív migráció miatt NULL-ozható, és ami
     * NULL-t ír, az se tegyen ki nyilvános képet. A szerkesztő ezt is elöl mutatja.
     */
    public function testARowWithNullStatusIsTreatedAsPending(): void {
        $jo = $this->sor('approved');
        $nullas = $this->sor(null, ['status' => null]);
        $templom = \Eloquent\Church::find($this->churchId);

        self::assertNull(DB::table('photos')->where('id', $nullas)->value('status'));
        self::assertSame([$jo], self::idk($templom->photos), 'nyilvánosan rejtett');
        self::assertSame([$nullas], self::idk($templom->pendingPhotos));
        self::assertSame([$nullas, $jo], self::idk($templom->allPhotos), 'a szerkesztőben elöl');
        self::assertTrue(TesztKepkonyvtarPhoto::find($nullas)->isPending());
        self::assertTrue((new \Eloquent\Photo())->isPending(), 'az állapot nélküli új példány is függő');
    }

    /**
     * A szerkesztő a `photos[ID][jovahagy]` jelzővel hagy jóvá — csak a megjelölt képet, csak
     * a saját templomáét (#870), a NULL állapotút is —, és rögzíti, ki tette.
     */
    public function testTheEditorApprovesOnlyTheMarkedPhotosOfItsOwnChurch(): void {
        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);
        $fuggo = $this->sor('pending');
        $nullas = $this->sor(null, ['status' => null]);
        $marad = $this->sor('pending');
        $idegen = $this->sor('pending', ['church_id' => $this->szuloId]);

        $GLOBALS['user'] = new \User($gondnok->uid);
        $this->szerkeszt([
            $fuggo => ['jovahagy' => '1'],
            $nullas => ['jovahagy' => '1'],
            $marad => [],
            $idegen => ['jovahagy' => '1'],
        ]);

        $allapot = fn(int $id) => DB::table('photos')->where('id', $id)->value('status');
        self::assertSame('approved', $allapot($fuggo));
        self::assertSame('approved', $allapot($nullas), 'a NULL állapotú is');
        self::assertSame('pending', $allapot($marad), 'jelölés nélkül vár tovább');
        self::assertSame('pending', $allapot($idegen), 'más templom képe (#870)');
        self::assertSame((int) $gondnok->uid, (int) DB::table('photos')->where('id', $fuggo)->value('reviewed_by_user_id'));
    }

    /** A szerkesztő oldalán a függő — a NULL állapotú — képnél is ott a jóváhagyó jelölő. */
    public function testTheEditorOffersApprovalForEveryPendingPhoto(): void {
        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);
        $jo = $this->sor('approved');
        $fuggo = $this->sor('pending');
        $nullas = $this->sor(null, ['status' => null]);

        $GLOBALS['user'] = new \User($gondnok->uid);
        $_REQUEST = $_POST = [];
        $oldal = new \Html\Church\EditPhotos([$this->churchId]);
        $oldal->render();

        self::assertStringContainsString('name="photos[' . $fuggo . '][jovahagy]"', $oldal->html);
        self::assertStringContainsString('name="photos[' . $nullas . '][jovahagy]"', $oldal->html);
        self::assertStringNotContainsString('name="photos[' . $jo . '][jovahagy]"', $oldal->html);
    }

    /** A templomoldal fotó-ikonja csak annak jelez függő képet, aki jóvá is hagyhatja. */
    public function testOnlyThoseWhoMayApproveAreToldAboutPendingPhotos(): void {
        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);
        $templom = \Eloquent\Church::find($this->churchId);

        self::assertFalse($templom->hasPendingPhotosFor(new \User($gondnok->uid)), 'nincs függő kép');

        $this->sor('pending');
        self::assertTrue($templom->hasPendingPhotosFor(new \User($gondnok->uid)));
        self::assertFalse($templom->hasPendingPhotosFor(new \User()), 'vendég');
        self::assertFalse($templom->hasPendingPhotosFor($this->felhasznalo()), 'jogosultság nélkül');
    }

    /**
     * A webes űrlapon a munkamenet felhasználója dönt (CSRF-tokennel jön, a saját oldalunkról):
     * a gondnok képe azonnal kint van, a vendégé vár, és a válaszban sincs róla kép.
     */
    public function testTheWebFormDecidesByTheSessionUser(): void {
        $gondnok = $this->felhasznalo();
        $this->gondnok($gondnok, $this->churchId);
        $_REQUEST = ['tid' => (string) $this->churchId];

        $GLOBALS['user'] = new \User();
        $vendeg = new TesztUploadImage([$this->churchId]);
        self::assertTrue($vendeg->fuggoLesz, 'az űrlap előre szól, hogy a kép várni fog');
        $valasz = $vendeg->feltoltes($this->feltoltendo(), $GLOBALS['user'], 'vendég képe');
        self::assertSame('pending', $valasz['status']);
        self::assertArrayNotHasKey('image_url', $valasz, 'a függő képről nincs kép a válaszban');
        self::assertStringNotContainsString('<img', $valasz['html']);
        self::assertNull(DB::table('photos')->where('id', $valasz['photo_id'])->value('uploaded_by_user_id'));

        $GLOBALS['user'] = new \User($gondnok->uid);
        $oldal = new TesztUploadImage([$this->churchId]);
        self::assertFalse($oldal->fuggoLesz);
        $valasz = $oldal->feltoltes($this->feltoltendo(), $GLOBALS['user'], 'gondnok képe');
        self::assertSame('approved', $valasz['status']);
        $sor = DB::table('photos')->where('id', $valasz['photo_id'])->first();
        self::assertSame('approved', $sor->status);
        self::assertSame((int) $gondnok->uid, (int) $sor->uploaded_by_user_id);
        self::assertSame('gondnok képe', $sor->title);
        self::assertStringEndsWith('/kicsi/' . $sor->filename, $valasz['image_url']);
    }

    /** A jóváhagyók értesítést kapnak („Jóváhagyásra váró kép"), a feltöltő magáról nem. */
    public function testReviewersAreNotifiedButNotTheUploader(): void {
        $a = $this->felhasznalo();
        $b = $this->felhasznalo();
        $this->gondnok($a, $this->churchId);
        $this->gondnok($b, $this->churchId);
        $templom = \Eloquent\Church::find($this->churchId);
        $photo = TesztKepkonyvtarPhoto::find($this->sor('pending'));

        $cimek = array_keys($photo->ertesitendok($templom, new \User($a->uid)));
        self::assertNotContains($a->email, $cimek, 'a feltöltő magáról');
        self::assertContains($b->email, $cimek);

        $cimzett = DB::table('user')->where('uid', $b->uid)->first();
        $photo->ertesit($templom, new \User(), [$b->email => ['image_responsible', $b->email, $cimzett]]);

        $tetel = DB::table('notification_digest_items')->where('uid', $b->uid)->first();
        self::assertSame('image', $tetel->type);
        self::assertSame('Jóváhagyásra váró kép', $tetel->title);
        self::assertSame('/templom/' . $this->churchId . '/editphotos', $tetel->url);
    }

    /** A függő képről szóló levélben nincs kép (nincs nyilvános címe), csak a szerkesztő linkje. */
    public function testThePendingNotificationEmailHasNoImage(): void {
        $templom = \Eloquent\Church::find($this->churchId);
        $photo = TesztKepkonyvtarPhoto::find($this->sor('pending'));

        foreach (['image_admin', 'image_diocese', 'image_responsible'] as $sablon) {
            $level = new \Eloquent\Email();
            $level->render($sablon, ['tid' => $this->churchId, 'church' => $templom, 'photo' => $photo,
                'fuggo' => true, 'addressee' => null]);

            self::assertStringContainsString('Jóváhagyásra váró kép', $level->subject, $sablon);
            self::assertStringNotContainsString('<img', $level->body, $sablon);
            self::assertStringContainsString('/templom/' . $this->churchId . '/editphotos', $level->body, $sablon);
        }
    }

    private function feltolt(\User $feltolto): \Eloquent\Photo {
        $forras = JpegFixture::fajlba(JpegFixture::negyszinu(300, 200));
        try {
            return TesztKepkonyvtarPhoto::feltolt([
                'name' => 'IMG_0001.jpg',
                'type' => 'image/jpeg',
                'size' => filesize($forras),
                'error' => UPLOAD_ERR_OK,
                'tmp_name' => $forras,
            ], \Eloquent\Church::find($this->churchId), $feltolto, 'teszt kép');
        } finally {
            if (is_file($forras)) @unlink($forras);
        }
    }

    /** Egy $_FILES-elem egy friss JPEG-gel; a feltöltés átnevezi, ami marad, azt a tearDown törli. */
    private function feltoltendo(): array {
        $forras = JpegFixture::fajlba(JpegFixture::negyszinu(300, 200));
        $this->ideiglenesek[] = $forras;
        return [
            'name' => 'IMG_0001.jpg',
            'type' => 'image/jpeg',
            'size' => filesize($forras),
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => $forras,
        ];
    }

    /** A szerkesztő űrlapjának elküldése, CSRF-tokennel; minden kép mezőivel. */
    private function szerkeszt(array $kepek): \Html\Church\EditPhotos {
        $photos = [];
        foreach ($kepek as $id => $mezok) {
            $photos[$id] = $mezok + ['id' => (string) $id, 'flag' => 'n', 'weight' => '0', 'title' => 'teszt'];
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $_REQUEST = [
            'submit' => 'Mentés',
            'church' => ['id' => (string) $this->churchId],
            'photos' => $photos,
            \Csrf::FIELD => \Csrf::token(),
        ];
        return new \Html\Church\EditPhotos([$this->churchId]);
    }

    /** @return array{0:string,1:string} a nagy kép és a bélyegkép NYILVÁNOS útja */
    private function fajlok(\Eloquent\Photo $photo): array {
        $konyvtar = $this->gyoker . '/' . $this->churchId;
        return [$konyvtar . '/' . $photo->filename, $konyvtar . '/kicsi/' . $photo->filename];
    }

    private function nyilvanosKepek(): array {
        return self::idk(\Eloquent\Church::find($this->churchId)->photos);
    }

    /** Az azonosítók egészként: az assertContains szigorú, a '5' nem 5. */
    private static function idk(iterable $kepek): array {
        $idk = [];
        foreach ($kepek as $kep) {
            $idk[] = (int) $kep->id;
        }
        return $idk;
    }

    private function sor(?string $allapot, array $adat = []): int {
        $adat += [
            'church_id' => $this->churchId,
            'filename' => bin2hex(random_bytes(5)) . '.jpg',
            'title' => 'teszt',
            'flag' => 'i',
            'weight' => 0,
            'width' => 500,
            'height' => 800,
        ];
        if ($allapot !== null) {
            $adat['status'] = $allapot;
        }
        return (int) DB::table('photos')->insertGetId($adat);
    }

    private function felhasznalo(string $jogok = ''): \User {
        $login = 't946' . bin2hex(random_bytes(4));
        $uid = (int) DB::table('user')->insertGetId([
            'login' => $login,
            'nev' => 'Teszt ' . $login,
            'email' => $login . '@example.invalid',
            'jelszo' => 'x',
            'jogok' => $jogok,
            'notifications' => 1,
            'notification_frequency' => 'daily',
        ]);
        return new \User($uid);
    }

    private function gondnok(\User $u, int $templom, string $allapot = 'allowed'): void {
        DB::table('church_holders')->insert(['user_id' => $u->uid, 'church_id' => $templom, 'status' => $allapot]);
    }

    /** Egy valódi templom-sor másolata, új azonosítóval — a seed kapcsolataitól távol. */
    private function templom(string $nev): int {
        $minta = (array) DB::table('templomok')->where('ok', 'i')->whereNull('deleted_at')->first();
        $id = 1 + max(
            (int) DB::table('templomok')->max('id'),
            (int) DB::table('lookup_boundary_church')->max('church_id'),
            (int) DB::table('church_relationships')->max('child_church_id'),
            (int) DB::table('church_relationships')->max('parent_church_id')
        );
        $minta['id'] = $id;
        $minta['nev'] = $nev;
        $minta['ok'] = 'i';
        $minta['egyhazmegye'] = $this->ehmId;
        DB::table('templomok')->insert($minta);
        return $id;
    }

    private function torol(string $ut): void {
        if (!is_dir($ut)) {
            return;
        }
        foreach (scandir($ut) as $bejegyzes) {
            if ($bejegyzes === '.' || $bejegyzes === '..') continue;
            $teljes = $ut . '/' . $bejegyzes;
            is_dir($teljes) ? $this->torol($teljes) : @unlink($teljes);
        }
        @rmdir($ut);
    }
}

/** A webes feltöltő ideiglenes képkönyvtárral. */
final class TesztUploadImage extends \Html\UploadImage {
    protected string $photoOsztaly = TesztKepkonyvtarPhoto::class;
}
