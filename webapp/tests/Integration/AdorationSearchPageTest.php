<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #938: szentségimádás keresése a webes találati oldalon.
 *
 * A szentségimádás-keresés megvolt (a „Kategóriák” közt), csak nem volt használható:
 *  - a kereső a kezdésre szűrt, így a már folyó, órákig tartó alkalmat nem találta;
 *  - találat nélkül a #357-es tágítás eldobta a kategóriát, és miséket mutatott;
 *  - a lista nem írta ki a végét, az üres állapot pedig „misét” mondott.
 *
 * A lapot közvetlenül építjük fel, nem HTTP-n: így a teszt ezt a kódot méri. Az
 * Elasticsearch valódi. A lap üzeneteket ír az adatbázisba (addMessage), ezért minden
 * teszt tranzakcióban fut, és a végén visszagörgetjük.
 */
class AdorationSearchPageTest extends TestCase {

    /** Szentendre, Péter-Pál: van miséje, de a közelében nincs szentségimádás. */
    private const MISES_TEMPLOM = 1;

    private int $uzenetekElott = 0;

    protected function setUp(): void {
        parent::setUp();
        if (!(new \ExternalApi\ElasticsearchApi())->isexistsIndex('mass_index')) {
            $this->markTestSkipped('Nincs mass_index ebben a környezetben.');
        }
        DB::beginTransaction();
        $this->uzenetekElott = (int) DB::table('messages')->max('id');
        $_REQUEST = [];
    }

    protected function tearDown(): void {
        DB::rollBack();
        $_REQUEST = [];
        parent::tearDown();
    }

    private function lap(array $parameterek): \Html\SearchResultsMasses {
        $_REQUEST = ['q' => 'SearchResultsMasses'] + $parameterek;
        return new \Html\SearchResultsMasses();
    }

    /** @return string[] a lap által most beírt üzenetek */
    private function ujUzenetek(): array {
        return DB::table('messages')->where('id', '>', $this->uzenetekElott)->pluck('text')->all();
    }

    /**
     * Hány alkalom van a körben és az időszakban, a megadott kategóriákra és további
     * klauzulákra szűrve? Átfedéssel úgy számol, mint a lap mise nélküli kategóriánál.
     */
    private function darab(float $lat, float $lon, float $km, string $tol, string $ig, array $kategoriak = [],
                           bool $atfedo = false, array $tovabbi = []): int {
        $search = new \Search('masses');
        if ($atfedo) {
            $search->timeRangeOverlapping($tol, $ig);
        } else {
            $search->timeRange($tol, $ig);
        }
        $search->nearby($lat, $lon, $km);
        if ($kategoriak) {
            $search->addMust((new \MassDefinitions())->categoryQueryClause($kategoriak));
        }
        foreach ($tovabbi as $klauzula) {
            $search->addMust($klauzula);
        }
        $search->getResults(0, 1);
        return (int) $search->total;
    }

    /**
     * #357 helyett: csak szentségimádásra keresve, találat nélkül nem misék jönnek, hanem
     * üres állapot, ami a szentségimádást nevezi meg.
     */
    public function testAnAdorationSearchDoesNotFallBackToMasses(): void {
        $templom = \Eloquent\Church::find(self::MISES_TEMPLOM);
        $nap = date('Y-m-d', strtotime('next sunday'));
        $lat = (float) $templom->lat;
        $lon = (float) $templom->lon;

        if ($this->darab($lat, $lon, 0.5, $nap . 'T00:00', $nap . 'T23:59') === 0) {
            self::markTestSkipped('ezen a napon itt mise sincs, így a régi tágítás sem mutatna semmit');
        }
        if ($this->darab($lat, $lon, 0.5, $nap . 'T00:00', $nap . 'T23:59', ['ADORATION']) > 0) {
            self::markTestSkipped('ezen a napon itt van szentségimádás');
        }

        $lap = $this->lap([
            'categories' => 'ADORATION',
            'start_date' => $nap, 'start_time' => '00:00', 'end_date' => $nap, 'end_time' => '23:59',
            'nearby_lat' => (string) $templom->lat, 'nearby_lon' => (string) $templom->lon, 'nearby_radius' => '0.5',
        ]);

        self::assertSame([], $lap->results, 'a kategória nélküli tágítás miséket mutatott');
        self::assertSame('ADORATION', $lap->searchedCategory);
        foreach ($this->ujUzenetek() as $uzenet) {
            self::assertStringNotContainsString('kiiktattuk', $uzenet);
        }

        $lap->render();
        self::assertStringContainsString('ebben az időszakban nincs szentségimádás', $lap->html);
        self::assertStringNotContainsString('nincs mise', $lap->html);
    }

