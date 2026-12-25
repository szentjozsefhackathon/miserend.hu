<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';
require_once __DIR__ . '/../Support/JpegFixture.php';
require_once __DIR__ . '/../Support/TesztKepkonyvtarPhoto.php';

/**
 * #946: az /api/vN/upload feltöltője — csak a tokenből.
 *
 * Eddig hitelesítés nélküli volt, és a kép azonnal megjelent. Mostantól a token
 * nélküli kép jóváhagyásra vár; a tokennel küldött kép annak a jogai szerint dől el,
 * akié a token. A munkamenetből SOHA nem azonosítunk: a CORS `*`, tehát egy idegen oldal
 * is küldhetne kérést a bejelentkezett látogató nevében.
 *
 * A run()-t ideiglenes képkönyvtárral hívom végig (TesztUpload): a valódi `kepek/` fához
 * nem nyúl, és értesítést sem küld, csak feljegyzi.
 */
final class UploadApprovalTest extends TestCase {

    private int $churchId;
    private int $gondnokUid;
    /** A bootstrap vendéget tesz ide; a többi teszt erre számít, vissza kell tenni. */
    private $elozoUser;
    private string $gyoker = '';

    protected function setUp(): void {
        $this->elozoUser = $GLOBALS['user'] ?? null;
        DB::beginTransaction();

        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'Feltöltés-API teszt 946', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);

