<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * #1009: az importált sorozat kizárt napjai (`EXDATE`).
 *
 * Az importáló a feed kizárt napjait a mise `exdate` oszlopába menti, a
 * `generateMassPeriodInstancesForYears()` period nélküli ága viszont csak a szabályból
 * dolgozott. A plébánia naptárában lemondott alkalom így a keresőbe, az API-ba, az
 * sqlite-exportba és a nyomtatott miserendre is kikerült.
 *
 * Az `exdate` oszlopot az importáló saját feldolgozása adja, így pontosan az, amit
 * élesben ment. Az alkalmakat úgy bontom ki, ahogy a keresőindex
 * (`ElasticsearchApi::updateMasses()`) és a nyomtatás: részenként `new SimpleRRule()`.
 */
final class MassPeriodImportExdateTest extends TestCase {

    /** Vasárnap 10-kor, 2024 óta, záródátum nélkül. */
    private const VASARNAP = ['freq' => 'weekly', 'byweekday' => ['SU'], 'dtstart' => '2024-01-07T10:00:00'];

    /** @return array a mise `exdate` oszlopa, ahogy az importáló a feed EXDATE-soraiból menti */
    private function importaltKizartak(string ...$sorok): array {
        $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\n" . implode("\r\n", $sorok) . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $osztaly = new ReflectionClass(\ExternalCalendarImporter::class);
        $feldolgoz = $osztaly->getMethod('parseIcsEvents');
        $feldolgoz->setAccessible(true);
        $kizartak = $osztaly->getMethod('extractExDates');
        $kizartak->setAccessible(true);

        return $kizartak->invoke(null, $feldolgoz->invoke(null, $ics)[0]);
    }

    private function mise(int $id, array $rrule, array $exdate): \Eloquent\CalMass {
        $mise = new \Eloquent\CalMass();
        $mise->id = $id;
        $mise->church_id = 1;
        $mise->external_calendar_id = 7;
        $mise->period_id = null;
        $mise->title = 'Szentmise';
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->start_date = $rrule['dtstart'];
        $mise->rrule = $rrule;
        $mise->exdate = $exdate;
        $mise->syncOriginal();
        return $mise;
    }

