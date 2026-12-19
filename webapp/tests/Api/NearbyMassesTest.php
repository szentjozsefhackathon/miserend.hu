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
    private const V5_KULCSOK = ['id', 'start_date', 'title', 'ritus', 'nyelvek', 'tipusok', 'megjegyzes', 'hossz_perc', 'distance_km', 'church'];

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
                foreach (['ritus', 'nyelvek', 'tipusok', 'megjegyzes', 'hossz_perc'] as $mezo) {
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
}
