<?php

use PHPUnit\Framework\TestCase;

/**
 * A feed EXDATE-sorai az importálóban (`parseIcsEvents()` + `extractExDates()`).
 *
 * RFC 5545 szerint az EXDATE paraméter nélkül is jöhet (`EXDATE:…Z`, UTC-ben), és egy
 * sorban több értéket is hozhat, vesszővel. Eddig a paraméter nélküli sor elveszett, a
 * vesszős pedig kivételt dobott, ami az egész naptár importját leállította.
 */
final class IcsExdateLinesTest extends TestCase {

    /** @return string[] a mise `exdate` oszlopa, ahogy az importáló a sorokból menti */
    private function kizartak(string ...$sorok): array {
        $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\n"
            . "DTSTART;TZID=Europe/Budapest:20251207T100000\r\nRRULE:FREQ=WEEKLY;BYDAY=SU\r\n"
            . implode("\r\n", $sorok)
            . "\r\nSUMMARY:Szentmise\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $osztaly = new ReflectionClass(\ExternalCalendarImporter::class);
        $feldolgoz = $osztaly->getMethod('parseIcsEvents');
        $feldolgoz->setAccessible(true);
        $kizartak = $osztaly->getMethod('extractExDates');
        $kizartak->setAccessible(true);

        return $kizartak->invoke(null, $feldolgoz->invoke(null, $ics)[0]);
    }

    /** @return string[] a csak dátumos értékek (a kizárt napok), rendezve */
    private function napok(array $kizartak): array {
        $napok = array_values(array_unique(array_filter($kizartak,
            static fn($ertek) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $ertek))));
        sort($napok);
        return $napok;
    }

    /** A UTC-ben adott kizárás a budapesti napra esik: 23:00Z = másnap 0:00. */
    public function testAParameterNelkuliUtcKizarasIsAtjon(): void {
        self::assertSame(['2025-12-25', '2026-01-04'],
            $this->napok($this->kizartak('EXDATE:20260104T090000Z', 'EXDATE:20251224T230000Z')));
    }

    public function testAVesszosErteklistaMindenNapjaAtjon(): void {
        self::assertSame(['2026-01-11', '2026-01-18'],
            $this->napok($this->kizartak('EXDATE;TZID=Europe/Budapest:20260111T100000,20260118T100000')));
        self::assertSame(['2026-02-01', '2026-02-08'],
            $this->napok($this->kizartak('EXDATE;VALUE=DATE:20260201,20260208')));
    }

    /** Az egyértékű, paraméteres sor (a fejlesztői feedek összes EXDATE-je) ugyanúgy megy. */
    public function testAzEgyertekuParameteresSorUgyanugyMegy(): void {
        $kizartak = $this->kizartak('EXDATE;TZID=Europe/Budapest:20260104T100000');

        self::assertContains('2026-01-04', $kizartak);
        self::assertContains('2026-01-04T10:00:00', $kizartak);
    }
}
