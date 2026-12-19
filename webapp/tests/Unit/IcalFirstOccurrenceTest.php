<?php

use PHPUnit\Framework\TestCase;

/**
 * Az iCal minden időszak-példányt az első alkalmával kezd.
 *
 * Ha egy példányra nem esik alkalom, az eddig a templom TELJES iCal-ját vitte el: a
 * feliratkozó naptár helyett HTML-hibaoldalt kapott. A fejlesztői adatban 33 templom
 * feedje állt így.
 */
final class IcalFirstOccurrenceTest extends TestCase {

    /** 2026 első negyedévében nincs ötödik vasárnap, a márciusi 29-e már túl van az időszakon. */
    private const URES = ['freq' => 'monthly', 'dtstart' => '2026-01-01T08:30:00',
        'until' => '2026-03-28T23:59:59', 'byweekday' => ['SU'], 'bysetpos' => 5];

    private const VASARNAPI = ['freq' => 'weekly', 'dtstart' => '2026-01-01T08:30:00',
        'until' => '2026-01-11T23:59:59', 'byweekday' => ['SU']];

    public function testAzAlkalomNelkuliPeldanyKimarad(): void {
        $periodusok = \Html\Church\Ical::withFirstOccurrence([
            ['mass_id' => 1, 'rrule' => self::URES],
            ['mass_id' => 2, 'rrule' => self::VASARNAPI],
        ]);

        self::assertSame([1], array_keys($periodusok), 'csak a vasárnapi példány marad');
        self::assertSame(2, $periodusok[1]['mass_id']);
    }

    public function testAKezdesAzElsoAlkalom(): void {
        $periodusok = \Html\Church\Ical::withFirstOccurrence([['mass_id' => 2, 'rrule' => self::VASARNAPI]]);

        // 2026. január 1. csütörtök: az első vasárnap 4-e.
        self::assertStringContainsString('Jan 04 2026 08:30:00', $periodusok[0]['start_date']);
    }
}
