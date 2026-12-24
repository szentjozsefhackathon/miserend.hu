<?php

use PHPUnit\Framework\TestCase;

/**
 * #299: a kategóriaszűrő valós Elasticsearch ellen.
 *
 * A szentségimádás és a gyóntatás ugyanolyan `cal_masses` esemény, mint a mise, csak más
 * a címe — tehát ugyanaz a mise-index szolgálja ki, ugyanazzal a válaszszerkezettel. Ezt
 * mockolni értelmetlen volna: pont az a kérdés, hogy a `title.keyword` szűrő illeszkedik-e
 * a ténylegesen indexelt címekre.
 */
class SearchCategoriesFilterTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        if (!\Search::usesElasticsearch()) {
            $this->markTestSkipped('A keresés az adatbázisból megy, nincs index.');
        }
        if (!(new \ExternalApi\ElasticsearchApi())->isexistsIndex('mass_index')) {
            $this->markTestSkipped('Nincs mass_index ebben a környezetben.');
        }
    }

    private function totalFor(array $categories): int {
        $search = new \Search('masses');
        $search->keyword('');

        if (!empty($categories)) {
            $filters = (new \MassDefinitions())->titleFiltersByCategories($categories);
            $search->query['bool']['must'][] = [ 'terms' => ['title.keyword' => $filters] ];
        }

        $search->getResults(0, 1, true);
        return (int) $search->total;
    }

    public function testAdorationIsFoundInTheMassIndex(): void {
        $adorations = $this->totalFor(['ADORATION']);

        if ($adorations === 0) {
            $this->markTestSkipped('Ebben az adatbázisban nincs szentségimádás-esemény.');
        }

        self::assertGreaterThan(0, $adorations);
    }

    /* A szűrő tényleg szűkít: a kategóriára szűrt halmaz kisebb, mint a szűretlen. */
    public function testTheFilterNarrowsTheResultSet(): void {
        $all = $this->totalFor([]);
        $adorations = $this->totalFor(['ADORATION']);

        if ($adorations === 0) {
            $this->markTestSkipped('Ebben az adatbázisban nincs szentségimádás-esemény.');
        }

        self::assertLessThan($all, $adorations, 'a szűrő nem szűkített semmit');
    }

    /* A mise és a szentségimádás két külön halmaz — nem folyhatnak egymásba. */
    public function testMassAndAdorationDoNotOverlap(): void {
        $mass = $this->totalFor(['MASS']);
        $adorations = $this->totalFor(['ADORATION']);
        $together = $this->totalFor(['MASS', 'ADORATION']);

        if ($adorations === 0) {
            $this->markTestSkipped('Ebben az adatbázisban nincs szentségimádás-esemény.');
        }

        self::assertSame($mass + $adorations, $together, 'átfedés van a két kategória között');
    }

    /*
     * A találatok tényleg szentségimádások: a szűrt keresés első lapjának minden
     * dokumentuma a kategóriához tartozó címek egyikét viseli.
     */
    public function testEveryHitCarriesAnAdorationTitle(): void {
        $expected = (new \MassDefinitions())->titleFiltersByCategories(['ADORATION']);

        $elastic = new \ExternalApi\ElasticsearchApi();
        $elastic->buildQuery('mass_index/_search', json_encode([
            'size'  => 20,
            'query' => ['bool' => ['must' => [['terms' => ['title.keyword' => $expected]]]]],
            '_source' => ['includes' => ['title']],
        ]));
        $elastic->run();

        $hits = $elastic->jsonData->hits->hits ?? [];
        if (empty($hits)) {
            $this->markTestSkipped('Ebben az adatbázisban nincs szentségimádás-esemény.');
        }

        foreach ($hits as $hit) {
            self::assertContains($hit->_source->title, $expected);
        }
    }

    /* ---------- #938: a már folyó alkalom ---------- */

    /** Egy szentségimádás az indexből, a hosszára tett feltétellel. Null, ha nincs ilyen. */
    private function egySzentsegimadas(array $hossz): ?object {
        $elastic = new \ExternalApi\ElasticsearchApi();
        $elastic->buildQuery('mass_index/_search', json_encode([
            'size' => 1,
            '_source' => ['includes' => ['mass_id', 'start_date', 'duration_minutes']],
            'query' => ['bool' => ['must' => [
                (new \MassDefinitions())->categoryQueryClause(['ADORATION']),
                ['range' => ['duration_minutes' => $hossz]],
            ]]],
            'sort' => [['start_date' => ['order' => 'desc']]],
        ]));
        $elastic->run();

        return $elastic->jsonData->hits->hits[0]->_source ?? null;
    }

    private function kezdes(object $alkalom): \Carbon\Carbon {
        return \Carbon\Carbon::parse($alkalom->start_date)->setTimezone('UTC');
    }

    /** Hányszor találja meg ezt a misét az egyperces ablak, ami $nyitas-kor nyílik? */
    private function azAblakban(object $alkalom, \Carbon\Carbon $nyitas, bool $atfedo): int {
        $search = new \Search('masses');
        $search->timezone = 'UTC';
        $search->addMust(['term' => ['mass_id' => (int) $alkalom->mass_id]]);
        $tol = $nyitas->format('Y-m-d\TH:i:s');
        $ig = $nyitas->copy()->addMinute()->format('Y-m-d\TH:i:s');
        if ($atfedo) {
            $search->timeRangeOverlapping($tol, $ig);
        } else {
            $search->timeRange($tol, $ig);
        }
        $search->getResults(0, 5);

        self::assertFalse($search->searchFailed, 'az Elasticsearch elutasította a lekérdezést');
        return (int) $search->total;
    }

    /** Hányszor találja meg ezt a misét az egyperces ablak, ami a kezdése után egy perccel nyílik? */
    private function egyPerccelUtana(object $alkalom, bool $atfedo): int {
        return $this->azAblakban($alkalom, $this->kezdes($alkalom)->addMinute(), $atfedo);
    }

    /** A 19 és 22 óra közötti szentségimádás 20 órakor: a kezdés szerint nem, átfedéssel igen. */
    public function testAnOngoingAdorationIsFoundOnlyWithTheOverlap(): void {
        $alkalom = $this->egySzentsegimadas(['gte' => 10]);
        if ($alkalom === null) {
            $this->markTestSkipped('Ebben az adatbázisban nincs megadott hosszú szentségimádás.');
        }

        self::assertSame(0, $this->egyPerccelUtana($alkalom, false));
        self::assertSame(1, $this->egyPerccelUtana($alkalom, true));
    }

    /**
     * Ami pont az időszak elején ér véget, az már nem folyik: a 20 és 22 óra közötti
     * alkalom 22 órakor nem találat, egy perccel előtte még igen.
     */
    public function testASessionEndingAtTheStartOfTheWindowIsOver(): void {
        $alkalom = $this->egySzentsegimadas(['gte' => 10]);
        if ($alkalom === null) {
            $this->markTestSkipped('Ebben az adatbázisban nincs megadott hosszú szentségimádás.');
        }
        $vege = $this->kezdes($alkalom)->addMinutes((int) $alkalom->duration_minutes);

        self::assertSame(0, $this->azAblakban($alkalom, $vege, true), 'a már véget ért alkalom is találat');
        self::assertSame(1, $this->azAblakban($alkalom, $vege->copy()->subMinute(), true));
    }

    /** Megadott hossz nélkül nem tudjuk, mikor ér véget: ott a kezdés dönt, átfedéssel is. */
    public function testWithoutADurationTheStartStillDecides(): void {
        $alkalom = $this->egySzentsegimadas(['lte' => 0]);
        if ($alkalom === null) {
            $this->markTestSkipped('Ebben az adatbázisban nincs hossz nélküli szentségimádás.');
        }

        self::assertSame(0, $this->egyPerccelUtana($alkalom, true));
        // A kizáró vég nem ejtheti ki a pont az időszak elején kezdődő, hossz nélküli alkalmat.
        self::assertSame(1, $this->azAblakban($alkalom, $this->kezdes($alkalom), true));
    }
}
