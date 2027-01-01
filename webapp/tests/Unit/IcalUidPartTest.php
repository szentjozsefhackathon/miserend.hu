<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Az évhatáron kettévágott időszak-példány két része nem kaphatja ugyanazt a UID-et,
 * különben a naptárprogram az egyiket eldobja.
 */
final class IcalUidPartTest extends TestCase {

    public function testAJanuarbanKezdodoReszToldalekotKap(): void {
        $resz = ['rrule' => ['freq' => 'weekly', 'dtstart' => '2027-01-01T07:30:00+01:00']];
        self::assertSame('-2027', \Html\Church\Ical::uidPartSuffix($resz));
    }

    public function testAzElsoReszUidjeNemValtozik(): void {
        $resz = ['rrule' => ['freq' => 'weekly', 'dtstart' => '2026-10-25T07:30:00+01:00']];
        self::assertSame('', \Html\Church\Ical::uidPartSuffix($resz));
    }

    public function testDtstartNelkulNincsToldalek(): void {
        self::assertSame('', \Html\Church\Ical::uidPartSuffix(['rrule' => ['freq' => 'daily']]));
        self::assertSame('', \Html\Church\Ical::uidPartSuffix([]));
    }
}
