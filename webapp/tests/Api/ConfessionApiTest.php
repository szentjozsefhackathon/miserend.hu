<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';

/**
 * #285: gyóntatás kézi kapcsolása — POST /api/v4/confession.
 *
 * A `confessions` táblába eddig csak a LoRaWAN-végpont írt; a mobilappnak nem volt mit
 * meghívnia. Ez a végpont a gondnok tokenjével kapcsol, és a kézi sor saját érvényességet
 * kap (`until`), mert a telefon nem jelez 10 percenként, mint az érzékelő.
 *
 * A végpontot közvetlenül hívjuk, nem HTTP-n: a HTTP-kérést másik folyamat szolgálná ki, a
 * saját adatbázis-kapcsolatán, és oda a tranzakció nem érne el. Így minden írás a
 * tranzakcióba kerül, a tearDown visszagörgeti.
 *
 * A végpont a valódi órát olvassa. A tárolt időpontot ezért nem olvassuk vissza
 * strtotime()-mal: helyi időként áll a táblában, és az őszi, kétszer előforduló órában
 * kétértelmű, a teszt abban az órában elbukna. Helyette a tárolt szöveget vetjük össze a
 * várt pillanat helyi idejével; a válasz `until`-ja időzónás, az pontosan visszaolvasható.
 */
final class ConfessionApiTest extends TestCase {

    private int $churchId;
    private int $userId;
    private string $token;

    protected function setUp(): void {
        parent::setUp();
        $_REQUEST = ['v' => 4];
        DB::beginTransaction();

        $this->churchId = $this->templom('Gyóntatás-kapcsoló teszt');
        $this->userId = $this->felhasznalo('teszt_gyontato');
        $this->token = $this->tokenFor($this->userId);
    }

    protected function tearDown(): void {
        DB::rollBack();
        MockPhpInputStreamWrapper::restorePhpInput();
        // A restorePhpInput() csak leveszi a sajátját; a beépítettet nekünk kell visszatenni.
        if (!in_array('php', stream_get_wrappers(), true)) {
            stream_wrapper_restore('php');
        }
        $_REQUEST = [];
        parent::tearDown();
    }

    /* ---------- segédek ---------- */

