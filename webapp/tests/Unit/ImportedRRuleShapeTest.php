<?php

use PHPUnit\Framework\TestCase;

/**
 * #990: a külső naptár szabálya csak olyan alakban kerülhet be, amit a szerver
 * (`SimpleRRule`) és a weboldal naptára (rrule.js) ugyanúgy bont ki.
 *
 * Ezek a tárolt alakok. Hogy a szerver és az rrule.js tényleg ugyanazokat a napokat adja
 * belőlük, és hogy ezek az eredeti RRULE napjai, azt az `ExternalCalendarRuleShapesTest`
 * méri a teszt-feedeken.
 */
class ImportedRRuleShapeTest extends TestCase
{
    private static function alak(string $rrule, string $dtstart = '2027-01-01T18:00:00'): array
    {
        return \ExternalCalendarImporter::normalizeRRule($rrule, $dtstart);
    }

    /** Első péntek ÉS első szombat: naponként külön szabály, mindkettőben egy nap. */
    public function testATobbNaposSorszamosSzabalytNaponkentBontom(): void
    {
        self::assertSame([
            ['freq' => 'monthly', 'byweekday' => ['FR'], 'bysetpos' => 1, 'dtstart' => '2027-01-01T18:00:00'],
            ['freq' => 'monthly', 'byweekday' => ['SA'], 'bysetpos' => 1, 'dtstart' => '2027-01-01T18:00:00'],
        ], self::alak('FREQ=MONTHLY;BYDAY=1FR,1SA'));
    }

    /** Második és negyedik csütörtök: eddig elutasítottuk, most sorszámonként egy szabály. */
    public function testAKulonbozoSorszamokatSorszamonkentBontom(): void
    {
        $vart = [
            ['freq' => 'monthly', 'byweekday' => ['TH'], 'bysetpos' => 2, 'dtstart' => '2027-01-14T17:00:00'],
            ['freq' => 'monthly', 'byweekday' => ['TH'], 'bysetpos' => 4, 'dtstart' => '2027-01-14T17:00:00'],
        ];
        self::assertSame($vart, self::alak('FREQ=MONTHLY;BYDAY=2TH,4TH', '2027-01-14T17:00:00'));
        // Ugyanez Outlook-alakban, BYSETPOS-szal.
        self::assertSame($vart, self::alak('FREQ=MONTHLY;BYDAY=TH;BYSETPOS=2,4', '2027-01-14T17:00:00'));
    }

    public function testAHonapElsoVasarnapjaEgySzabalyMarad(): void
    {
        $vart = [['freq' => 'monthly', 'byweekday' => ['SU'], 'bysetpos' => 1, 'dtstart' => '2027-01-03T08:30:00']];
        self::assertSame($vart, self::alak('FREQ=MONTHLY;BYDAY=1SU', '2027-01-03T08:30:00'));
        self::assertSame($vart, self::alak('FREQ=MONTHLY;BYDAY=SU;BYSETPOS=1', '2027-01-03T08:30:00'));
    }

    /**
     * Október utolsó vasárnapja: 12 havonta ismétlődő havi szabály a kezdés hónapjában. A
     * szerver éves ága a BYDAY-t nem nézi, és csak három évet bont ki; a havi ág mindkettőt tudja.
     */
    public function testAzEvesSzabalyBydayjel12HavontaIsmetlodoHaviLesz(): void
    {
        $vart = [[
            'freq' => 'monthly', 'interval' => 12, 'bymonth' => [10],
            'byweekday' => ['SU'], 'bysetpos' => -1, 'dtstart' => '2026-10-25T10:00:00',
        ]];
        self::assertSame($vart, self::alak('FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', '2026-10-25T10:00:00'));
        self::assertSame($vart, self::alak('FREQ=YEARLY;BYDAY=SU;BYSETPOS=-1;BYMONTH=10', '2026-10-25T10:00:00'));
    }

    /** A sima éves szabály is: a szerver éves ága a kezdéstől számított három év után nem ad semmit. */
    public function testASimaEvesSzabalyIs12HavontaIsmetlodoHaviLesz(): void
    {
        self::assertSame(
            [['freq' => 'monthly', 'interval' => 12, 'bymonth' => [8], 'dtstart' => '2019-08-20T10:00:00']],
            self::alak('FREQ=YEARLY', '2019-08-20T10:00:00')
        );
        self::assertSame(
            [['freq' => 'monthly', 'interval' => 24, 'count' => 3, 'bymonth' => [8], 'dtstart' => '2019-08-20T10:00:00']],
            self::alak('FREQ=YEARLY;INTERVAL=2;COUNT=3', '2019-08-20T10:00:00')
        );
    }

    /** Egész számok mennek a tárolt szabályba: az rrule.js a `"10"` hónapot és a `"-1"` pozíciót nem érti. */
    public function testASzamokEgeszkentMennekBe(): void
    {
        [$szabaly] = self::alak('FREQ=WEEKLY;INTERVAL=2;COUNT=10;BYDAY=SU;UNTIL=20271231T225959Z', '2027-01-03T10:00:00');

        self::assertSame(2, $szabaly['interval']);
        self::assertSame(10, $szabaly['count']);
        self::assertSame('2027-12-31T23:59:59', $szabaly['until']);
    }

