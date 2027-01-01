<?php

use PHPUnit\Framework\TestCase;

/**
 * #938: a már folyó alkalom is találat.
 *
 * A timeRange() a kezdésre szűr, ezért a 19 és 22 óra közötti szentségimádást 20 órakor a
 * kereső nem találta. A timeRangeOverlapping() az időszakkal ÁTFEDŐ alkalmat keresi. Itt
 * a lekérdezés alakját rögzítjük, Elasticsearch nélkül; a valódi találatot az integrációs
 * teszt méri (Integration/SearchCategoriesFilterTest).
 */
class SearchTimeRangeOverlapTest extends TestCase {

    /** 2026. dec. 21., 20 és 22 óra között, budapesti idő szerint (UTC+1). */
    private function atfedo(): \Search {
        $search = new \Search('masses');
        $search->timeRangeOverlapping('2026-12-21T20:00', '2026-12-21T22:00');
        return $search;
    }

    /**
     * A kezdés legkésőbb az időszak végén van, és legfeljebb 48 órával az eleje előtt. Az
     * alsó korlát indexelt mezőn szűkít, hogy a futásidejű mező ne a teljes indexen fusson.
     */
    public function testTheStartIsBoundedOnBothSides(): void {
        self::assertSame(
            ['range' => ['start_date' => ['gte' => '2026-12-19T19:00:00Z', 'lte' => '2026-12-21T21:00:00Z']]],
            $this->atfedo()->query['bool']['must'][0]
        );
    }

    /** Az időszak elején még tart: az utolsó pillanata nem korábbi az időszak elejénél. */
    public function testTheEndMustNotBeBeforeTheStartOfTheWindow(): void {
        self::assertSame(
            ['range' => ['end_runtime' => ['gte' => '2026-12-21T19:00:00Z']]],
            $this->atfedo()->query['bool']['must'][1]
        );
    }

    /**
     * Az utolsó pillanat futásidejű mező: kezdés + hossz, a vég előtti ezredmásodperc, mert
     * ami pont az időszak elején ér véget, az már nem folyik. A 0 (nem megadott) hossznál
     * a kezdés, tehát ott a régi, kezdés szerinti szűrés marad.
     */
    public function testTheEndIsComputedFromTheDuration(): void {
        $mezo = $this->atfedo()->runtimeMappings['end_runtime'];

        self::assertSame('date', $mezo['type']);
        self::assertStringContainsString("doc['start_date']", $mezo['script']['source']);
        self::assertStringContainsString("doc['duration_minutes']", $mezo['script']['source']);
        self::assertStringContainsString("doc.containsKey('duration_minutes')", $mezo['script']['source'],
            'a mező hiánya ne törje el a lekérdezést');
        self::assertStringContainsString('perc * 60000L - 1', $mezo['script']['source'],
            'a vég kizáró: a pont az időszak elején véget ért alkalom nem folyik');
    }

    /** A szűrő-címke megmondja, hogy a folyó alkalmak is benne vannak. */
    public function testTheLabelSaysOngoingSessionsAreIncluded(): void {
        $filters = $this->atfedo()->getFilters();

        self::assertCount(1, $filters);
        self::assertStringStartsWith('Időpont: ', $filters[0]);
        self::assertStringEndsWith('(a már folyó alkalmakkal együtt)', $filters[0]);
    }

    /** A meglévő timeRange() nem változik: csak a kezdésre szűr, futásidejű mező nélkül. */
    public function testThePlainTimeRangeIsUnchanged(): void {
        $search = new \Search('masses');
        $search->timeRange('2026-12-21T20:00', '2026-12-21T22:00');

        self::assertSame(
            [['range' => ['start_date' => ['gte' => '2026-12-21T19:00:00Z', 'lte' => '2026-12-21T21:00:00Z']]]],
            $search->query['bool']['must']
        );
        self::assertSame([], $search->runtimeMappings);
        self::assertStringNotContainsString('folyó', $search->getFilters()[0]);
    }

    /** A közeli kereséssel együtt is megy: a két futásidejű mező megfér egymás mellett. */
    public function testItCombinesWithTheNearbySearch(): void {
        $search = $this->atfedo();
        $search->nearby(47.4979, 19.0402, 5.0);

        self::assertArrayHasKey('end_runtime', $search->runtimeMappings);
        self::assertArrayHasKey('church_runtime_location', $search->runtimeMappings);
    }
}
