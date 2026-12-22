<?php

use PHPUnit\Framework\TestCase;

/**
 * Az iCal UNTIL-je UTC-idő `Z`-vel, és nem áll COUNT mellett (RFC 5545).
 *
 * Eddig `UNTIL=20251223T225959` ment ki: UTC-számjegyek `Z` nélkül, amit a naptárprogram
 * helyi időnek olvasott. A COUNT=1-es éves szabályok mellett az UNTIL is ott állt.
 */
final class IcalUntilTest extends TestCase {

    public function testAHelyiNapVegeUtcbenZvel(): void {
        self::assertSame('20251223T225959Z', \Html\Church\Ical::untilValue('2025-12-23T23:59:59'));
    }

    public function testNyaronKetOraAzElteres(): void {
        self::assertSame('20260815T215959Z', \Html\Church\Ical::untilValue('2026-08-15T23:59:59'));
    }

    public function testACsakDatumosHatarANapVege(): void {
        self::assertSame('20261231T225959Z', \Html\Church\Ical::untilValue('2026-12-31'));
    }

    public function testCountMellettNincsUntil(): void {
        $sor = $this->rrule(['freq' => 'yearly', 'count' => 1, 'until' => '2027-01-01T23:59:59', 'dtstart' => '2027-01-01T10:00:00']);
        self::assertSame('FREQ=YEARLY;COUNT=1', $sor);
    }

    public function testCountNelkulMaradAzUntil(): void {
        $sor = $this->rrule(['freq' => 'weekly', 'byweekday' => ['SU'], 'until' => '2027-03-28T23:59:59', 'dtstart' => '2026-12-27T10:00:00']);
        self::assertSame('FREQ=WEEKLY;BYDAY=SU;UNTIL=20270328T215959Z', $sor);
    }

    /** Az éves szabály hét-napját a szerver nem nézi, az iCal sem adja ki. */
    public function testAzEvesSzabalyHetNapjaNemMegyKi(): void {
        $sor = $this->rrule(['freq' => 'yearly', 'count' => 1, 'byweekday' => ['TH'], 'until' => '2027-01-01T23:59:59', 'dtstart' => '2027-01-01T10:00:00']);
        self::assertSame('FREQ=YEARLY;COUNT=1', $sor);
    }

    /** A havi szabály hét-napja marad. */
    public function testAHaviSzabalyHetNapjaMarad(): void {
        $sor = $this->rrule(['freq' => 'monthly', 'bysetpos' => 1, 'byweekday' => ['FR'], 'until' => '2027-03-28T23:59:59', 'dtstart' => '2026-12-27T10:00:00']);
        self::assertSame('FREQ=MONTHLY;BYSETPOS=1;BYDAY=FR;UNTIL=20270328T215959Z', $sor);
    }

    private function rrule(array $rrule): string {
        $osztaly = new ReflectionClass(\Html\Church\Ical::class);
        $ical = $osztaly->newInstanceWithoutConstructor();
        $metodus = $osztaly->getMethod('rruleToString');
        return $metodus->invoke($ical, $rrule)['rrule'];
    }
}