        $login = 'api946' . bin2hex(random_bytes(3));
        $this->gondnokUid = (int) DB::table('user')->insertGetId([
            'login' => $login, 'nev' => 'API Gondnok', 'email' => $login . '@example.invalid',
            'jelszo' => 'x', 'notifications' => 1,
        ]);
        DB::table('church_holders')->insert([
            'user_id' => $this->gondnokUid, 'church_id' => $this->churchId, 'status' => 'allowed',
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();
        $GLOBALS['user'] = $this->elozoUser;
        $_REQUEST = [];
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        MockPhpInputStreamWrapper::restorePhpInput();
        if (!in_array('php', stream_get_wrappers(), true)) {
            stream_wrapper_restore('php');
        }
        if ($this->gyoker !== '') {
            $this->torol($this->gyoker);
        }
        CsendesTesztPhoto::$ertesitesek = [];
    }

    public function testTheTokenIsAnOptionalField(): void {
        $mezok = (new \Api\Upload())->fields;

        self::assertArrayHasKey('token', $mezok);
        self::assertTrue(empty($mezok['token']['required']));
    }

    /** Token nélkül vendég — akkor is, ha a böngészőben épp egy admin van bejelentkezve. */
    public function testWithoutATokenTheUploaderIsAGuest(): void {
        $GLOBALS['user'] = new \User($this->gondnokUid);
        $api = $this->api([]);

        $api->validateInput();
        $feltolto = $api->feltolto();

        self::assertSame(0, (int) $feltolto->uid);
        self::assertSame('pending', \Eloquent\Photo::kezdoAllapot($feltolto, \Eloquent\Church::find($this->churchId)));
    }

    public function testAnInvalidOrExpiredTokenIsRejected(): void {
        $lejart = $this->token(date('Y-m-d H:i:s', strtotime('-1 day')));

        foreach (['nincs-ilyen-token', 971744, $lejart] as $token) {
            try {
                $this->api(['token' => $token])->validateInput();
                self::fail('elfogadta: ' . var_export($token, true));
            } catch (\Exception $e) {
                self::assertSame('Invalid token.', $e->getMessage());
            }
        }
    }

    /** A gondnok tokenjével küldött kép azonnal kimehet. */
    public function testAHolderTokenIsApprovedAtOnce(): void {
        $api = $this->api(['token' => $this->token(date('Y-m-d H:i:s', strtotime('+1 day')))]);

        $api->validateInput();
        $feltolto = $api->feltolto();

        self::assertSame($this->gondnokUid, (int) $feltolto->uid);
        self::assertSame('approved', \Eloquent\Photo::kezdoAllapot($feltolto, \Eloquent\Church::find($this->churchId)));
    }

    /**
     * A végpont végig: token nélkül vendég — akkor is, ha a böngészőben épp a gondnok van
     * bejelentkezve (CORS: *, egy idegen oldal is küldhetné a kérést a nevében).
     */
    public function testAnUploadWithoutATokenWaitsEvenIfAHolderIsLoggedIn(): void {
        $GLOBALS['user'] = new \User($this->gondnokUid);

        $api = $this->futtat([]);

        self::assertArrayNotHasKey('error', $api->return);
        self::assertSame('pending', $api->return['status']);
        $sor = DB::table('photos')->where('id', $api->return['photo_id'])->first();
        self::assertSame('pending', $sor->status);
        self::assertNull($sor->uploaded_by_user_id);
        $konyvtar = $this->gyoker . '/' . $this->churchId;
        self::assertFileExists($konyvtar . '/' . $sor->filename . '.fuggo');
        self::assertFileDoesNotExist($konyvtar . '/' . $sor->filename, 'a nyilvános címén nincs semmi');
        self::assertSame([[$this->churchId, 0]], CsendesTesztPhoto::$ertesitesek, 'a jóváhagyók értesítést kapnak');
    }

    /** A gondnok tokenjével a kép azonnal kint van, és a feltöltő a token gazdája. */
    public function testAHolderTokenUploadIsPublicAtOnce(): void {
        $api = $this->futtat(['token' => $this->token(date('Y-m-d H:i:s', strtotime('+1 day')))]);

        self::assertArrayNotHasKey('error', $api->return);
        self::assertSame('approved', $api->return['status']);
        $sor = DB::table('photos')->where('id', $api->return['photo_id'])->first();
        self::assertSame('approved', $sor->status);
        self::assertSame($this->gondnokUid, (int) $sor->uploaded_by_user_id);
        self::assertFileExists($this->gyoker . '/' . $this->churchId . '/' . $sor->filename);
        self::assertSame([[$this->churchId, $this->gondnokUid]], CsendesTesztPhoto::$ertesitesek,
            'a feltöltőt az értesítő kihagyja (l. Photo::ertesitendok())');
    }

    /** Érvénytelen tokennel semmi nem kerül se a táblába, se a lemezre. */
    public function testAnInvalidTokenUploadsNothing(): void {
        $api = $this->futtat(['token' => 'nincs-ilyen-token']);

        self::assertSame('1', $api->return['error']);
        self::assertSame('Invalid token.', $api->return['text']);
        self::assertSame(0, DB::table('photos')->where('church_id', $this->churchId)->count());
        self::assertDirectoryDoesNotExist($this->gyoker . '/' . $this->churchId);
        self::assertSame([], CsendesTesztPhoto::$ertesitesek);
    }

    private function futtat(array $mezok): TesztUpload {
        $this->gyoker = sys_get_temp_dir() . '/miserend-api946-' . bin2hex(random_bytes(6));
        mkdir($this->gyoker, 0775, true);
        TesztKepkonyvtarPhoto::$gyoker = $this->gyoker;

        $_REQUEST = ['v' => 4];
        MockPhpInputStreamWrapper::mockPhpInput(json_encode($mezok + [
            'tid' => $this->churchId,
            'photo' => 'data:image/jpeg;base64,' . base64_encode(JpegFixture::negyszinu(300, 200)),
        ]));

        $api = new TesztUpload();
        $api->run();
        return $api;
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

    private function api(array $input): \Api\Upload {
        $api = new \Api\Upload();
        $api->input = $input + ['tid' => $this->churchId, 'photo' => 'data:image/jpeg;base64,'];
        return $api;
    }

    private function token(string $lejarat): string {
        $nev = bin2hex(random_bytes(16));
        DB::table('tokens')->insert([
            'type' => 'API', 'name' => $nev, 'uid' => $this->gondnokUid, 'timeout' => $lejarat,
        ]);
        return $nev;
    }
}

/** Az /api/vN/upload ideiglenes képkönyvtárral. */
final class TesztUpload extends \Api\Upload {
    protected string $photoOsztaly = CsendesTesztPhoto::class;
}

/**
 * Ideiglenes képkönyvtár, értesítés helyett feljegyzés: [templom, feltöltő uid]. A teszt
 * így azt is látja, kinek a nevében ment a feltöltés.
 */
final class CsendesTesztPhoto extends \Eloquent\Photo {
    public static array $ertesitesek = [];

    public function getPathToPhotosAttribute($value) {
        return TesztKepkonyvtarPhoto::$gyoker;
    }

    public function ertesit(\Eloquent\Church $templom, ?\User $feltolto = null, ?array $cimzettek = null): void {
        self::$ertesitesek[] = [(int) $templom->id, $feltolto !== null ? (int) $feltolto->uid : 0];
    }
}
