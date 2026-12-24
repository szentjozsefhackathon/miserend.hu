<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A templomoldal szerveroldali miserendje (`WeekSchedule::churchPageList()`), rögzített
 * „ma" dátummal. Tranzakcióban fut, tearDown-ban rollback.
 */
final class ChurchWeekScheduleTest extends TestCase {

    /** Szeged, Havas Boldogasszony: karácsonykor ünnepi rend. */
    private const SZEGED = 1155;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();
        \Eloquent\CalMass::forgetPeriodCache();
        Carbon::setTestNow(Carbon::parse('2026-12-21 12:00:00', 'Europe/Budapest'));
    }

    protected function tearDown(): void {
        Carbon::setTestNow();
        DB::rollBack();
        \Eloquent\CalMass::forgetPeriodCache();
        parent::tearDown();
    }

    private function lista(int $tid): array {
        return \WeekSchedule::churchPageList(\Eloquent\Church::find($tid), Carbon::now()->startOfDay());
    }

    public function testAHetNapjaiMaEsHolnapFelirattalKezdodnek(): void {
        $napok = $this->lista(self::SZEGED)['napok'];

        self::assertCount(7, $napok);
        self::assertSame('Ma, hétfő (december 21.)', $napok[0]['felirat']);
        self::assertSame('Holnap, kedd (december 22.)', $napok[1]['felirat']);
        self::assertSame('Csütörtök (december 24.)', $napok[3]['felirat']);
        self::assertSame('2026-12-27', $napok[6]['datum']);
    }

    /** A nyomtatott lap heti táblája ezeket a napokat kihagyná, a lista nem. */
    public function testKaracsonykorAzUnnepiRendLatszik(): void {
        $napok = array_column($this->lista(self::SZEGED)['napok'], 'alkalmak', 'datum');

        foreach (['2026-12-25', '2026-12-26'] as $datum) {
            self::assertSame(['7:00', '9:00', '11:00', '18:00'], array_column($napok[$datum], 'ido'), $datum);
        }
        self::assertSame('2026-12-25T07:00:00', $napok['2026-12-25'][0]['kezdet']);
    }

    public function testAzAlkalmiNapokAHetUtanJonnekLegfeljebbTiz(): void {
        $alkalmiak = $this->lista(self::SZEGED)['alkalmiak'];

        self::assertNotEmpty($alkalmiak);
        self::assertLessThanOrEqual(10, count($alkalmiak));
        foreach ($alkalmiak as $nap) {
            self::assertGreaterThan('2026-12-27', $nap['datum']);
            self::assertLessThanOrEqual('2027-03-21', $nap['datum']);
            self::assertNotEmpty($nap['alkalmak']);
        }
    }

    private function egyszeriMise(int $tid, array $mezok): void {
        DB::table('cal_masses')->insert($mezok + [
            'church_id' => $tid,
            'title' => 'Szentmise',
            'types' => '[]',
            'rite' => 'ROMAN_CATHOLIC',
            'lang' => 'hu',
            'comment' => '',
            'start_date' => '2026-12-22T10:00:00',
            'duration' => '{"hours":1}',
            'rrule' => '{"freq":"daily","count":1,"dtstart":"2026-12-22T10:00:00"}',
        ]);
    }

    public function testCimNyelvRitusEsMegjegyzesOlvashatoAlakban(): void {
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, [
            'title' => 'MASS_TITLE.ADORATION',
            'rite' => 'GREEK_CATHOLIC',
            'lang' => 'de',
            'comment' => 'a kápolnában<br />csendes',
        ]);

        $alkalom = $this->lista(1)['napok'][1]['alkalmak'][0];

        self::assertSame('10:00', $alkalom['ido']);
        self::assertSame('Szentségimádás', $alkalom['cim']);
        self::assertSame('német nyelven', $alkalom['nyelv']);
        self::assertSame('Görögkatolikus', $alkalom['ritus']);
        self::assertSame('a kápolnában csendes', $alkalom['megjegyzes']);
    }

    public function testMagyarNyelvSajatRitusEsImportJelolesNemLatszik(): void {
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, ['comment' => \ExternalCalendarImporter::IMPORT_MARKER]);

        $alkalom = $this->lista(1)['napok'][1]['alkalmak'][0];

        self::assertSame(['', '', ''], [$alkalom['nyelv'], $alkalom['ritus'], $alkalom['megjegyzes']]);
    }

    /** #431: a máshol tartott misénél a hely is látszik, különben rossz templomba mennek. */
    public function testSajatHelyszinnelAHelyIsLatszik(): void {
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, [
            'location_lat' => 46.18, 'location_lon' => 20.03, 'location_name' => 'Röszkei puszta, kereszt',
        ]);

        $hely = $this->lista(1)['napok'][1]['alkalmak'][0]['hely'];

        self::assertSame('Röszkei puszta, kereszt', $hely['nev']);
        self::assertSame('https://www.openstreetmap.org/?mlat=46.18&mlon=20.03#map=16/46.18/20.03', $hely['terkep']);
    }

    /** Koordináta nélkül nincs térkép, de a helynév látszik. */
    public function testKoordinataNelkuliHelynevLinkNelkulLatszik(): void {
        foreach ([[], ['location_lat' => 46.18]] as $koordinata) {
            DB::table('cal_masses')->where('church_id', 1)->delete();
            $this->egyszeriMise(1, $koordinata + ['location_name' => 'Plébániai <b>hittanterem</b>']);

            $lista = $this->lista(1);
            $hely = $lista['napok'][1]['alkalmak'][0]['hely'];
            self::assertSame(['Plébániai hittanterem', null, null, null],
                [$hely['nev'], $hely['lat'], $hely['lon'], $hely['terkep']]);

            $html = $GLOBALS['twig']->render('church/_miserend-lista.twig', ['miserendLista' => $lista]);
            self::assertStringContainsString('<span>Helyszín: Plébániai hittanterem</span>', $html);
            self::assertStringNotContainsString('openstreetmap', $html);
        }
    }

    /** Helynév és koordináta nélkül nincs saját helyszín. */
    public function testFelKoordinataHelynevNelkulNemSajatHelyszin(): void {
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, ['location_lat' => 46.18]);

        self::assertNull($this->lista(1)['napok'][1]['alkalmak'][0]['hely']);
    }

    /** 2413, január 3.: a nem heti alkalom csak a napot választja ki, a heti misék is látszanak. */
    public function testAzAlkalmiNaponANapMindenAlkalmaLatszik(): void {
        $napok = array_column($this->lista(2413)['alkalmiak'], 'alkalmak', 'datum');

        self::assertSame(['7:30', '9:00', '10:30', '12:00', '18:00', '19:30'],
            array_column($napok['2027-01-03'], 'ido'));
    }

    /** 1155-nek nincs tíznél több ünnepe 90 napon belül, a 213-asnak van. */
    /** A 2413-as templomnál január 1-jén a heti és az ünnepi rend is ad 7:00-s és 18:00-s misét. */
    public function testAzonosAlkalomEgyszerLatszik(): void {
        $napok = array_column($this->lista(2413)['alkalmiak'], 'alkalmak', 'datum');

        $sorok = array_map('serialize', $napok['2027-01-01']);
        self::assertSame(array_unique($sorok), $sorok);
        self::assertSame(1, count(array_keys(array_column($napok['2027-01-01'], 'ido'), '18:00')));
    }

    public function testHosszuMegjegyzesNemIsmetlodik(): void {
        $lista = $this->lista(2413);
        $megjegyzesek = [];
        foreach (['napok', 'alkalmiak'] as $resz) {
            foreach ($lista[$resz] as $nap) {
                $megjegyzesek[$resz] = array_merge($megjegyzesek[$resz] ?? [], array_column($nap['alkalmak'], 'megjegyzes'));
            }
        }
        $hosszu = static fn(array $lista) => array_filter($lista, static fn($m) => mb_strlen($m) > 60);

        self::assertNotEmpty($hosszu($megjegyzesek['napok']));
        self::assertSame([], array_values(array_intersect($hosszu($megjegyzesek['alkalmiak']), $megjegyzesek['napok'])));
    }

    public function testTiznelTobbAlkalmiNapnalJelzesAll(): void {
        self::assertFalse($this->lista(self::SZEGED)['tobbAlkalom']);

        $lista = $this->lista(213);
        self::assertCount(10, $lista['alkalmiak']);
        self::assertTrue($lista['tobbAlkalom']);
        self::assertStringContainsString('További alkalmak a letölthető naptárban.',
            $GLOBALS['twig']->render('church/_miserend-lista.twig', ['miserendLista' => $lista]));
    }

    public function testUresHetnelAKovetkezoAlkalomAll(): void {
        foreach ([
            246 => ['2027-01-03', 'vasárnap (január 3.)', '10:30'],
            518 => ['2027-07-03', 'szombat (július 3.)', '18:00'], // 90 napon is túl
        ] as $tid => $vart) {
            $lista = $this->lista($tid);
            $k = $lista['kovetkezo'];

            self::assertFalse($lista['ures'], (string) $tid);
            self::assertSame($vart, [$k['datum'], $k['felirat'], $k['alkalom']['ido']], (string) $tid);

            $html = $GLOBALS['twig']->render('church/_miserend-lista.twig', ['miserendLista' => $lista]);
            self::assertStringContainsString('A következő hét napban nincs ismert alkalom. Következő: ' . $vart[1], $html);
            self::assertStringNotContainsString('Nincs szentmise', $html);
            self::assertStringNotContainsString('nincs ismert miserend', $html);
        }
    }

    public function testNemUresHetnelNincsKovetkezoSor(): void {
        self::assertNull($this->lista(self::SZEGED)['kovetkezo']);
    }

    /** A jövő év utolsó napja még számít, az azutáni már nem. */
    public function testAJovoEvVegeigKeres(): void {
        foreach (['2027-12-31' => false, '2028-01-02' => true] as $datum => $ures) {
            DB::table('cal_masses')->where('church_id', 1)->delete();
            $this->egyszeriMise(1, [
                'start_date' => $datum . 'T10:00:00',
                'rrule' => '{"freq":"daily","count":1,"dtstart":"' . $datum . 'T10:00:00"}',
            ]);

            $lista = $this->lista(1);

            self::assertSame($ures, $lista['ures'], $datum);
            self::assertSame($ures ? null : $datum, $lista['kovetkezo']['datum'] ?? null);
        }
    }

    /** 1192: a heti 0:00 azt jelenti, hogy az időpont nem ismert. */
    public function testAHetiNullaOraIdopontjaIsmeretlen(): void {
        $lista = $this->lista(1192);
        $alkalom = $lista['napok'][1]['alkalmak'][0];

        self::assertSame('időpont ismeretlen', $alkalom['ido']);
        self::assertSame('délután', $alkalom['megjegyzes']);

        $html = $GLOBALS['twig']->render('church/_miserend-lista.twig', ['miserendLista' => $lista]);
        self::assertStringContainsString('<span>időpont ismeretlen</span>', $html);
        self::assertStringContainsString('délután', $html);
        self::assertStringNotContainsString('T00:00:00', $html);
    }

    /** Az éjféli mise nem heti: az marad 0:00. */
    public function testAzEjfeliMiseMaradNullaOra(): void {
        $GLOBALS['_tidsToWorkWith'] = [];
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, [
            'start_date' => '2026-12-25T00:00:00',
            'rrule' => '{"freq":"daily","count":1,"dtstart":"2026-12-25T00:00:00"}',
        ]);

        $oldal = new \Html\Church\Church([1]);
        $alkalom = $oldal->miserendLista['napok'][4]['alkalmak'][0];

        self::assertSame(['0:00', false], [$alkalom['ido'], $alkalom['ismeretlen']]);
        self::assertStringContainsString('"startDate":"2026-12-25T00:00:00"', $oldal->jsonLd);
    }

    public function testAMasholTartottMiseAKeresoAdatokbanIsMasholVan(): void {
        $GLOBALS['_tidsToWorkWith'] = [];
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, ['location_lat' => 46.18, 'location_lon' => 20.03]);

        $oldal = new \Html\Church\Church([1]);
        $esemeny = json_decode($oldal->jsonLd, true, 512, JSON_THROW_ON_ERROR)['event'][0];

        self::assertSame('Place', $esemeny['location']['@type']);
        self::assertArrayNotHasKey('name', $esemeny['location']);
        self::assertArrayNotHasKey('address', $esemeny['location']);
        self::assertSame(46.18, $esemeny['location']['geo']['latitude']);

        $html = $GLOBALS['twig']->render('church/_miserend-lista.twig', ['miserendLista' => $oldal->miserendLista]);
        self::assertStringContainsString('Helyszín: <a href="https://www.openstreetmap.org/?mlat=46.18', $html);
        self::assertStringContainsString('>a templomtól eltérő helyen</a>', $html);
    }

    public function testKoordinataNelkuliHelynevAKeresoAdatokbanMagabanAll(): void {
        $GLOBALS['_tidsToWorkWith'] = [];
        DB::table('cal_masses')->where('church_id', 1)->delete();
        $this->egyszeriMise(1, ['location_name' => 'Plébániai hittanterem']);

        $oldal = new \Html\Church\Church([1]);
        $esemeny = json_decode($oldal->jsonLd, true, 512, JSON_THROW_ON_ERROR)['event'][0];

        self::assertSame(['@type' => 'Place', 'name' => 'Plébániai hittanterem'], $esemeny['location']);
    }

    public function testAzIsmeretlenIdopontNemMegyAKeresonek(): void {
        $GLOBALS['_tidsToWorkWith'] = [];

        $oldal = new \Html\Church\Church([1192]);

        self::assertStringContainsString('"startDate":"2026-12-27T09:30:00"', $oldal->jsonLd);
        self::assertStringNotContainsString('T00:00:00', $oldal->jsonLd);
    }

    public function testMiseNelkuliTemplomListajaUres(): void {
        DB::table('cal_masses')->where('church_id', 1)->delete();

        self::assertTrue($this->lista(1)['ures']);
    }

    /** A közös naptár a fíliák miséit is mutatja: az egy templom listája félrevezetne. */
    public function testAPlebaniaKozosLapjanNincsListaEsEsemeny(): void {
        $GLOBALS['_tidsToWorkWith'] = [];
        $regi = $_REQUEST;

        try {
            foreach ([
                ['q' => \Html\Church\Church::CSALAD_UTVONAL . '/' . self::SZEGED],
                ['q' => 'templom/' . self::SZEGED, 'csalad' => '1'],
            ] as $keres) {
                $_REQUEST = $keres;
                $oldal = new \Html\Church\Church([self::SZEGED]);
                $adat = json_decode($oldal->jsonLd, true, 512, JSON_THROW_ON_ERROR);

                self::assertNull($oldal->miserendLista, json_encode($keres));
                self::assertArrayNotHasKey('event', $adat, json_encode($keres));
                self::assertSame('CatholicChurch', $adat['@type']);
            }
        } finally {
            $_REQUEST = $regi;
        }
    }

    /** A naptár is a szerver időpontjait mutatja, ezért a páratlan heti mise a listában is lehet. */
    public function testParosVagyParatlanHetiMisenelIsVanLista(): void {
        $GLOBALS['_tidsToWorkWith'] = [];
        $mise = \Eloquent\CalMass::where('church_id', self::SZEGED)->get()
            ->first(static fn($m) => ($m->rrule['freq'] ?? '') === 'weekly');
        $mise->rrule = ['byweekno' => range(1, 53, 2)] + $mise->rrule;
        DB::table('cal_masses')->where('id', $mise->id)->update(['rrule' => json_encode($mise->rrule)]);

        $oldal = new \Html\Church\Church([self::SZEGED]);

        self::assertNull($oldal->miserendLista);
        self::assertNull($oldal->miserendDoboz);
        self::assertArrayNotHasKey('event', json_decode($oldal->jsonLd, true, 512, JSON_THROW_ON_ERROR));
    }

    /** Javítani a naptárban lehet, ott nincs mellette másik miserend. */
    public function testJavitaskorANaptarVanADobozHelyen(): void {
        $GLOBALS['_tidsToWorkWith'] = [];
        $regi = $_REQUEST;

        try {
            $_REQUEST = ['q' => 'templom/' . self::SZEGED];
            $oldal = new \Html\Church\Church([self::SZEGED]);
            self::assertFalse($oldal->javitas);
            self::assertSame(self::SZEGED, $oldal->miserendDoboz['templom']);

            $_REQUEST['javitas'] = '1';
            $oldal = new \Html\Church\Church([self::SZEGED]);
            self::assertTrue($oldal->javitas);
            self::assertNull($oldal->miserendLista);
            self::assertNull($oldal->miserendDoboz);
        } finally {
            $_REQUEST = $regi;
        }
    }

    public function testATemplomoldalAdjaAListatEsAKeresoAdatokat(): void {
        $GLOBALS['_tidsToWorkWith'] = [];

        $oldal = new \Html\Church\Church([self::SZEGED]);
        $adat = json_decode($oldal->jsonLd, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('CatholicChurch', $adat['@type']);
        self::assertSame(DOMAIN . '/templom/' . self::SZEGED, $adat['url']);
        self::assertNotEmpty($adat['name']);
        self::assertNotEmpty($adat['address']['streetAddress']);
        self::assertEqualsWithDelta(46.24, $adat['geo']['latitude'], 0.01);
        self::assertCount(
            array_sum(array_map(static fn($nap) => count($nap['alkalmak']), $oldal->miserendLista['napok'])),
            $adat['event']
        );
        self::assertSame('2026-12-21T06:00:00', $adat['event'][0]['startDate']);
    }
}
