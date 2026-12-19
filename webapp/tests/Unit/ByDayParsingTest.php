<?php

use PHPUnit\Framework\TestCase;

/**
 * #765: az RRULE `BYDAY` feldolgozása.
 *
 * A hiba: a `SU,MO` alak tömböt adott, a `2SU` viszont sima stringet, a SimpleRRule
 * pedig tömböt vár — a sorszámos alak ezért TypeError-ral megölte az EGÉSZ import
 * futását (templom/281). Ráadásul a régi minta némán veszített adatot: az ismétlődő
 * `(SU|MO|…)*` csoportból csak az utolsó találat maradt meg.
 */
class ByDayParsingTest extends TestCase
{
    private static function parse(string $ertek): ?array
    {
        return \ExternalCalendarImporter::parseByDay($ertek);
    }

    public function testPlainWeekdayList(): void
    {
        self::assertSame(
            [['nap' => 'SU', 'sorszam' => null], ['nap' => 'MO', 'sorszam' => null]],
            self::parse('SU,MO')
        );
    }

    public function testSingleWeekday(): void
    {
        self::assertSame([['nap' => 'FR', 'sorszam' => null]], self::parse('FR'));
    }

    /** A jegyben szereplő eset: minden hónap 2. vasárnapja. */
    public function testOrdinalWeekday(): void
    {
        self::assertSame([['nap' => 'SU', 'sorszam' => 2]], self::parse('2SU'));
    }

    public function testNegativeOrdinal(): void
    {
        self::assertSame([['nap' => 'FR', 'sorszam' => -1]], self::parse('-1FR'));
    }

    public function testExplicitPlusSign(): void
    {
        self::assertSame([['nap' => 'WE', 'sorszam' => 3]], self::parse('+3WE'));
    }

    /** Több nap AZONOS sorszámmal: a napok egyike sem veszhet el. */
    public function testSameOrdinalOnSeveralWeekdaysKeepsEveryDay(): void
    {
        self::assertSame(
            [['nap' => 'SU', 'sorszam' => 2], ['nap' => 'MO', 'sorszam' => 2]],
            self::parse('2SU,2MO'),
            'a régi minta a vasárnapot elnyelte'
        );
    }

    /**
     * #ISSUE: a különböző sorszám (1. és 3. vasárnap) is megmarad, elemenként. Eddig
     * elutasítottuk, mert egyetlen bysetpos-ra nem fér rá; a normalizeRRule() most
     * sorszámonként külön szabályra bontja.
     */
    public function testDifferentOrdinalsAreKeptPerItem(): void
    {
        self::assertSame(
            [['nap' => 'SU', 'sorszam' => 1], ['nap' => 'SU', 'sorszam' => 3]],
            self::parse('1SU,3SU')
        );
    }

    public function testRepeatedItemIsKeptOnce(): void
    {
        self::assertSame([['nap' => 'FR', 'sorszam' => 1]], self::parse('1FR,1FR'));
    }

    public function testGarbageIsRejected(): void
    {
        self::assertNull(self::parse(''));
        self::assertNull(self::parse('XX'));
        self::assertNull(self::parse('2'));
        self::assertNull(self::parse('SU,,MO'));
        self::assertNull(self::parse('2SUMO'));
    }

    public function testLowercaseIsAccepted(): void
    {
        self::assertSame([['nap' => 'SU', 'sorszam' => 2]], self::parse('2su'));
    }

    /* ---------- a SimpleRRule oldala ---------- */

    /**
     * A már adatbázisban lévő, STRINGES byweekday se hasaljon el: a korábbi futások
     * ilyen sorokat írtak be, és azok különben minden generáláskor újra elszállnának.
     */
    public function testSimpleRRuleAcceptsAStringByWeekday(): void
    {
        $rrule = new \SimpleRRule([
            'freq' => 'monthly',
            'dtstart' => '2026-01-01T09:00:00',
            'until' => '2026-06-30T09:00:00',
            'byweekday' => 'SU',
            'bysetpos' => 2,
        ]);

        self::assertNotEmpty($rrule->getOccurrences(), 'stringes byweekday mellett is kell időpont');
    }

    public function testSimpleRRuleAcceptsAnEmptyByWeekday(): void
    {
        $rrule = new \SimpleRRule([
            'freq' => 'daily',
            'dtstart' => '2026-01-01T09:00:00',
            'count' => 3,
            'byweekday' => '',
        ]);

        self::assertCount(3, $rrule->getOccurrences());
    }
}