    /** A szerver a héten belül a felsorolás sorrendjében számolja a COUNT-ot, ezért hétfőtől rendezem. */
    public function testAHetiNapokatHetfotolRendezem(): void
    {
        [$szabaly] = self::alak('FREQ=WEEKLY;COUNT=3;BYDAY=SU,SA', '2027-01-02T18:00:00');

        self::assertSame(['SA', 'SU'], $szabaly['byweekday']);
    }

    /**
     * A hét kezdete csak a több hetente, több napon ismétlődő szabálynál számít. Ott a
     * szerver hétfőtől számol, ezt a naptárnak is megmondom; máskor nem tárolom.
     */
    public function testAHetKezdeteCsakOttMegyBeAholSzamit(): void
    {
        [$ketheti] = self::alak('FREQ=WEEKLY;INTERVAL=2;BYDAY=SA,SU', '2027-01-02T18:00:00');
        self::assertSame('MO', $ketheti['wkst']);

        [$heti] = self::alak('FREQ=WEEKLY;WKST=SU;BYDAY=SU', '2027-01-03T10:00:00');
        self::assertArrayNotHasKey('wkst', $heti);
    }

    /** @return array<string, array{0: string, 1?: string}> */
    public static function nemAtveheto(): array
    {
        return [
            // A hónap utolsó hétköznapja: a szerver naponként venné az utolsót.
            'BYSETPOS több napon' => ['FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1'],
            // A SimpleRRule a -2. pozíción kivételt dob, és az egész templom indexelése elhasal.
            'utolsó előtti vasárnap' => ['FREQ=MONTHLY;BYDAY=-2SU'],
            'BYSETPOS=-2' => ['FREQ=MONTHLY;BYDAY=SU;BYSETPOS=-2'],
            // A szerver csak az elsőt adná, az rrule.js a hónap minden vasárnapját.
            'a hónap minden vasárnapja' => ['FREQ=MONTHLY;BYDAY=SU'],
            'vegyes sorszám' => ['FREQ=MONTHLY;BYDAY=1SU,MO'],
            // Két szabályra bontva a COUNT kétszer annyi alkalmat adna.
            'COUNT bontással' => ['FREQ=MONTHLY;COUNT=6;BYDAY=1FR,1SA'],
            // A BYMONTH-ot a szerver a havi, heti és napi szabálynál nem nézi.
            'havi BYMONTH' => ['FREQ=MONTHLY;BYMONTH=1,2,3;BYDAY=1SU'],
            'nyári vasárnapok' => ['FREQ=WEEKLY;BYMONTH=6,7,8;BYDAY=SU'],
            'heti BYSETPOS' => ['FREQ=WEEKLY;BYDAY=SU;BYSETPOS=1'],
            'heti sorszámos nap' => ['FREQ=WEEKLY;BYDAY=1SU'],
            'vasárnapi hétkezdet két hetente' => ['FREQ=WEEKLY;INTERVAL=2;WKST=SU;BYDAY=SA,SU'],
            // Éves szabálynál a sorszám BYMONTH nélkül az évre vonatkozik.
            'éves BYDAY BYMONTH nélkül' => ['FREQ=YEARLY;BYDAY=-1SU', '2026-12-27T10:00:00'],
            'éves, más hónap' => ['FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU', '2026-10-25T10:00:00'],
            'éves, több hónap' => ['FREQ=YEARLY;BYMONTH=3,10;BYDAY=-1SU', '2026-10-25T10:00:00'],
            'éves, a hónap minden vasárnapja' => ['FREQ=YEARLY;BYMONTH=10;BYDAY=SU', '2026-10-04T10:00:00'],
            'BYMONTHDAY' => ['FREQ=MONTHLY;BYMONTHDAY=15'],
            'BYWEEKNO' => ['FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO'],
            'óránkénti' => ['FREQ=HOURLY;INTERVAL=2'],
            'FREQ nélkül' => ['BYDAY=SU'],
            'értelmezhetetlen BYDAY' => ['FREQ=WEEKLY;BYDAY=SU,,MO'],
            'nulla INTERVAL' => ['FREQ=WEEKLY;INTERVAL=0;BYDAY=SU'],
        ];
    }

    /** @dataProvider nemAtveheto */
    public function testAmireNincsPontosMegfeleloAztElutasitom(string $rrule, string $dtstart = '2027-01-01T18:00:00'): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::alak($rrule, $dtstart);
    }

    /** A Google Naptár WKST=SU-t ír; vasárnapi alkalom nélkül a hétkezdet nem változtat semmin. */
    public function testSundayWeekStartIsAcceptedWhenSundayIsNotAmongTheDays(): void
    {
        [$heti] = self::alak('FREQ=WEEKLY;WKST=SU;INTERVAL=2;BYDAY=TU,TH', '2026-01-06T18:00:00');

        self::assertSame(['TU', 'TH'], $heti['byweekday']);
        self::assertSame(2, $heti['interval']);
        self::assertSame('MO', $heti['wkst']);
    }
}
