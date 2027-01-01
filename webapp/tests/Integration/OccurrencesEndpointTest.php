<?php

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * Az ajax/calendar/occurrences végpont: a naptár ugyanazokat a napokat kapja, mint a lista.
 * Valódi HTTP-hívások a futó példány ellen.
 */
class OccurrencesEndpointTest extends TestCase {

    private const SZEGED = 1155;

    /** @return array{0:int, 1:mixed} HTTP-kód és a válasz */
    private function call(string $path): array {
        $path = str_starts_with($path, '../') ? substr($path, 3) : 'occurrences/' . $path;
        $base = rtrim(getenv('PANTHER_EXTERNAL_BASE_URI') ?: 'http://127.0.0.1:8000', '/');
        $answer = @file_get_contents($base . '/ajax/calendar/' . $path, false,
            stream_context_create(['http' => ['timeout' => 60, 'ignore_errors' => true]]));
        if ($answer === false) {
            self::markTestSkipped('A futó példány nem érhető el.');
        }
        preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m);
        return [(int) $m[1], json_decode($answer, true)];
    }

    public function testSameDatesAsTheListOnThePage(): void {
        [$code, $starts] = $this->call(self::SZEGED . '?from=2026-12-20&until=2027-01-31');

        $expected = [];
        $byDate = WeekSchedule::occurrencesByDate(\Eloquent\Church::find(self::SZEGED),
            Carbon::parse('2026-12-20', 'Europe/Budapest'), 42);
        foreach ($byDate as $date => $masses) {
            foreach ($date < '2027-01-31' ? $masses : [] as $mass) {
                $expected[$mass['mise']][] = $date . 'T' . $mass['ido'];
            }
        }
        self::assertSame(200, $code);
        self::assertGreaterThan(20, count($starts));
        self::assertEquals($expected, $starts);
    }

    /** A templomoldal naptára az első heteket a templom adataival együtt kapja, külön kérés nélkül. */
    public function testTheChurchAnswerBringsTheFirstWeeks(): void {
        [, $church] = $this->call('../church/' . self::SZEGED . '?dates=1');
        $dates = $church['occurrences'];

        [, $starts] = $this->call(self::SZEGED . '?from=' . $dates['from'] . '&until=' . $dates['until']);
        self::assertNotEmpty($starts);
        self::assertSame($starts, $dates['starts']);
        self::assertArrayNotHasKey('occurrences', $this->call('../church/' . self::SZEGED)[1]);
    }

    /** Két egymás utáni kérés éjféli miséje csak az egyikben lehet benne. */
    public function testUntilDayIsNotIncluded(): void {
        [, $starts] = $this->call(self::SZEGED . '?from=2026-12-21&until=2026-12-24');

        $days = array_unique(array_map(static fn($start) => substr($start, 0, 10), array_merge(...array_values($starts))));
        sort($days);
        self::assertSame(['2026-12-21', '2026-12-22', '2026-12-23'], $days);
    }

    public function testBadRangesAreRefused(): void {
        foreach (['', '?from=2026-12-20', '?from=2026-12-20&until=2026-12-20', '?from=2026-02-30&until=2026-03-05',
            '?from=2026-01-01&until=2026-12-31', '?from=1800-01-01&until=1800-01-08', '?from[]=1&until=2026-12-20'] as $query) {
            self::assertSame(400, $this->call(self::SZEGED . $query)[0], $query);
        }
    }

    public function testHiddenAndUnknownChurchesAreNotFound(): void {
        $hidden = DB::table('templomok')->where('ok', 'n')->value('id');
        self::assertNotNull($hidden);
        foreach ([$hidden, 99999999, 'abc'] as $id) {
            self::assertSame(404, $this->call($id . '?from=2026-12-20&until=2026-12-27')[0], (string) $id);
        }
    }
}
