<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use Carbon\Carbon;

/**
 * #ISSUE: a `service_times` export (Horarios de Misa) a `Church::MassRRulesByPeriod`
 * `start_date`-jéből írja ki a misét: `date('l H:i')`, időszak nélkül a dátummal együtt.
 * A `kiirva()` pontosan ezt a formát állítja elő.
 *
 * Tranzakcióban fut, tearDown-ban rollback. A „ma" rögzített: 2026-12-19, szombat.
 */
final class MassRRulesByPeriodTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();
        \Eloquent\CalMass::forgetPeriodCache();
        Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'Europe/Budapest'));
    }

    protected function tearDown(): void {
        Carbon::setTestNow();
        \Eloquent\CalMass::forgetPeriodCache();
        DB::rollBack();
        parent::tearDown();
    }

    private function templom(): int {
        return DB::table('templomok')->insertGetId([
            'nev'        => 'service_times teszt',
            'frissites'  => '2020-01-01',
            'ok'         => 'i',
            'plebania'   => '', 'leiras' => '', 'megjegyzes' => '', 'misemegj' => '',
            'bucsu'      => '', 'adminmegj' => '', 'log' => '',
            'lat'        => 47.5, 'lon' => 19.0,
        ]);
    }

    /**
     * @param array<int,array{0:string,1:string}> $peldanyok [első nap, utolsó nap] párok;
     *        a tárolt `end_date` kizáró, ezért egy nappal későbbre kerül.
     */
    private function idoszak(string $nev, int $suly, array $peldanyok): int {
        $id = DB::table('cal_periods')->insertGetId(['name' => $nev, 'weight' => $suly]);
        foreach ($peldanyok as [$tol, $ig]) {
            DB::table('cal_generated_periods')->insert([
                'period_id' => $id, 'name' => $nev, 'weight' => $suly,
                'start_date' => $tol,
                'end_date' => Carbon::parse($ig)->addDay()->toDateString(),
            ]);
        }
        return $id;
    }

    private function mise(int $templom, ?int $idoszak, array $rrule): int {
        return DB::table('cal_masses')->insertGetId([
            'church_id'  => $templom,
            'period_id'  => $idoszak,
            'title'      => 'Szentmise',
            'rite'       => 'ROMAN_CATHOLIC',
            'lang'       => 'hu',
            'comment'    => '',
            'start_date' => $rrule['dtstart'],
            'rrule'      => json_encode($rrule),
        ]);
    }

    /** @return array<int,string> mise-azonosító => a sor eleje, ahogy a service_times kiírja */
    private function kiirva(int $templom): array {
        $sorok = [];
        foreach (\Eloquent\Church::find($templom)->MassRRulesByPeriod as $idoszak) {
            foreach ($idoszak['massrules'] as $mise) {
                $t = strtotime($mise['start_date']);
                $sorok[$mise['id']] = (isset($idoszak['name']) ? '' : date('Y-m-d', $t) . ', ')
                    . date('l H:i', $t);
            }
        }
        return $sorok;
    }

    private function egeszEv(): int {
        return $this->idoszak('TESZT egész év', 1, [
            ['2026-01-01', '2026-12-31'], ['2027-01-01', '2027-12-31'],
        ]);
    }

    /**
     * Élesben a 4553-as templom két miséjének kezdete `2026-01-01TNaN:NaN:NaN` (#1010).
     * A generátor kihagyja őket, a `MassRRulesByPeriod` viszont kivételt dobott, és az
     * `Api\Service_times` minden templom helyett csak a hibaüzenetet adta vissza.
     */
    public function testAzErtelmezhetetlenKezdetuMiseNemViszielAzExportot(): void {
        $templom = $this->templom();
        $idoszak = $this->egeszEv();
        $jo = $this->mise($templom, $idoszak, [
            'freq' => 'weekly', 'dtstart' => '2026-01-04T10:00:00', 'byweekday' => ['SU'],
        ]);
        $this->mise($templom, $idoszak, [
            'freq' => 'monthly', 'dtstart' => '2026-01-01TNaN:NaN:NaN',
            'bysetpos' => 1, 'byweekday' => ['SU'],
        ]);

        self::assertSame([$jo => 'Sunday 10:00'], $this->kiirva($templom),
            'a hibás mise kimarad, a többi megmarad');
    }

    // ---- a dátumhoz kötött szabály napja a szerver következő alkalmáé ----------

    /**
     * Az átállás a 2026-os hét-napot is elmentette (#979): 2026. jan. 1. csütörtök volt,
     * 2027. jan. 1. péntek. A szerver (keresés, nyomtatható miserend) pénteken adja,
     * az export eddig csütörtököt írt — hét-nap nélkül is, a 2026-os `dtstart`-ból.
     */
    public function testAzUjeviMiseAKovetkezoUjevNapjatKapja(): void {
        $templom = $this->templom();
        $ujev = $this->idoszak('TESZT Újév', 15, [
            ['2026-01-01', '2026-01-01'], ['2027-01-01', '2027-01-01'],
        ]);
        $hetnappal = $this->mise($templom, $ujev, [
            'freq' => 'yearly', 'count' => 1, 'until' => '2026-01-01T23:59:59',
            'dtstart' => '2026-01-01T08:00:00', 'byweekday' => ['TH'],
        ]);
        $hetnapNelkul = $this->mise($templom, $ujev, [
            'freq' => 'yearly', 'count' => 1, 'dtstart' => '2026-01-01T10:00:00',
        ]);

        $sorok = $this->kiirva($templom);
        self::assertSame('Friday 08:00', $sorok[$hetnappal]);
        self::assertSame('Friday 10:00', $sorok[$hetnapNelkul]);
    }

    /**
     * Az „Egész évben" időszak régi egynapos sorai: a szerver az időszak első napjára,
     * jan. 1-jére teszi őket, az elavult hét-nap nem számít (a régi kimenet: szerda).
     */
    public function testAzEgeszEviEvesMiseNemAzElavultHetNapotKapja(): void {
        $templom = $this->templom();
        $mise = $this->mise($templom, $this->egeszEv(), [
            'freq' => 'yearly', 'count' => 1, 'until' => '2026-12-31T23:59:59',
            'dtstart' => '2026-01-01T18:00:00', 'byweekday' => ['WE'],
        ]);

        self::assertSame('Friday 18:00', $this->kiirva($templom)[$mise]);
    }

    /** Időszak nélkül a dátum is kimegy: a `bymonth`/`bymonthday` dönt, nem a `dtstart`. */
    public function testAzIdoszakNelkuliEvesMiseAKovetkezoDatumotKapja(): void {
        $templom = $this->templom();
        $mise = $this->mise($templom, null, [
            'freq' => 'yearly', 'until' => '2026-12-31T23:59:59',
            'dtstart' => '2026-01-01T11:00:00', 'bymonth' => [11], 'bymonthday' => [1],
        ]);

        self::assertSame('2027-11-01, Monday 11:00', $this->kiirva($templom)[$mise]);
    }

    /** A karácsonyi, hónap napjára szóló szabály a 2025-ös `dtstart` napját írta (szerda). */
    public function testAKaracsonyiMiseAKovetkezoAlkalomNapjatKapja(): void {
        $templom = $this->templom();
        $karacsony = $this->idoszak('TESZT Karácsony', 13, [
            ['2026-12-24', '2026-12-26'], ['2027-12-24', '2027-12-26'],
        ]);
        $mise = $this->mise($templom, $karacsony, [
            'freq' => 'monthly', 'until' => '2025-12-26T23:59', 'bymonth' => 12,
            'dtstart' => '2025-12-24T16:00:00', 'bymonthday' => [24],
        ]);

        self::assertSame('Thursday 16:00', $this->kiirva($templom)[$mise]);
    }

    /**
     * Mozgó ünnep: a nap az időszak generált példányából jön. A `dtstart` hónapja és
     * napja 2027-ben kedd lenne (máj. 25.), a pünkösdhétfő máj. 17., hétfő.
     */
    public function testAMozgoUnnepAzIdoszakNapjatKapja(): void {
        $templom = $this->templom();
        $punkosd = $this->idoszak('TESZT Pünkösdhétfő', 15, [
            ['2026-05-25', '2026-05-25'], ['2027-05-17', '2027-05-17'],
        ]);
        $mise = $this->mise($templom, $punkosd, [
            'freq' => 'yearly', 'count' => 1, 'dtstart' => '2026-05-25T10:00:00',
        ]);

        self::assertSame('Monday 10:00', $this->kiirva($templom)[$mise]);
    }

    /**
     * A hét-naphoz kötött szabály napja nem függ a dátumtól: marad a szabályból számolt
     * nap, akkor is, ha a következő alkalom más napra esik (szombatról nézve a hétfő).
     */
    public function testAHetNaphozKotottSzabalyNapjaNemValtozik(): void {
        $templom = $this->templom();
        $idoszak = $this->egeszEv();
        $ketNap = $this->mise($templom, $idoszak, [
            'freq' => 'weekly', 'dtstart' => '2026-01-02T07:00:00', 'byweekday' => ['MO', 'FR'],
        ]);
        $vasarnap = $this->mise($templom, $idoszak, [
            'freq' => 'weekly', 'dtstart' => '2026-01-01T09:00:00', 'byweekday' => ['SU'],
        ]);
        $elsoPentek = $this->mise($templom, $idoszak, [
            'freq' => 'monthly', 'dtstart' => '2026-01-01T18:00:00',
            'bysetpos' => 1, 'byweekday' => ['FR'],
        ]);

        $sorok = $this->kiirva($templom);
        self::assertSame('Friday 07:00', $sorok[$ketNap]);
        self::assertSame('Sunday 09:00', $sorok[$vasarnap]);
        self::assertSame('Friday 18:00', $sorok[$elsoPentek]);
    }

    /** Az elmúlt egyszeri alkalomnak nincs következője: a saját napja marad. */
    public function testAzElmultEgyszeriAlkalomASajatNapjatTartja(): void {
        $templom = $this->templom();
        $mise = $this->mise($templom, null, [
            'freq' => 'daily', 'count' => 1, 'dtstart' => '2026-04-03T15:00:00',
        ]);

        self::assertSame('2026-04-03, Friday 15:00', $this->kiirva($templom)[$mise]);
    }
}
