<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';

/**
 * #928: a `nearbymasses` tételei v5-től a mise jellemzőit is hordozzák.
 *
 * A jegy: egy templomban egyszerre kezdődő két mise két egyforma „18:00 Szentmise” tétel
 * volt, mert a végpont csak az id-t, a kezdést, a címet és a távolságot adta ki. A nyelv,
 * a típus és a megjegyzés megvolt a találatban, csak eldobtuk.
 *
 * A végpontot közvetlenül hívjuk, nem HTTP-n: így a teszt ezt a kódot méri, nem a futó
 * példányét. Az Elasticsearch valódi. A tesztek a válasz ALAKJÁT rögzítik, a tartalmat
 * csak ott, ahol a jegy példája megvan az adatban (különben kihagyás).
 */
class NearbyMassesTest extends TestCase {

    /** Budapest belváros: itt minden napra van bőven mise. */
    private const LAT = 47.4979;
    private const LON = 19.0402;

    private const V4_KULCSOK = ['id', 'start_date', 'title', 'distance_km', 'church'];
    private const V5_KULCSOK = ['id', 'start_date', 'title', 'ritus', 'nyelvek', 'tipusok', 'megjegyzes', 'hossz_perc', 'kategoria', 'distance_km', 'church'];

    protected function setUp(): void {
        parent::setUp();
        if (!(new \ExternalApi\ElasticsearchApi())->isexistsIndex('mass_index')) {
            $this->markTestSkipped('Nincs mass_index ebben a környezetben.');
        }
        $_REQUEST = [];
    }

    protected function tearDown(): void {
        $_REQUEST = [];
        parent::tearDown();
    }

    /**
     * A végpont válasza a megadott verzióban. A `php://input` csak a hívás idejére cserélődik.
     */
    private function nearbyMasses(int $verzio, array $bemenet): array {
        $_REQUEST['v'] = (string) $verzio;
        MockPhpInputStreamWrapper::mockPhpInput(json_encode($bemenet));
        try {
            $api = new \Api\NearbyMasses();
            $api->run();
        } finally {
            MockPhpInputStreamWrapper::restorePhpInput();
            stream_wrapper_restore('php');
        }

        self::assertSame(0, $api->return['error'], $api->return['text'] ?? 'hiba');
        return $api->return['misek'];
    }

    /** Egy egész nap Budapest belvárosában, a következő vasárnapon. */
    private function vasarnapBudapesten(int $verzio): array {
        $nap = date('Y-m-d', strtotime('next sunday'));
        return $this->nearbyMasses($verzio, [
            'lat' => self::LAT,
            'lon' => self::LON,
            'radius' => 5.0,
            'from' => $nap . 'T00:00:00',
            'until' => $nap . 'T23:59:00',
            'limit' => 20,
        ]);
    }

    /* ---------- a v4 válasza NEM változhat ---------- */

    public function testTheFourthVersionItemShapeIsUnchanged(): void {
        $misek = $this->vasarnapBudapesten(4);

        if (!$misek) {
            self::markTestSkipped('ezen a napon nincs mise a környéken');
        }
        foreach ($misek as $mise) {
            self::assertSame(self::V4_KULCSOK, array_keys($mise),
                'a v4 tétele megváltozott: ' . implode(', ', array_keys($mise)));
        }
    }

    /* ---------- a v5 új tartalma ---------- */

    public function testTheFifthVersionItemsCarryTheMassAttributes(): void {
        $misek = $this->vasarnapBudapesten(5);

        if (!$misek) {
            self::markTestSkipped('ezen a napon nincs mise a környéken');
        }
        foreach ($misek as $mise) {
            self::assertSame(self::V5_KULCSOK, array_keys($mise));
            self::assertIsInt($mise['id']);
            self::assertIsString($mise['ritus']);
            self::assertIsString($mise['megjegyzes']);
            self::assertIsInt($mise['hossz_perc']);
            self::assertContains($mise['kategoria'], ['MASS', 'ADORATION', 'CONFESSION', 'OTHER', null]);
            foreach (['nyelvek', 'tipusok'] as $lista) {
                self::assertIsArray($mise[$lista]);
                self::assertTrue(array_is_list($mise[$lista]), $lista . ' JSON-ban objektum lenne');
                foreach ($mise[$lista] as $elem) {
                    self::assertIsString($elem);
                }
            }
        }
    }

    /**
     * A jegy kérése: ugyanazok a jellemzők, mint a v5 `church` miséinél. Azonosító szerint
     * párosítunk: a jellemző a miséé, nem az alkalomé, így időzóna-összevetés nem kell.
     */
    public function testTheFifthVersionMatchesTheChurchEndpoint(): void {
        $nap = date('Y-m-d', strtotime('next sunday'));
        $templom = \Eloquent\Church::find(1);
        $templomMisek = $templom->toAPIArray('minimal', $nap, 5)['misek'];

        $kozeli = $this->nearbyMasses(5, [
            'lat' => (float) $templom->lat,
            'lon' => (float) $templom->lon,
            'radius' => 0.5,
            'from' => $nap . 'T00:00:00',
            'until' => $nap . 'T23:59:00',
            'limit' => 100,
        ]);
        $kozeli = array_values(array_filter($kozeli, fn($m) => $m['church']['id'] === 1));

        $parok = 0;
        foreach ($templomMisek as $mise) {
            foreach ($kozeli as $tetel) {
                if ($tetel['id'] !== $mise['mise_id']) {
                    continue;
                }
                $parok++;
                self::assertSame($mise['megnevezes'], $tetel['title']);
                foreach (['ritus', 'nyelvek', 'tipusok', 'megjegyzes', 'hossz_perc', 'kategoria'] as $mezo) {
                    self::assertSame($mise[$mezo], $tetel[$mezo], $mezo . ' eltér a church végponttól');
                }
            }
        }

        if ($parok === 0) {
            self::markTestSkipped('a két végpont ezen a napon nem ad közös misét');
        }
    }

