<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * #958: a 24:00-ra mentett mise a generálásban és a migrációban.
 *
 * A generálás a Carbon átfordítását (24:00 → következő nap 00:00) elvesztette: csak az
 * óra-perc maradt meg, a dátumot az időszak kezdete, a napot a `bymonthday` adta. A
 * dec. 24. 24:00-ra mentett éjféli mise így dec. 24. 00:00-ra került — az API, az
 * sqlite-export és az iCal is oda tette.
 *
 * Most a pontosan átírható alakot a következő nap 00:00-jának olvassa, a helyes,
 * 00:00-ás sorokhoz nem nyúl. A 958-as migráció ugyanezt írja ki az adatbázisba.
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
final class MassMidnight24GenerationTest extends TestCase {

    private const MIGRACIO = '/docker/mysql/migrations/958-ejfeli-mise.sql';

    private int $karacsony;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();

        // A valódi Karácsony időszak alakja: 12-24..12-26, a tárolt vég kizáró (12-27).
        $this->karacsony = DB::table('cal_periods')->insertGetId([
            'name' => 'TESZT Karácsony', 'weight' => 13, 'multi_day' => 1, 'special_type' => 'CHRISTMAS',
        ]);
        DB::table('cal_generated_periods')->insert([
            'period_id' => $this->karacsony, 'name' => 'TESZT Karácsony', 'weight' => 13,
            'start_date' => '2026-12-24', 'end_date' => '2026-12-27',
        ]);
        \Eloquent\CalMass::forgetPeriodCache();
    }

    protected function tearDown(): void {
        DB::rollBack();
        \Eloquent\CalMass::forgetPeriodCache();
        parent::tearDown();
    }

    private function mise(int $id, ?int $periodId, string $kezdes, ?array $rrule): \Eloquent\CalMass {
        $mise = new \Eloquent\CalMass();
        $mise->id = $id;
        $mise->church_id = 1;
        $mise->period_id = $periodId;
        $mise->title = 'Szentmise';
        $mise->types = [];
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->start_date = $kezdes;
        $mise->rrule = $rrule;

        return $mise;
    }

    /** Pontosan a két hibás (100580, 107955) és a helyes (115349) sor alakja. */
    private function karacsonyiSzabaly(string $dtstart, int $nap): array {
        return ['freq' => 'monthly', 'until' => '2026-12-26T23:59:59', 'bymonth' => 12,
                'dtstart' => $dtstart, 'bymonthday' => [$nap]];
    }

    /** @return array{0: array, 1: string[]} az egyetlen időszak-példány szabálya és alkalmai */
    private function general(\Eloquent\CalMass $mise): array {
        $sorok = \Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [], [2026]);
        self::assertCount(1, $sorok);

        $rrule = reset($sorok)['rrule'];
        $alkalmak = array_map(
            fn($d) => $d->format('Y-m-d H:i'),
            (new \SimpleRRule($rrule))->getOccurrences()
        );

        return [$rrule, $alkalmak];
    }

    /** A hiba magva: a 24:00-ás sor most pontosan úgy generálódik, mint a helyes. */
    public function testA24OrasSorUgyanaztAdjaMintAHelyesEjfeliMise(): void {
        [$hibas, $hibasAlkalmai] = $this->general($this->mise(-1, $this->karacsony, '2026-12-24T24:00:00',
            $this->karacsonyiSzabaly('2026-12-24T24:00:00', 24)));
        [$helyes, $helyesAlkalmai] = $this->general($this->mise(-2, $this->karacsony, '2026-12-24T00:00:00',
            $this->karacsonyiSzabaly('2026-12-24T00:00:00', 25)));

        self::assertSame([25], $hibas['bymonthday'], 'A nap a következő nap.');
        self::assertSame($helyes, $hibas);
        self::assertSame($helyesAlkalmai, $hibasAlkalmai);
    }

    /** A helyes sor generált szabálya ugyanaz, mint a javítás előtt. */
    public function testAHelyesEjfeliMiseNemMozdul(): void {
        [$rrule] = $this->general($this->mise(-2, $this->karacsony, '2026-12-24T00:00:00',
            $this->karacsonyiSzabaly('2026-12-24T00:00:00', 25)));

        self::assertSame('2026-12-24T00:00:00+01:00', $rrule['dtstart']);
        self::assertSame('2026-12-26T23:59:59+01:00', $rrule['until']);
        self::assertSame([25], $rrule['bymonthday']);
        self::assertSame(12, $rrule['bymonth']);
    }

    /**
     * Az egyszeri alkalomnál a Carbon átfordítása eddig is megmaradt: az ideiglenes
     * időszak a 24:00-ból számolt napon kezdődik. Itt nincs mit javítani, csak rögzítjük.
     */
    public function testAzEgyszeri24OrasAlkalomAKovetkezoNapra(): void {
        [, $alkalmak] = $this->general($this->mise(-3, null, '2026-12-24T24:00:00',
            ['freq' => 'daily', 'count' => 1, 'dtstart' => '2026-12-24T24:00:00']));

        self::assertSame(['2026-12-25 00:00'], $alkalmak);
    }

    /**
     * A heti szabályt nem írjuk át (az időszak utolsó napja után kilógna): az ilyen sor
     * úgy generálódik, ahogy eddig. A migráció sem nyúl hozzá; kézzel kell eldönteni.
     */
    public function testANemPontosanAtirhatoSorUgyMaradAhogyEddig(): void {
        [$rrule] = $this->general($this->mise(-4, $this->karacsony, '2026-12-24T24:00:00',
            ['freq' => 'weekly', 'until' => '2026-12-26T23:59:59', 'dtstart' => '2026-12-24T24:00:00', 'byweekday' => ['SA']]));

        self::assertSame('2026-12-24T00:00:00+01:00', $rrule['dtstart']);
        self::assertSame(['SA'], $rrule['byweekday']);
    }

    /* --- a migráció --- */

    /** @return string[] a migráció utasításai, megjegyzések nélkül */
    private function migracioUtasitasai(): array {
        $fajl = dirname(__DIR__, 3) . self::MIGRACIO;
        if (!is_readable($fajl)) {
            self::markTestSkipped('a migráció nem olvasható ebben a környezetben: ' . $fajl);
        }

        $sorok = array_filter(
            explode("\n", (string) file_get_contents($fajl)),
            fn($sor) => !str_starts_with(ltrim($sor), '--')
        );

        return array_values(array_filter(array_map('trim', explode(';', implode("\n", $sorok)))));
    }

    /** @return array{0: int, 1: array[]} az átírt sorok száma és az ellenőrző listák, sorrendben */
    private function migralj(): array {
        $atirt = 0;
        $listak = [];
        foreach ($this->migracioUtasitasai() as $utasitas) {
            if (stripos($utasitas, 'UPDATE') === 0) {
                $atirt += DB::update($utasitas);
            } else {
                $listak[] = DB::select($utasitas);
            }
        }

        return [$atirt, $listak];
    }

    /**
     * A migráció a mai budapesti napot írja az `updated_at`-be (a PHP is ezt látja, az
     * index vízjele is ebből van); ha az adatbázis nem ismeri a zónát, a saját napját.
     * A teszt munkamenete +05:00-s (`dbconnect()`), ezért a puszta CURDATE() este 20 után
     * már a holnapot adná.
     */
    private static function maiNap(): string {
        $budapest = DB::selectOne("SELECT CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'Europe/Budapest') AS bp")->bp;

        return $budapest !== null ? date('Y-m-d') : DB::selectOne('SELECT CURDATE() AS d')->d;
    }

    private function sor(?int $periodId, string $kezdes, ?array $rrule, int $churchId = 1): int {
        return DB::table('cal_masses')->insertGetId([
            'church_id' => $churchId,
            'period_id' => $periodId,
            'title' => 'TESZT #958',
            'types' => '[]',
            'rite' => 'ROMAN_CATHOLIC',
            'start_date' => $kezdes,
            'rrule' => $rrule === null ? null : json_encode($rrule),
            'lang' => 'hu',
            'created_at' => '2026-01-03',
            'updated_at' => '2026-01-03',
        ]);
    }

    /**
     * A migráció pontosan azt írja ki, amit a generálás a memóriában olvas
     * (`CalMass::midnight24ToNextDay()`) — se többet, se kevesebbet.
     */
    public function testAMigracioUgyanaztIrjaAtMintAKod(): void {
        $hetiSzombat = ['freq' => 'weekly', 'until' => '2026-12-26T23:59:59', 'dtstart' => '2026-12-24T24:00:00', 'byweekday' => ['SA']];
        $esetek = [
            'dec. 24. 24:00' => [$this->karacsony, '2026-12-24T24:00:00', $this->karacsonyiSzabaly('2026-12-24T24:00:00', 24)],
            'dec. 25. 24:00' => [$this->karacsony, '2026-12-24T24:00:00', $this->karacsonyiSzabaly('2026-12-24T24:00:00', 25)],
            'dec. 26. 24:00, kilógna' => [$this->karacsony, '2026-12-24T24:00:00', $this->karacsonyiSzabaly('2026-12-24T24:00:00', 26)],
            'bymonth tömbként' => [$this->karacsony, '2026-12-24T24:00:00', ['bymonth' => [12]] + $this->karacsonyiSzabaly('2026-12-24T24:00:00', 24)],
            'nap szövegként, nem egyértelmű' => [$this->karacsony, '2026-12-24T24:00:00', ['bymonthday' => ['24']] + $this->karacsonyiSzabaly('2026-12-24T24:00:00', 24)],
            'karácsonyi, még egy szabálymezővel' => [$this->karacsony, '2026-12-24T24:00:00', $this->karacsonyiSzabaly('2026-12-24T24:00:00', 24) + ['interval' => 1]],
            'a helyes éjféli mise' => [$this->karacsony, '2026-12-24T00:00:00', $this->karacsonyiSzabaly('2026-12-24T00:00:00', 25)],
            'heti szombat 24:00' => [$this->karacsony, '2026-12-24T24:00:00', $hetiSzombat],
            'egyszeri, évváltással' => [null, '2026-12-31T24:00:00', ['freq' => 'daily', 'count' => 1, 'dtstart' => '2026-12-31T24:00:00']],
            'egyszeri, szabály nélkül' => [null, '2026-02-28T24:00', null],
        ];

        $idk = [];
        foreach ($esetek as $nev => [$periodId, $kezdes, $rrule]) {
            $idk[$nev] = $this->sor($periodId, $kezdes, $rrule);
        }

        [, $listak] = $this->migralj();

        foreach ($esetek as $nev => [$periodId, $kezdes, $rrule]) {
            $utana = DB::table('cal_masses')->where('id', $idk[$nev])->first();
            $vart = \Eloquent\CalMass::midnight24ToNextDay([
                'period_id' => $periodId, 'start_date' => $kezdes, 'rrule' => $rrule,
            ]);

            if ($vart === null) {
                self::assertSame($kezdes, $utana->start_date, "$nev: nem nyúlhat hozzá");
                self::assertEquals($rrule, json_decode((string) $utana->rrule, true), "$nev: nem nyúlhat hozzá");
                self::assertSame('2026-01-03', (string) $utana->updated_at, "$nev: nem nyúlhat hozzá");
                continue;
            }

            self::assertSame($vart['start_date'], $utana->start_date, $nev);
            self::assertEquals($vart['rrule'], $utana->rrule === null ? null : json_decode($utana->rrule, true), $nev);
            self::assertSame(self::maiNap(), (string) $utana->updated_at, "$nev: az ES-újraindexelés ebből tudja");
        }

        self::assertSame('2026-12-25T00:00:00', DB::table('cal_masses')->where('id', $idk['dec. 24. 24:00'])->value('start_date'));

        // A 3. lista a 24 órás maradék: pontosan az, amit a kód sem ír át.
        $maradt = array_keys(array_filter($idk, fn($id) => in_array($id, array_column($listak[0], 'id'))));
        $kodSemIrjaAt = array_keys(array_filter($esetek, fn($eset) => str_contains($eset[1], 'T24')
            && \Eloquent\CalMass::midnight24ToNextDay(['period_id' => $eset[0], 'start_date' => $eset[1], 'rrule' => $eset[2]]) === null));
        self::assertEqualsCanonicalizing($kodSemIrjaAt, $maradt);

        // Második futásra nincs mit átírnia.
        self::assertSame(0, $this->migralj()[0]);
    }

    /**
     * Az `updated_at` este is a budapesti nap. A teszt munkamenete +05:00-s, ott dec. 19.
     * 20:30-kor (budapesti idő) már dec. 20. van: a CURDATE() ezt írná. A mariadb
     * parancssor UTC-s, ott éjfél és 01:00 között a tegnapot, és az újraindexelés elmaradna.
     */
    public function testAzUpdatedAtEsteIsABudapestiNap(): void {
        if (DB::selectOne("SELECT CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'Europe/Budapest') AS bp")->bp === null) {
            self::markTestSkipped('az adatbázis nem ismeri az Europe/Budapest zónát');
        }
        $id = $this->sor($this->karacsony, '2026-12-24T24:00:00', $this->karacsonyiSzabaly('2026-12-24T24:00:00', 24));

        DB::statement('SET timestamp = 1797708600'); // 2026-12-19 19:30 UTC
        try {
            $this->migralj();
        } finally {
            DB::statement('SET timestamp = DEFAULT');
        }

        self::assertSame('2026-12-19', (string) DB::table('cal_masses')->where('id', $id)->value('updated_at'));
    }

    /**
     * A 4. lista a szenteste 00 órás misét mutatja: a régi szerkesztő így mentette ki a
     * 24:00-ás sort, ha újramentették. Ez is a 23-áról 24-ére virradó éjjel jelenik meg,
     * de nem 24:00, ezért a migráció nem írja át, és a 3. lista sem látja.
     */
    public function testANegyedikListaASzenteste00OrasMisetMutatja(): void {
        $szabaly = fn(string $kezdes, int $nap) => $this->karacsonyiSzabaly($kezdes, $nap);

        // Az 1-es templomnál már van 25-ei éjféli mise (mint a 4522-nél a 107959), a 2-esnél nincs.
        $ujramentett = $this->sor($this->karacsony, '2026-12-24T00:00:00', $szabaly('2026-12-24T00:00:00', 24));
        $meglevoEjfeli = $this->sor($this->karacsony, '2026-12-24T00:01:00', $szabaly('2026-12-24T00:01:00', 25));
        $parNelkul = $this->sor($this->karacsony, '2026-12-24T00:00:00', $szabaly('2026-12-24T00:00:00', 24), 2);
        // Ezek rendben vannak: a helyes éjféli mise és a szentesti esti mise.
        $helyes = $this->sor($this->karacsony, '2026-12-24T00:00:00', $szabaly('2026-12-24T00:00:00', 25), 3);
        $este = $this->sor($this->karacsony, '2026-12-24T22:00:00', $szabaly('2026-12-24T22:00:00', 24), 3);

        [, $listak] = $this->migralj();

        self::assertCount(2, $listak, 'A 3. és a 4. lista.');
        $sajat = array_filter(end($listak), fn($sor) => in_array($sor->id, [$ujramentett, $meglevoEjfeli, $parNelkul, $helyes, $este]));
        $mutatott = array_column($sajat, 'mar_van_ejfeli', 'id');
        ksort($mutatott);

        self::assertSame([$ujramentett => (string) $meglevoEjfeli, $parNelkul => null], $mutatott);
        self::assertSame('2026-12-24T00:00:00', DB::table('cal_masses')->where('id', $ujramentett)->value('start_date'),
            'A migráció ehhez nem nyúl, kézzel kell javítani.');
    }
}
