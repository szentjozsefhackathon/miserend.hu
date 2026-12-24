<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * #981: a darabszámos szabály (`count`) az évhatáron kettévágott időszak-példányban.
 *
 * A `generateMassPeriodInstancesForYears()` az évhatáron átnyúló példányt (Téli
 * időszámítás: 10-25 – 03-28) két darabban adja ki, és a jan. 1-jei darab elölről
 * kezdte a számolást. A fejlesztői adatban a 98098-as egyszeri mise (40-es templom,
 * `{"freq": "daily", "count": 1}`) így 2026. és 2027. jan. 1-jére is alkalmat kapott a
 * keresésben, az API-ban, az sqlite-exportban, az iCal-ban és a nyomtatható
 * miserendben. A naptárban nem: a `MassUtil.createCalendarEvent()` a példány első
 * napjától számol, és az évhatáron nem vág.
 *
 * A várt alkalmak tehát a naptáréi: a darabszám a példány első napjától fogy.
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
final class CountRuleYearSplitTest extends TestCase {

    private const EVEK = [2026, 2027];

    private int $telPeriodId;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();
        \Eloquent\CalMass::forgetPeriodCache();

        // A Téli időszámítás két példánya, ahogy a fejlesztői adatban áll.
        $this->telPeriodId = $this->idoszak('TESZT tél', [
            ['2025-10-26', '2026-03-28'],
            ['2026-10-25', '2027-03-27'],
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();
        \Eloquent\CalMass::forgetPeriodCache();
        parent::tearDown();
    }

    /**
     * @param array<int, array{0:string,1:string}> $peldanyok [első nap, UTOLSÓ nap]
     *
     * A tárolt `end_date` kizáró, ezért egy nappal későbbre kerül, ahogy a
     * `CalPeriod::generateCalGeneratedPeriods()` is írja.
     */
    private function idoszak(string $nev, array $peldanyok): int {
        $id = DB::table('cal_periods')->insertGetId(['name' => $nev, 'weight' => 4]);
        foreach ($peldanyok as [$tol, $ig]) {
            DB::table('cal_generated_periods')->insert([
                'period_id' => $id, 'name' => $nev, 'weight' => 4,
                'start_date' => $tol,
                'end_date' => Carbon::parse($ig)->addDay()->toDateString(),
            ]);
        }
        return $id;
    }

    private function mise(int $periodId, array $rrule, array $exdate = []): \Eloquent\CalMass {
        $mise = new \Eloquent\CalMass();
        $mise->id = 1;
        $mise->church_id = 1;
        $mise->period_id = $periodId;
        $mise->title = 'Szentmise';
        $mise->types = [];
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->start_date = $rrule['dtstart'];
        $mise->rrule = $rrule;
        $mise->exdate = $exdate;
        return $mise;
    }

    /** @return array<int, array> a generált időszak-példányok */
    private function peldanyok(\Eloquent\CalMass $mise): array {
        return \Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [], self::EVEK);
    }

    /** @return string[] az alkalmak 'Y-m-d H:i' alakban, budapesti időben, időrendben */
    private function alkalmak(\Eloquent\CalMass $mise): array {
        $ki = [];
        foreach ($this->peldanyok($mise) as $sor) {
            foreach ((new \SimpleRRule($sor['rrule']))->getOccurrences() as $alkalom) {
                $ki[] = Carbon::instance($alkalom)->setTimezone('Europe/Budapest')->format('Y-m-d H:i');
            }
        }
        sort($ki);
        return $ki;
    }

    /**
     * A riport esete, a 98098-as mise szabályával. A naptár a példány első napjára teszi
     * (2025-10-26, 2026-10-25), és ebből az ablakba csak a 2026-os esik.
     */
    public function testAzEgyszeriMiseJanuar1JenNemJelenikMegUjra(): void {
        $mise = $this->mise($this->telPeriodId,
            ['freq' => 'daily', 'count' => 1, 'dtstart' => '2026-02-22T07:00:00']);

        self::assertSame(['2026-10-25 07:00'], $this->alkalmak($mise));
    }

    /** Az elfogyott darabszámú jan. 1-jei darab ki sem kerül, üres sor sem marad utána. */
    public function testAzElfogyottDarabNemKerulKi(): void {
        $mise = $this->mise($this->telPeriodId,
            ['freq' => 'daily', 'count' => 1, 'dtstart' => '2026-02-22T07:00:00']);

        $kezdetek = array_column($this->peldanyok($mise), 'start_date');

        self::assertSame(['2026-10-25'], $kezdetek);
    }

    /** Az éves, egy alkalmas szabály (a szerkesztő `Renum.YEARLY`-ja) ugyanígy. */
    public function testAzEvesEgyAlkalmasSzabalyIsAPeldanyElejenMarad(): void {
        $mise = $this->mise($this->telPeriodId,
            ['freq' => 'yearly', 'count' => 1, 'dtstart' => '2025-10-26T10:00:00']);

        self::assertSame(['2026-10-25 10:00'], $this->alkalmak($mise));
    }

