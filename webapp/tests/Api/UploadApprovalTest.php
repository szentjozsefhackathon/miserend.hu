<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #946: az /api/vN/upload feltöltője — csak a tokenből.
 *
 * Eddig hitelesítés nélküli volt, és a kép azonnal megjelent. Mostantól a token
 * nélküli kép jóváhagyásra vár; a tokennel küldött kép annak a jogai szerint dől el,
 * akié a token. A munkamenetből SOHA nem azonosítunk: a CORS `*`, tehát egy idegen oldal
 * is küldhetne kérést a bejelentkezett látogató nevében.
 *
 * A run()-t nem hívom végig: a valódi `kepek/` könyvtárba írna (l. PhotoUploadSecurityTest).
 * A feltöltés útját a PhotoApprovalTest méri ideiglenes könyvtárral.
 */
final class UploadApprovalTest extends TestCase {

    private int $churchId;
    private int $gondnokUid;
    /** A bootstrap vendéget tesz ide; a többi teszt erre számít, vissza kell tenni. */
    private $elozoUser;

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
