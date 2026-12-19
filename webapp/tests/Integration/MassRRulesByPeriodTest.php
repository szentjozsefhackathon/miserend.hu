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
}