    /**
     * A jegy példája: a bazilikában ugyanakkor kezdődik egy magyar mise és egy angol
     * nyelvű csendes mise a Mária-kápolnában (98066). A v5 tétele megkülönbözteti őket.
     */
    public function testTheIssueExampleIsDistinguishable(): void {
        $misek = $this->nearbyMasses(5, [
            'lat' => 47.5008,
            'lon' => 19.0538,
            'radius' => 0.1,
            'from' => date('Y-m-d') . 'T00:00:00',
            'until' => date('Y-m-d', strtotime('+7 days')) . 'T23:59:00',
            'limit' => 100,
        ]);

        $angol = array_values(array_filter($misek, fn($m) => $m['id'] === 98066));
        if (!$angol) {
            self::markTestSkipped('a 98066-os mise nincs az adatban a következő héten');
        }

        self::assertSame(['en'], $angol[0]['nyelvek']);
        self::assertSame(['SILENT'], $angol[0]['tipusok']);
        self::assertSame('Mária-kápolnában', $angol[0]['megjegyzes']);
    }

    /* ---------- #938: kategóriaszűrő és a már folyó alkalom ---------- */

    private function hetBudapesten(int $verzio, array $tobbi = []): array {
        return $this->nearbyMasses($verzio, $tobbi + [
            'lat' => self::LAT,
            'lon' => self::LON,
            'radius' => 15.0,
            'from' => date('Y-m-d') . 'T00:00:00',
            'until' => date('Y-m-d', strtotime('+7 days')) . 'T23:59:00',
            'limit' => 100,
        ]);
    }

    /** „Hol van szentségimádás a közelben?”: a kliensnek nem kell a címfelismerőt újraírnia. */
    public function testCategoriesNarrowTheItemsToAdoration(): void {
        $misek = $this->hetBudapesten(5, ['categories' => ['ADORATION']]);

        if (!$misek) {
            self::markTestSkipped('a következő héten nincs szentségimádás a környéken');
        }
        foreach ($misek as $mise) {
            self::assertSame('ADORATION', $mise['kategoria'], $mise['title']);
        }
    }

    /** A szűrő v4-ben is megy, de a v4 tétele attól még nem kap új mezőt. */
    public function testTheFourthVersionAcceptsCategoriesButKeepsItsShape(): void {
        $misek = $this->hetBudapesten(4, ['categories' => ['ADORATION']]);

        if (!$misek) {
            self::markTestSkipped('a következő héten nincs szentségimádás a környéken');
        }
        $md = new \MassDefinitions();
        foreach ($misek as $mise) {
            self::assertSame(self::V4_KULCSOK, array_keys($mise));
            self::assertSame('ADORATION', $md->categoryForTitle($mise['title']), $mise['title']);
        }
    }

    public function testAnUnknownCategoryIsRejected(): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Field 'categories' should be one of");

        $this->hetBudapesten(5, ['categories' => ['SZENTSEGIMADAS']]);
    }

    public function testCategoriesMustBeAList(): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Field 'categories' should be a list/array.");

        $this->hetBudapesten(5, ['categories' => 'ADORATION']);
    }

    /**
     * Egy megadott hosszú szentségimádás, egyenesen az indexből: a templom koordinátája,
     * a kezdése és a hossza. Null, ha az adatban nincs ilyen.
     */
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
     * A jegy lényege: a 19 és 22 óra közötti szentségimádás 20 órakor is találat. Csak
     * mise nélküli kategóriára keresve; kategória nélkül és misével együtt marad a kezdés
     * szerinti szűrés.
     */
    public function testAnAdorationInProgressIsFoundOnlyWhenSearchingForIt(): void {
        $alkalom = $this->hosszuSzentsegimadas();
        if ($alkalom === null) {
            self::markTestSkipped('az indexben nincs megadott hosszú szentségimádás');
        }

        $kezdes = \Carbon\Carbon::parse($alkalom->start_date)->setTimezone('UTC');
        $keres = fn(array $tobbi): array => $this->nearbyMasses(5, $tobbi + [
            'lat' => (float) $alkalom->church->lat,
            'lon' => (float) $alkalom->church->lon,
            'radius' => 0.5,
            // Egy perccel a kezdés után: az alkalom már folyik, de nem ebben a percben kezdődött.
            'from' => $kezdes->copy()->addMinute()->format('c'),
            'until' => $kezdes->copy()->addMinutes(2)->format('c'),
            'limit' => 100,
        ]);
        $talalt = static fn(array $misek): array
            => array_values(array_filter($misek, fn($m) => $m['id'] === (int) $alkalom->mass_id));

        $folyo = $talalt($keres(['categories' => ['ADORATION']]));
        self::assertNotEmpty($folyo, 'a már folyó szentségimádást nem találta meg');
        self::assertSame('ADORATION', $folyo[0]['kategoria']);
        self::assertSame((int) $alkalom->duration_minutes, $folyo[0]['hossz_perc']);
        self::assertLessThan(
            $kezdes->copy()->addMinute()->getTimestamp(),
            \Carbon\Carbon::parse($folyo[0]['start_date'])->getTimestamp(),
            'a tétel a megadott időszak előtt kezdődött, így kell kimennie'
        );

        self::assertSame([], $talalt($keres([])), 'kategória nélkül a kezdés szerinti szűrés marad');
        self::assertSame([], $talalt($keres(['categories' => ['ADORATION', 'MASS']])),
            'misével együtt a kezdés szerinti szűrés marad');
    }
}