    /**
     * Több alkalomnál a jan. 1-jei darab a maradékot kapja, nem a teljes darabszámot.
     * Mindkét példány 12 vasárnapjából 10 esik az évhatár elé: az elsőből 2026-ra, a
     * másodikból 2027-re 2-2 marad. Javítás előtt mindkét jan. 1-jei darab újabb 12-t kapott.
     */
    public function testATobbAlkalmasSzabalyAzEvhatarontFolytatodik(): void {
        $mise = $this->mise($this->telPeriodId,
            ['freq' => 'weekly', 'count' => 12, 'byweekday' => ['SU'], 'dtstart' => '2026-10-25T08:00:00']);

        self::assertSame([
            // az első példány (2025-10-26-tól) 11. és 12. vasárnapja
            '2026-01-04 08:00', '2026-01-11 08:00',
            // a második példány mind a 12
            '2026-10-25 08:00', '2026-11-01 08:00', '2026-11-08 08:00', '2026-11-15 08:00',
            '2026-11-22 08:00', '2026-11-29 08:00', '2026-12-06 08:00', '2026-12-13 08:00',
            '2026-12-20 08:00', '2026-12-27 08:00', '2027-01-03 08:00', '2027-01-10 08:00',
        ], $this->alkalmak($mise));
    }

    /**
     * Ha az első darabra nem jut alkalom, a második a teljes darabszámot kapja: a
     * szerdán (2026-12-30) induló példány első vasárnapja már 2027-re esik.
     */
    public function testHaAzElsoDarabUresAMasodikMindentMegkap(): void {
        $periodId = $this->idoszak('TESZT szerdától', [['2026-12-30', '2027-01-31']]);
        $mise = $this->mise($periodId,
            ['freq' => 'weekly', 'count' => 2, 'byweekday' => ['SU'], 'dtstart' => '2026-12-30T09:00:00']);

        self::assertSame(['2027-01-03 09:00', '2027-01-10 09:00'], $this->alkalmak($mise));
    }

    /**
     * A kivett nap is fogy a darabszámból (RFC 5545), a naptár rrule.js-e is így számol:
     * dec. 30., (dec. 31. kivéve), jan. 1. — és nem jan. 1–3.
     */
    public function testAKivettNapIsFogyADarabszambol(): void {
        $periodId = $this->idoszak('TESZT szerdától', [['2026-12-30', '2027-01-31']]);
        $mise = $this->mise($periodId,
            ['freq' => 'daily', 'count' => 3, 'dtstart' => '2026-12-30T18:00:00'],
            ['2026-12-31']);

        self::assertSame(['2026-12-30 18:00', '2027-01-01 18:00'], $this->alkalmak($mise));
    }

    /**
     * Az éjféli alkalom pont a jan. 1-jei darab kezdetére esik, tehát az évhatár előtt
     * még nem fogyott el: karácsonyi időben péntek éjfél, két alkalom, dec. 25. és jan. 1.
     */
    public function testAJanuar1EjfeliAlkalomAJanuariDarabbaTartozik(): void {
        $periodId = $this->idoszak('TESZT karácsony', [['2026-12-24', '2027-01-06']]);
        $mise = $this->mise($periodId,
            ['freq' => 'weekly', 'count' => 2, 'byweekday' => ['FR'], 'dtstart' => '2026-12-25T00:00:00']);

        self::assertSame(['2026-12-25 00:00', '2027-01-01 00:00'], $this->alkalmak($mise));
    }

    /**
     * Amit a SimpleRRule nem tud kibontani, az a tárolt darabszámmal megy tovább, mint a
     * javítás előtt. A generálás nem állhat meg miatta: az sqlite-export egy kivételtől
     * egészében leállna, minden templommal együtt.
     */
    public function testAKiNemBonthatoSzabalyNemAllitjaMegAGeneralast(): void {
        $mise = $this->mise($this->telPeriodId,
            ['freq' => 'hourly', 'count' => 2, 'dtstart' => '2026-10-25T08:00:00']);

        // A szándékos hibasor ne a teszt kimenetébe menjen.
        $fajl = tempnam(sys_get_temp_dir(), 'naplo');
        $naplo = ini_set('error_log', $fajl);
        try {
            $peldanyok = $this->peldanyok($mise);
            $sorok = (string) file_get_contents($fajl);
        } finally {
            ini_set('error_log', (string) $naplo);
            unlink($fajl);
        }

        self::assertSame(['2026-01-01', '2026-10-25', '2027-01-01'], array_column($peldanyok, 'start_date'));
        self::assertSame([2, 2, 2], array_map(fn($p) => $p['rrule']['count'], $peldanyok));
        self::assertStringContainsString('[miserend] A(z) 1. mise darabszámát', $sorok);
    }

    /** A darabszám nélküli szabály jan. 1-jei darabja változatlanul megmarad. */
    public function testADarabszamNelkuliSzabalyJanuarbanIsMegvan(): void {
        $mise = $this->mise($this->telPeriodId,
            ['freq' => 'weekly', 'byweekday' => ['SU'], 'dtstart' => '2026-10-25T08:00:00']);

        $alkalmak = $this->alkalmak($mise);

        self::assertContains('2026-01-04 08:00', $alkalmak);
        self::assertContains('2027-01-03 08:00', $alkalmak);
        self::assertContains('2027-03-21 08:00', $alkalmak);
    }
}