    /**
     * Ha a típus/rítus szűrővel nincs találat, a tágítás csak azokat dobja el: a
     * kategória marad, tehát szentségimádások jönnek, nem misék.
     */
    public function testTheRelaxedSearchKeepsTheCategory(): void {
        $ma = date('Y-m-d');
        $hetMulva = date('Y-m-d', strtotime('+7 days'));

        // Az előfeltételt a laptól függetlenül nézzük: ha a lap üzenetéből döntenénk, az
        // elmaradt tágítás kihagyott tesztnek látszana, nem hibának.
        $szentsegimadas = fn(array $tovabbi = []): int => $this->darab(47.4979, 19.0402, 15.0,
            $ma . 'T00:00:00', $hetMulva . 'T23:59:00', ['ADORATION'], atfedo: true, tovabbi: $tovabbi);
        if ($szentsegimadas() === 0) {
            self::markTestSkipped('a következő héten nincs szentségimádás a körben');
        }
        $gitaros = ['bool' => ['must' => [
            ['term' => ['rite.keyword' => 'ROMAN_CATHOLIC']],
            ['term' => ['types.keyword' => 'GUITAR']],
        ]]];
        if ($szentsegimadas([$gitaros]) > 0) {
            self::markTestSkipped('van gitáros szentségimádás a körben, nem kell tágítani');
        }

        $lap = $this->lap([
            'categories' => 'ADORATION',
            // Gitáros szentségimádás nincs az adatban: ezzel a szűrővel az első menet üres.
            'rites' => ['should' => 'ROMAN_CATHOLIC'],
            'types' => ['ROMAN_CATHOLIC' => ['should' => 'GUITAR']],
            'start_date' => $ma, 'start_time' => '00:00',
            'end_date' => $hetMulva, 'end_time' => '23:59',
            'nearby_lat' => '47.4979', 'nearby_lon' => '19.0402', 'nearby_radius' => '15',
        ]);

        $tagitva = array_values(array_filter($this->ujUzenetek(), fn($u) => str_contains($u, 'kiiktattuk')));
        self::assertNotEmpty($tagitva, 'a tágítás elmaradt');
        self::assertStringContainsString('(kategória, hely, nyelv, időpont)', $tagitva[0]);
        self::assertNotEmpty($lap->results);
        $md = new \MassDefinitions();
        foreach ($lap->results as $talalat) {
            self::assertSame('ADORATION', $talalat->category ?? $md->categoryForTitle($talalat->title),
                'a tágítás eldobta a kategóriát: ' . $talalat->title);
        }
    }

    /** Egy megadott hosszú szentségimádás az indexből, a templomával együtt. */
    private function hosszuSzentsegimadas(): ?object {
        $elastic = new \ExternalApi\ElasticsearchApi();
        $elastic->buildQuery('mass_index/_search', json_encode([
            'size' => 1,
            '_source' => ['includes' => ['mass_id', 'start_date', 'duration_minutes', 'church.lat', 'church.lon']],
            'query' => ['bool' => ['must' => [
                (new \MassDefinitions())->categoryQueryClause(['ADORATION']),
                ['range' => ['duration_minutes' => ['gte' => 10]]],
                ['exists' => ['field' => 'church.lat']],
            ]]],
            'sort' => [['start_date' => ['order' => 'desc']]],
        ]));
        $elastic->run();

        return $elastic->jsonData->hits->hits[0]->_source ?? null;
    }

    /**
     * A már folyó szentségimádás találat, és a lista a végét is kiírja: a 20 órakor
     * kezdődött kétórás alkalom „20:00–22:00”.
     */
    public function testAnOngoingAdorationIsListedWithItsEndTime(): void {
        $alkalom = $this->hosszuSzentsegimadas();
        if ($alkalom === null) {
            self::markTestSkipped('az indexben nincs megadott hosszú szentségimádás');
        }

        $kezdes = \Carbon\Carbon::parse($alkalom->start_date)->setTimezone('Europe/Budapest');
        // Egy perccel a kezdés után: az alkalom már folyik, de nem ebben a percben kezdődött.
        $ablak = $kezdes->copy()->addMinute();
        $ablakVege = $ablak->copy()->addMinute();
        $lap = $this->lap([
            'categories' => 'ADORATION',
            'start_date' => $ablak->format('Y-m-d'), 'start_time' => $ablak->format('H:i'),
            'end_date' => $ablakVege->format('Y-m-d'), 'end_time' => $ablakVege->format('H:i'),
            'nearby_lat' => (string) $alkalom->church->lat, 'nearby_lon' => (string) $alkalom->church->lon,
            'nearby_radius' => '0.5',
        ]);

        $talalt = array_values(array_filter($lap->results, fn($r) => (int) $r->mass_id === (int) $alkalom->mass_id));
        self::assertNotEmpty($talalt, 'a már folyó szentségimádást nem találta meg');
        self::assertStringEndsWith('(a már folyó alkalmakkal együtt)', $lap->filters[0]);

        $vege = $kezdes->copy()->addMinutes((int) $alkalom->duration_minutes);
        $lap->render();
        self::assertStringContainsString($kezdes->format('H:i') . '–' . $vege->format('H:i'), $lap->html);
    }

    /** Kategória nélkül minden marad a régiben: a kezdésre szűr, és misét mond. */
    public function testWithoutCategoriesNothingChanges(): void {
        $lap = $this->lap([
            'start_date' => date('Y-m-d'), 'start_time' => '23:47',
            'end_date' => date('Y-m-d'), 'end_time' => '23:48',
            'nearby_lat' => '47.4979', 'nearby_lon' => '19.0402', 'nearby_radius' => '3',
        ]);

        self::assertNull($lap->searchedCategory);
        self::assertStringNotContainsString('folyó', $lap->filters[0]);

        if ($lap->results) {
            self::markTestSkipped('ebben a percben van mise a körben');
        }
        $lap->render();
        self::assertStringContainsString('ebben az időszakban nincs mise', $lap->html);
    }

    /**
     * A `timezone` paraméter az időszak szűrő-címkéjébe kerül, a címke `|raw`-val jut ki.
     * Escape nélkül ez reflected XSS volt, az átfedéses ágon is.
     */
    public function testTheTimezoneParameterIsEscapedOnThePage(): void {
        $lap = $this->lap([
            'categories' => 'ADORATION',
            'timezone' => '<b onmouseover=alert(1)>tz</b>',
            // Találat nélküli időszak: érvénytelen időzónával a találatok átszámítása kivételt dob.
            'start_date' => '1990-01-01', 'start_time' => '00:00', 'end_date' => '1990-01-02', 'end_time' => '23:59',
        ]);
        $lap->render();

        self::assertStringNotContainsString('<b onmouseover', $lap->html);
        self::assertStringContainsString('&lt;b onmouseover', $lap->html);
    }
}