    private function templom(string $nev): int {
        $id = szabadTemplomId();
        DB::table('templomok')->insert([
            'id' => $id, 'nev' => $nev, 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);
        return $id;
    }

    private function felhasznalo(string $login): int {
        $uid = (int) DB::table('user')->max('uid') + 1;
        DB::table('user')->insert([
            'uid' => $uid, 'login' => $login, 'nev' => 'Teszt ' . $login,
            'email' => $login . '@example.invalid', 'notifications' => 0,
        ]);
        return $uid;
    }

    private function tokenFor(int $uid, string $lejarat = '+15 minutes'): string {
        $nev = bin2hex(random_bytes(16));
        DB::table('tokens')->insert([
            'name' => $nev, 'type' => 'API', 'uid' => $uid,
            'timeout' => date('Y-m-d H:i:s', strtotime($lejarat)),
        ]);
        return $nev;
    }

    private function gondnok(int $churchId, int $uid, string $status = 'allowed'): void {
        DB::table('church_holders')->insert([
            'church_id' => $churchId, 'user_id' => $uid, 'status' => $status,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Egy kérés a végpontra; a válasz-tömböt adja vissza. */
    private function kapcsol(array $keres): array {
        MockPhpInputStreamWrapper::mockPhpInput(json_encode($keres));
        $api = new \Api\Confession();
        $api->run();
        return $api->return;
    }

    /** Egy kérés, aminek el KELL buknia; a hibaüzenetet adja vissza. */
    private function hiba(array $keres): string {
        try {
            $this->kapcsol($keres);
        } catch (\Exception $e) {
            return $e->getMessage();
        }
        self::fail('hibát vártam, de a kérés átment');
    }

    private function keres(array $mezok = []): array {
        return array_merge(['token' => $this->token, 'church_id' => $this->churchId, 'status' => 'ON'], $mezok);
    }

    private function sorok(?int $churchId = null) {
        return DB::table('confessions')->where('church_id', $churchId ?? $this->churchId)->orderBy('id')->get();
    }

    /** A két pillanat közötti másodpercek helyi ideje, ahogy a tábla tárolja őket. */
    private function helyiIdok(int $tol, int $ig): array {
        return array_map(fn(int $t) => date('Y-m-d H:i:s', $t), range($tol, $ig));
    }

    private function statusz(?int $churchId = null) {
        return \Eloquent\Church::find($churchId ?? $this->churchId)->confessionStatus;
    }

    /* ---------- verzió ---------- */

    /** A v5 a v4 végpontjait is kiszolgálja; a v3 előtti kliensnek ez nem létezik. */
    public function testItIsServedOnV4AndV5ButNotOnV3(): void {
        foreach ([4, 5] as $verzio) {
            $api = new \Api\Confession();
            $api->version = $verzio;
            $api->validateVersionMain();
        }

        $api = new \Api\Confession();
        $api->version = 3;
        $this->expectException(\Exception::class);
        $api->validateVersionMain();
    }

    /* ---------- azonosítás ---------- */

    public function testAnUnknownTokenIsRejected(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertSame('Invalid token.', $this->hiba($this->keres(['token' => 'nincs-ilyen-token'])));
        self::assertCount(0, $this->sorok());
    }

    public function testAnExpiredTokenIsRejected(): void {
        $this->gondnok($this->churchId, $this->userId);

        $lejart = $this->tokenFor($this->userId, '-1 minute');

        self::assertSame('Invalid token.', $this->hiba($this->keres(['token' => $lejart])));
        self::assertCount(0, $this->sorok());
    }

    /** #862: a szám nem token — a MySQL különben a tárolt sztringet számmá alakítaná. */
    public function testANumericTokenIsRejected(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertStringContainsString("'token'", $this->hiba($this->keres(['token' => 971744])));
        self::assertCount(0, $this->sorok());
    }

    /* ---------- jogosultság ---------- */

    public function testWhoIsNotAHolderCannotSwitch(): void {
        self::assertSame('No permission to switch confession at this church.', $this->hiba($this->keres()));
        self::assertCount(0, $this->sorok());
    }

    /** A kért (még el nem fogadott) gondnokság nem ad jogot. */
    public function testAnAskedHoldershipIsNotEnough(): void {
        $this->gondnok($this->churchId, $this->userId, 'asked');

        self::assertSame('No permission to switch confession at this church.', $this->hiba($this->keres()));
        self::assertCount(0, $this->sorok());
    }

    /** Más templom gondnoksága nem ad jogot ehhez. */
    public function testAnotherChurchesHolderCannotSwitch(): void {
        $this->gondnok($this->templom('Másik templom'), $this->userId);

        self::assertSame('No permission to switch confession at this church.', $this->hiba($this->keres()));
    }

    /** #819: a plébánia gondnoka a fíliát is kapcsolhatja. */
    public function testTheParishHolderCanSwitchAFiliale(): void {
        $plebania = $this->templom('Teszt plébánia');
        DB::table('church_relationships')->insert([
            'parent_church_id' => $plebania, 'child_church_id' => $this->churchId,
        ]);
        $this->gondnok($plebania, $this->userId);

        $this->kapcsol($this->keres());

        self::assertSame('ON', $this->statusz());
    }

    public function testAnUnknownChurchIsRejected(): void {
        self::assertSame('Unknown church.', $this->hiba($this->keres(['church_id' => szabadTemplomId()])));
    }

    /* ---------- a sor ---------- */

    /** A LÉNYEG: a gondnok bekapcsol, a templomoldal gyóntatást mutat. */
    public function testAHolderSwitchesOn(): void {
        $this->gondnok($this->churchId, $this->userId);

        $elotte = time();
        $valasz = $this->kapcsol($this->keres());
        $utana = time();

        self::assertSame('ON', $valasz['status']);
        self::assertSame('ON', $this->statusz());

        $sorok = $this->sorok();
        self::assertCount(1, $sorok);
        $sor = $sorok[0];
        self::assertSame('ON', $sor->status);
        self::assertSame(0, (int) $sor->local_id, 'minden telefon egy eszköz: local_id = 0');
        self::assertSame($this->userId, (int) $sor->user_id, 'a kézi sor tudja, ki kapcsolta');
        self::assertContains($sor->timestamp, $this->helyiIdok($elotte, $utana), 'a szerver órája');
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $sor->deduplicationId);
    }

    /** A nyers adatba nem kerül se a token, se a gyóntató neve. */
    public function testTheTokenIsNotStored(): void {
        $this->gondnok($this->churchId, $this->userId);

        $this->kapcsol($this->keres(['confessor' => 'Teszt Gyóntató Atya']));

        $fulldata = $this->sorok()[0]->fulldata;
        self::assertIsArray(json_decode($fulldata, true));
        self::assertStringNotContainsString($this->token, $fulldata);
        self::assertStringNotContainsString('Gyóntató Atya', $fulldata);
    }

    public function testOffEndsIt(): void {
        $this->gondnok($this->churchId, $this->userId);

        $this->kapcsol($this->keres());
        $valasz = $this->kapcsol($this->keres(['status' => 'OFF']));

        self::assertSame('OFF', $valasz['status']);
        self::assertNull($valasz['until']);
        self::assertSame('OFF', $this->statusz());
        self::assertNull($this->sorok()[1]->until, 'az OFF-nak nincs érvényessége');
    }

    /**
     * Minden telefon ugyanaz az eszköz: amit a pap telefonja bekapcsol, azt a sekrestye
     * tabletje kikapcsolhatja — a szakasz is lezárul, nem marad nyitva.
     */
    public function testAnotherHoldersOffEndsTheSameSession(): void {
        $this->gondnok($this->churchId, $this->userId);
        $sekrestyes = $this->felhasznalo('teszt_sekrestyes');
        $this->gondnok($this->churchId, $sekrestyes);

        $this->kapcsol($this->keres());
        $this->kapcsol($this->keres(['status' => 'OFF', 'token' => $this->tokenFor($sekrestyes)]));

        self::assertSame('OFF', $this->statusz());
        $szakaszok = \Eloquent\Church::find($this->churchId)
            ->getConfessions('-1 day', \Eloquent\Church::CONFESSION_TOLERANCE);
        self::assertCount(1, $szakaszok);
        self::assertArrayHasKey('end', $szakaszok[0], 'a szakasz lezárult');
    }

    /* ---------- érvényesség ---------- */

    /** `until` nélkül rövid ideig él — egy elfelejtett kapcsolás ne hirdessen sokáig. */
    public function testWithoutUntilItLastsSixtyMinutes(): void {
        $this->gondnok($this->churchId, $this->userId);

        $elotte = time();
        $valasz = $this->kapcsol($this->keres());
        $utana = time();

        $until = strtotime($valasz['until']);
        self::assertGreaterThanOrEqual($elotte + 60 * 60, $until);
        self::assertLessThanOrEqual($utana + 60 * 60, $until);
        self::assertSame(date('Y-m-d H:i:s', $until), $this->sorok()[0]->until, 'a válasz a tárolt véget mondja');
    }

    /** A kért vég megmarad — bármilyen zónában jön, ugyanazt a pillanatot tároljuk. */
    public function testTheRequestedUntilIsKept(): void {
        $this->gondnok($this->churchId, $this->userId);

        $kert = time() + 90 * 60;
        $valasz = $this->kapcsol($this->keres(['until' => gmdate('Y-m-d\TH:i:s\Z', $kert)]));

        self::assertSame($kert, strtotime($valasz['until']));
        self::assertSame(date('Y-m-d H:i:s', $kert), $this->sorok()[0]->until);
    }

    public function testAnOffsetUntilIsAccepted(): void {
        $this->gondnok($this->churchId, $this->userId);

        $kert = time() + 30 * 60;
        $valasz = $this->kapcsol($this->keres(['until' => (new \DateTime('@' . $kert))
            ->setTimezone(new \DateTimeZone('America/New_York'))->format('Y-m-d\TH:i:sP')]));

        self::assertSame($kert, strtotime($valasz['until']));
        self::assertSame(date('Y-m-d H:i:s', $kert), $this->sorok()[0]->until);
    }

    /** A túl távoli véget visszavágjuk, és a válasz megmondja, mi lett belőle. */
    public function testATooLateUntilIsCappedAtSixHours(): void {
        $this->gondnok($this->churchId, $this->userId);

        $elotte = time();
        $valasz = $this->kapcsol($this->keres(['until' => date('c', $elotte + 10 * 3600)]));
        $utana = time();

        $until = strtotime($valasz['until']);
        self::assertGreaterThanOrEqual($elotte + 6 * 3600, $until);
        self::assertLessThanOrEqual($utana + 6 * 3600, $until);
        self::assertSame(date('Y-m-d H:i:s', $until), $this->sorok()[0]->until);
    }

    public function testAPastUntilIsRejected(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertSame("Field 'until' must be in the future.",
            $this->hiba($this->keres(['until' => date('c', time() - 60)])));
        self::assertCount(0, $this->sorok());
    }

    /** Zóna nélkül nem tudjuk, melyik 18:00 — nem találgatunk. */
    public function testAnUntilWithoutTimeZoneIsRejected(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertStringStartsWith("Field 'until' should be an ISO 8601 date-time with time zone",
            $this->hiba($this->keres(['until' => date('Y-m-d\TH:i:s', time() + 3600)])));
    }

    /** #393: a nem létező napot a PHP március 2-re fordítaná — itt elutasítjuk. */
    public function testAnImpossibleDateIsRejected(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertStringStartsWith("Field 'until' should be an ISO 8601 date-time with time zone",
            $this->hiba($this->keres(['until' => (date('Y') + 1) . '-02-30T10:00:00+01:00'])));
    }

    public function testUntilIsNotAllowedWithOff(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertSame("Field 'until' is only allowed when status is ON.",
            $this->hiba($this->keres(['status' => 'OFF', 'until' => date('c', time() + 3600)])));
    }

    public function testOnlyOnAndOffAreAccepted(): void {
        $this->gondnok($this->churchId, $this->userId);

        self::assertStringContainsString("'status'", $this->hiba($this->keres(['status' => 'on'])));
    }

    /* ---------- a gyóntató neve ---------- */

    public function testTheConfessorIsStored(): void {
        $this->gondnok($this->churchId, $this->userId);

        $this->kapcsol($this->keres(['confessor' => '  P. Teszt Gyóntató SJ  ']));

        self::assertSame('P. Teszt Gyóntató SJ', $this->sorok()[0]->confessor);
    }

    public function testAnEmptyConfessorIsStoredAsNull(): void {
        $this->gondnok($this->churchId, $this->userId);

        $this->kapcsol($this->keres(['confessor' => '   ']));

        self::assertNull($this->sorok()[0]->confessor);
    }

    /**
     * A gyóntató neve NEM nyilvános: se a templom API-tömbjében, se a templomoldal
     * gyóntatás-adatában, se a sor szerializált alakjában.
     *
     * A `confessions` pontosan az, ami a teljes API-tömb `gyontatas` mezőjébe és a
     * templomoldal paneljére kerül; a naptár ugyanezt a `getConfessions()`-t hívja. A
     * teljes tömböt magát nem kérjük le: az a közösségeket külső szolgáltatótól, hálózaton
     * tölti be.
     */
    public function testTheConfessorAppearsInNoPublicOutput(): void {
        $this->gondnok($this->churchId, $this->userId);
        $nev = 'Titkos Gyóntató Atya';

        $this->kapcsol($this->keres(['confessor' => $nev]));

        $templom = \Eloquent\Church::find($this->churchId);
        $kimenetek = [
            'confessions' => $templom->confessions,
            'naptár' => $templom->getConfessions('-40 days', \Eloquent\Church::CONFESSION_TOLERANCE),
            'api minimal' => $templom->toAPIArray('minimal', false, 4),
            'sor' => \Eloquent\Confession::where('church_id', $this->churchId)->get()->toArray(),
        ];

        self::assertSame('ON', $kimenetek['confessions']['status'], 'a gyóntatás maga látszik');
        foreach ($kimenetek as $hol => $kimenet) {
            $json = json_encode($kimenet, JSON_UNESCAPED_UNICODE);
            self::assertStringNotContainsString($nev, $json, "kiszivárgott: $hol");
            self::assertStringNotContainsString('"user_id"', $json, "kiszivárgott a kapcsoló felhasználó: $hol");
        }
    }
}
