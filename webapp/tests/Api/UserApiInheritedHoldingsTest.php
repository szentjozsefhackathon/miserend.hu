<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';

/**
 * #ISSUE: a `/user` az örökölt gondnokságot is kiadja.
 *
 * A #819 óta a gondnokság lefelé öröklődik: a plébánia gondnoka a fíliákat is
 * szerkesztheti (`checkWriteAccess()`). A `/user` `responsibilities` mezője viszont
 * csak a közvetlen gondnokságot sorolja fel, így a mobilapp (#285) a plébánosnak csak
 * a plébániát kínálná fel.
 *
 * A v5 új mezőt kap (`manageable_churches`), a v4 válasza nem változik (#56).
 *
 * A végpontot folyamaton belül hívom, nem HTTP-n át: úgy a saját kódot méri. Tranzakcióban
 * fut, tearDown-ban rollback.
 */
class UserApiInheritedHoldingsTest extends TestCase {

    private const V4_MEZOK = ['username', 'nickname', 'name', 'email', 'favorites', 'responsibilities'];

    private int $plebaniaId;
    private int $koztesId;
    private int $filiaId;
    private int $idegenId;
    private int $userId;
    private string $token;

    protected function setUp(): void {
        parent::setUp();
        $_REQUEST = [];
        DB::beginTransaction();

        $this->plebaniaId = $this->templom('Teszt plébánia');
        $this->koztesId   = $this->templom('Teszt oldallagos');
        $this->filiaId    = $this->templom('Teszt fília');
        $this->idegenId   = $this->templom('Idegen templom');

        $this->kapcsolat($this->plebaniaId, $this->koztesId);
        $this->kapcsolat($this->koztesId, $this->filiaId);

        $this->userId = (int) DB::table('user')->max('uid') + 1;
        DB::table('user')->insert([
            'uid'           => $this->userId,
            'login'         => 'teszt_api_gondnok',
            'nev'           => 'Teszt Gondnok',
            'email'         => 'teszt.user.api@example.invalid',
            'notifications' => 1,
        ]);

        $this->token = bin2hex(random_bytes(16));
        \Eloquent\Token::create([
            'name'    => $this->token,
            'type'    => 'API',
            'uid'     => $this->userId,
            'timeout' => date('Y-m-d H:i:s', strtotime('+1 hour')),
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();
        $_REQUEST = [];
        MockPhpInputStreamWrapper::restorePhpInput();
        parent::tearDown();
    }

    private function templom(string $nev): int {
        $minta = (array) DB::table('templomok')->where('ok', 'i')->first();
        $id = max(
            (int) DB::table('templomok')->max('id'),
            (int) DB::table('lookup_boundary_church')->max('church_id')
        ) + 1;
        $minta['id'] = $id;
        $minta['nev'] = $nev;
        $minta['ok'] = 'i';
        DB::table('templomok')->insert($minta);

        return $id;
    }

    private function kapcsolat(int $szuloId, int $gyerekId): void {
        DB::table('church_relationships')->insert([
            'parent_church_id' => $szuloId,
            'child_church_id'  => $gyerekId,
        ]);
    }

    private function gondnok(int $churchId, string $status = 'allowed', ?string $torolve = null): void {
        DB::table('church_holders')->insert([
            'church_id'  => $churchId,
            'user_id'    => $this->userId,
            'status'     => $status,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'deleted_at' => $torolve,
        ]);
    }

    /** @return array a `/user` válaszának `user` része az adott verzióban */
    private function valasz(int $verzio): array {
        $_REQUEST['v'] = $verzio;
        MockPhpInputStreamWrapper::mockPhpInput(json_encode(['token' => $this->token]));

        $api = new \Api\User();
        $api->run();

        // Úgy, ahogy a kliens látja: JSON-on át.
        return json_decode(json_encode($api->return['user']), true);
    }

    // ---- v5: minden templom, amit gondnokként szerkeszthet -------------------

    /** A hiba: a plébánia gondnoka a fíliáját szerkesztheti, a `/user` mégsem sorolta fel. */
    public function testAzOroklottTemplomokIsBenneVannak(): void {
        $this->gondnok($this->plebaniaId);

        $user = $this->valasz(5);

        self::assertEqualsCanonicalizing(
            [$this->plebaniaId, $this->koztesId, $this->filiaId],
            $user['manageable_churches'],
            'A közvetlen gondnokság és minden alárendelt templom kell, az unoka is.');
        self::assertNotContains($this->idegenId, $user['manageable_churches']);
    }

    /** A `responsibilities` jelentése nem változik: a v5-ben is csak a közvetlen gondnokság. */
    public function testAResponsibilitiesAV5benIsCsakAKozvetlen(): void {
        $this->gondnok($this->plebaniaId);

        self::assertSame([$this->plebaniaId], $this->valasz(5)['responsibilities']);
    }

    /**
     * A lista ugyanaz, amit a `checkWriteAccess()` gondnoki ágon enged: ha a kettő
     * szétcsúszik, a mobilapp olyat ajánl fel, amit a szerver elutasít, vagy fordítva.
     */
    public function testAListaUgyanazAmitACheckWriteAccessGondnokkentEngedne(): void {
        $this->gondnok($this->koztesId);
        $felhasznalo = new \User($this->userId);

        $lista = $this->valasz(5)['manageable_churches'];

        foreach ([$this->plebaniaId, $this->koztesId, $this->filiaId, $this->idegenId] as $templomId) {
            self::assertSame(
                \Eloquent\Church::find($templomId)->checkWriteAccess($felhasznalo),
                in_array($templomId, $lista, true),
                "templom #$templomId: a lista és a szerkesztési jog eltér");
        }
        self::assertNotContains($this->plebaniaId, $lista, 'Az öröklődés csak lefelé megy.');
    }

    public function testAKozvetlenEsOroklottTemplomEgyszerSzerepel(): void {
        $this->gondnok($this->plebaniaId);
        $this->gondnok($this->filiaId);

        $user = $this->valasz(5);

        self::assertCount(3, $user['manageable_churches']);
        self::assertEqualsCanonicalizing([$this->plebaniaId, $this->filiaId], $user['responsibilities']);
    }

    /** A kért, a visszavont és a törölt gondnokság nem ad jogot, tehát templomot sem. */
    public function testANemEngedelyezettGondnoksagNemAdTemplomot(): void {
        $this->gondnok($this->plebaniaId, 'asked');
        $this->gondnok($this->koztesId, 'revoked');
        $this->gondnok($this->filiaId, 'allowed', date('Y-m-d H:i:s'));

        $user = $this->valasz(5);

        self::assertSame([], $user['manageable_churches']);
        self::assertSame([], $user['responsibilities']);
    }

    /** Gondnokság nélkül is lista, nem hiányzó mező: a kliensnek nem kell külön esetet kezelnie. */
    public function testGondnoksagNelkulUresLista(): void {
        self::assertSame([], $this->valasz(5)['manageable_churches']);
    }

    // ---- v4: a válasz nem változhat ---------------------------------------------

    public function testAV4ValaszaNemValtozik(): void {
        $this->gondnok($this->plebaniaId);

        $user = $this->valasz(4);

        self::assertSame(self::V4_MEZOK, array_keys($user), 'a v4 válasza új mezővel bővült');
        self::assertSame([$this->plebaniaId], $user['responsibilities']);
    }

    // ---- dokumentáció -------------------------------------------------------------

    public function testADokumentacioLeirjaAzUjMezot(): void {
        $valasz = (new \Api\User())->docs()['response'];

        self::assertStringContainsString('manageable_churches', $valasz);
        self::assertStringContainsString('v5', $valasz);
    }
}