    /** @return array<int, array> a generált részek, évenként */
    private function reszek(\Eloquent\CalMass $mise, array $evek): array {
        $ki = [];
        foreach (\Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [1 => 'Europe/Budapest'], $evek) as $resz) {
            $ki[(int) substr($resz['start_date'], 0, 4)] = $resz;
        }
        return $ki;
    }

    /** @return string[] az alkalmak 'Y-m-d H:i' alakban, időrendben */
    private function alkalmak(array $reszek): array {
        $ki = [];
        foreach ($reszek as $resz) {
            foreach ((new \SimpleRRule($resz['rrule']))->getOccurrences() as $alkalom) {
                $ki[] = $alkalom->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i');
            }
        }
        sort($ki);
        return $ki;
    }

    /** @return string[] $elso-től $utolso-ig, hetente */
    private function hetente(string $elso, string $utolso): array {
        $ki = [];
        for ($nap = Carbon::parse($elso); $nap->lte(Carbon::parse($utolso)); $nap->addWeek()) {
            $ki[] = $nap->format('Y-m-d H:i');
        }
        return $ki;
    }

    /** Télen, nyáron és egész napra (`VALUE=DATE`) kizárt vasárnappal. */
    private function vasarnapi(): \Eloquent\CalMass {
        return $this->mise(1, self::VASARNAP, $this->importaltKizartak(
            'EXDATE;TZID=Europe/Budapest:20260104T100000',
            'EXDATE;TZID=Europe/Budapest:20260705T100000',
            'EXDATE;VALUE=DATE:20270103'
        ));
    }

    public function testALemondottAlkalomNemKerulAKeresobe(): void {
        $alkalmak = $this->alkalmak($this->reszek($this->vasarnapi(), [2025, 2026, 2027]));

        $vart = array_values(array_diff(
            $this->hetente('2025-01-05 10:00', '2027-12-26 10:00'),
            ['2026-01-04 10:00', '2026-07-05 10:00', '2027-01-03 10:00']
        ));
        self::assertSame($vart, $alkalmak);
    }

    /** Az év része csak az év alkalmaira eső kizárt napokat viszi, `Y-m-d` alakban. */
    public function testAzEvReszeCsakAzEvKizartAlkalmaitViszi(): void {
        $reszek = $this->reszek($this->mise(2, self::VASARNAP, $this->importaltKizartak(
            'EXDATE;TZID=Europe/Budapest:20251228T100000',
            'EXDATE;TZID=Europe/Budapest:20260104T100000',
            // Kedd: a vasárnapi sorozatnak nincs ilyen alkalma.
            'EXDATE;TZID=Europe/Budapest:20260303T100000'
        )), [2025, 2026, 2027]);

        self::assertSame(['2025-12-28'], $reszek[2025]['rrule']['exdate']);
        self::assertSame(['2026-01-04'], $reszek[2026]['rrule']['exdate']);
        self::assertArrayNotHasKey('exdate', $reszek[2027]['rrule']);
    }

    /**
     * Az importáló a lemondott alkalom mellé az UTC-re számolt időpontot is elmenti,
     * eltolás nélkül. Éjfél után kezdődő misénél ez az előző napra esik (télen 23:30,
     * nyáron 22:30), és helyi időnek olvasva az előző nap alkalmát is kivenné. Az alábbi
     * értékeket az importáló a `TZID=Europe/Budapest:20260111T003000` és
     * `…:20260712T003000` sorokból menti.
     */
    public function testAzEjfelUtaniLemondasNemVesziKiAzElozoNapot(): void {
        $reszek = $this->reszek($this->mise(3,
            ['freq' => 'weekly', 'byweekday' => ['SA', 'SU'], 'dtstart' => '2025-10-04T00:30:00'],
            ['2026-01-10T23:30:00', '2026-01-11T00:30:00', '2026-01-11',
             '2026-07-11T22:30:00', '2026-07-12T00:30:00', '2026-07-12']
        ), [2026]);
        $alkalmak = $this->alkalmak($reszek);

        self::assertSame(['2026-01-11', '2026-07-12'], $reszek[2026]['rrule']['exdate']);
        self::assertNotContains('2026-01-11 00:30', $alkalmak);
        self::assertNotContains('2026-07-12 00:30', $alkalmak);
        self::assertContains('2026-01-10 00:30', $alkalmak);
        self::assertContains('2026-07-11 00:30', $alkalmak);
    }

    /** A havi, hét-napos rész a hónap elejéről indul (#1007); a kizárás ott is érvényes. */
    public function testAHaviSorozatbolIsKimarad(): void {
        $reszek = $this->reszek($this->mise(4,
            ['freq' => 'monthly', 'byweekday' => ['SA'], 'bysetpos' => -1, 'dtstart' => '2024-01-27T15:00:00'],
            $this->importaltKizartak('EXDATE;TZID=Europe/Budapest:20260228T150000')
        ), [2026]);

        $vart = [];
        for ($ho = 1; $ho <= 12; $ho++) {
            $vart[] = Carbon::create(2026, $ho, 1)->lastOfMonth(Carbon::SATURDAY)->setTime(15, 0)->format('Y-m-d H:i');
        }
        self::assertSame(['2026-02-28'], $reszek[2026]['rrule']['exdate']);
        self::assertSame(array_values(array_diff($vart, ['2026-02-28 15:00'])), $this->alkalmak($reszek));
    }

    /**
     * Ha az év minden alkalma elmarad, az évre nincs rész. Alkalom nélküli részből az
     * iCal nem tud kezdetet venni (`reset([])` → false), és a templom naptára elhasalna.
     */
    public function testHaAzEvMindenAlkalmaElmaradNincsResz(): void {
        $reszek = $this->reszek($this->mise(5,
            ['freq' => 'weekly', 'byweekday' => ['SU'], 'dtstart' => '2025-12-07T10:00:00', 'until' => '2026-01-18T23:59:00'],
            $this->importaltKizartak(
                'EXDATE;TZID=Europe/Budapest:20260104T100000',
                'EXDATE;TZID=Europe/Budapest:20260111T100000',
                'EXDATE;TZID=Europe/Budapest:20260118T100000'
            )
        ), [2025, 2026]);

        self::assertSame([2025], array_keys($reszek));
    }

    /**
     * Az sqlite-export (API v5) a kizárt napokat a sor `exdate` oszlopába, az iCal
     * EXDATE-sorba írja. Az iCal értékeinek helyességét a #951 javítja (#955); itt csak
     * az számít, hogy a kizárt napok odaérnek.
     */
    public function testAzSqliteExportEsAzIcalIsMegkapja(): void {
        $resz = $this->reszek($this->vasarnapi(), [2026])[2026];

        $sqlite = new ReflectionClass(\Api\Sqlite::class);
        $sor = $sqlite->getMethod('massPeriodToRow');
        $sor->setAccessible(true);
        self::assertSame('2026-01-04,2026-07-05', $sor->invoke($sqlite->newInstanceWithoutConstructor(), $resz, [])['exdate']);

        $ical = new ReflectionClass(\Html\Church\Ical::class);
        $esemeny = $ical->getMethod('createCalendarEvent');
        $esemeny->setAccessible(true);
        // A templomoldal és az iCal is az első megmaradó alkalmat teszi kezdetnek.
        $resz['start_date'] = array_values((new \SimpleRRule($resz['rrule']))->getOccurrences())[0]->toString();
        $exdate = array_values(array_filter($esemeny->invoke($ical->newInstanceWithoutConstructor(), $resz),
            static fn($sor) => str_starts_with((string) $sor, 'EXDATE')));
        self::assertCount(1, $exdate);
        self::assertCount(2, explode(',', substr($exdate[0], strpos($exdate[0], ':') + 1)));
    }

    /**
     * Amit a SimpleRRule nem tud kibontani (#990), az a régi alakban megy az
     * sqlite-exportba; a kizárt napok közül az év napjait is viszi.
     */
    public function testAKiNemBonthatoSzabalyIsAzEvKizartNapjaitViszi(): void {
        $mise = $this->mise(6, ['freq' => 'hourly', 'dtstart' => '2024-01-07T10:00:00'], $this->importaltKizartak(
            'EXDATE;TZID=Europe/Budapest:20251228T100000',
            'EXDATE;TZID=Europe/Budapest:20260104T100000'
        ));

        // A szándékos hibasor ne a teszt kimenetébe menjen.
        $fajl = tempnam(sys_get_temp_dir(), 'naplo');
        $naplo = ini_set('error_log', $fajl);
        try {
            $reszek = $this->reszek($mise, [2026]);
        } finally {
            ini_set('error_log', (string) $naplo);
            unlink($fajl);
        }

        self::assertSame(['2026-01-04'], $reszek[2026]['rrule']['exdate']);
    }
}
