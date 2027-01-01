<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * #979: a kiadott éves szabályban nincs hét-nap.
 *
 * A januári átállás az újévi misékre a 2026-os hét napját is elmentette:
 * `{freq: yearly, count: 1, byweekday: [TH]}`. A SimpleRRule az éves szabály napját a dtstart
 * dátumából veszi, a hét napját nem nézi, ezért a kereső 2027-ben is jan. 1-jén mutatja a misét.
 * A generált szabály viszont továbbvitte a BYDAY-t: az sqlite v5 a 2027. jan. 1-jei (péntek)
 * időszakra `FREQ=YEARLY;COUNT=1;UNTIL=…;BYDAY=TH`-t adott, az iCal ugyanezt péntek DTSTART-tal.
 * Az RFC szerint kibontó program (mobilapp, naptárprogram) ebből nem kap alkalmat.
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
final class YearlyRuleWeekdayExportTest extends TestCase {

    /** A 122193-as mise (56-os templom) tárolt szabálya. */
    private const UJEV = ['freq' => 'yearly', 'count' => 1, 'until' => '2026-01-01T23:59:59',
        'dtstart' => '2026-01-01T08:00:00', 'byweekday' => ['TH']];

    private int $ujevId;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();
        \Eloquent\CalMass::forgetPeriodCache();

        // Egynapos időszak, mint az Újév: a tárolt vég kizáró (01-01 → 01-02).
        $this->ujevId = DB::table('cal_periods')->insertGetId(['name' => 'TESZT Újév', 'weight' => 15]);
        DB::table('cal_generated_periods')->insert([
            'period_id' => $this->ujevId, 'name' => 'TESZT Újév', 'weight' => 15,
            'start_date' => '2027-01-01', 'end_date' => '2027-01-02',
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();
        \Eloquent\CalMass::forgetPeriodCache();
        parent::tearDown();
    }

    /** @return array<string,mixed> a mise 2027-es időszak-példánya */
    private function peldany(array $rrule): array {
        $mise = new \Eloquent\CalMass();
        $mise->church_id = 1;
        $mise->period_id = $this->ujevId;
        $mise->title = 'Szentmise';
        $mise->types = [];
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->start_date = $rrule['dtstart'];
        $mise->duration = 60;
        $mise->rrule = $rrule;

        $peldanyok = \Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [], [2027]);
        self::assertCount(1, $peldanyok);

        return reset($peldanyok);
    }

    /** @return array<string,mixed> az sqlite v5 sora */
    private function v5Sor(array $peldany): array {
        $r = new ReflectionClass(\Api\Sqlite::class);
        $api = $r->newInstanceWithoutConstructor();
        $verzio = $r->getProperty('version');
        $verzio->setAccessible(true);
        $verzio->setValue($api, 5);
        $metodus = $r->getMethod('massPeriodToRow');
        $metodus->setAccessible(true);

        return $metodus->invoke($api, $peldany, []);
    }

    /** @return string az iCal RRULE sorának értéke */
    private function icalRrule(array $peldany): string {
        $r = new ReflectionClass(\Html\Church\Ical::class);
        $metodus = $r->getMethod('rruleToString');
        $metodus->setAccessible(true);

        return $metodus->invoke($r->newInstanceWithoutConstructor(), $peldany['rrule'])['rrule'];
    }

    public function testAzSqliteV5SzabalyabanNincsHetnap(): void {
        $sor = $this->v5Sor($this->peldany(self::UJEV));

        self::assertSame('2027-01-01', $sor['datumtol']);
        self::assertSame('08:00:00', $sor['ido']);
        self::assertSame('FREQ=YEARLY;COUNT=1;UNTIL=20270101T225959Z', $sor['rrule']);
    }

    public function testAzIcalSzabalyabanSincsHetnap(): void {
        self::assertStringNotContainsString('BYDAY', $this->icalRrule($this->peldany(self::UJEV)));
    }

    /** A kereső, a nyomtatás és az iCal kezdete eddig is ezt adta: ez nem változik. */
    public function testASzerverAlkalmaJanuarElsejenMarad(): void {
        $alkalmak = (new \SimpleRRule($this->peldany(self::UJEV)['rrule']))->getOccurrences();

        self::assertSame(['2027-01-01 08:00'], array_values(array_map(
            fn($a) => $a->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i'),
            $alkalmak
        )));
    }

    public function testAHetiSzabalybanMaradAHetnap(): void {
        $heti = ['freq' => 'weekly', 'until' => '2026-01-01T23:59:59', 'dtstart' => '2026-01-01T08:00:00',
            'byweekday' => ['FR']];

        self::assertStringContainsString('BYDAY=FR', $this->v5Sor($this->peldany($heti))['rrule']);
    }
}
