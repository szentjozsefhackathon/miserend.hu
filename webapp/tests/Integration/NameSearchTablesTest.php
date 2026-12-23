<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A névkeresés a saját táblákból (NAME_SEARCH=sql): NameIndex és NameSearch.
 *
 * Kitalált nevekkel dolgozik, hogy a seed templomai ne szóljanak bele. Tranzakcióban fut,
 * tearDown-ban rollback.
 */
class NameSearchTablesTest extends TestCase {

    private ?string $originalSetting;

    protected function setUp(): void {
        parent::setUp();
        // Az env() előbb a $_SERVER-t nézi, a putenv() ott nem látszana.
        $this->originalSetting = $_SERVER['NAME_SEARCH'] ?? null;
        $_SERVER['NAME_SEARCH'] = 'sql';
        DB::beginTransaction();
    }

    protected function tearDown(): void {
        DB::rollBack();
        if ($this->originalSetting === null) {
            unset($_SERVER['NAME_SEARCH']);
        } else {
            $_SERVER['NAME_SEARCH'] = $this->originalSetting;
        }
        parent::tearDown();
    }

    /** @param array<string, string> $osmNames OSM-kulcs => név */
    private function church(string $town, string $name, string $otherName = '', string $address = '', array $osmNames = []): int {
        $row = (array) DB::table('templomok')->where('ok', 'i')->first();
        $id = szabadTemplomId();
        DB::table('templomok')->insert(
            ['id' => $id, 'nev' => $name, 'ismertnev' => $otherName, 'cim' => $address, 'ok' => 'i'] + $row
        );
        DB::table('lookup_boundary_church')->insert(['church_id' => $id, 'boundary_id' => $this->boundary($town, 8)]);
        foreach ($osmNames as $key => $value) {
            DB::table('attributes')->insert(['church_id' => $id, 'key' => $key, 'value' => $value, 'fromOSM' => 1]);
        }
        NameIndex::refresh([$id]);
        return $id;
    }

    private function boundary(string $name, int $level): int {
        $id = DB::table('boundaries')->insertGetId([
            'boundary' => 'administrative', 'admin_level' => $level, 'name' => $name, 'alt_name' => '',
            'osmtype' => 'relation', 'osmid' => random_int(600000, 699999),
        ]);
        // Törölt terület kapcsolatai az adatbázisban maradhattak, és az azonosító új területé lehet.
        DB::table('lookup_boundary_church')->where('boundary_id', $id)->delete();
        return $id;
    }

    /** @return int[] */
    private function find(string $text): array {
        return array_keys(NameSearch::find($text)['churches']);
    }

    public function testEkezetEsKisbetuNelkulBontSzavakra(): void {
        self::assertSame(['szent', 'istvan', 'templom'], NameIndex::words('Szent István-templom'));
        self::assertSame(['targusor', 'biserica'], NameIndex::words('TÂRGUŞOR (Biserica)'));
        self::assertSame(['becej', 'sv', 'dorde'], NameIndex::words('Bečej, Sv. Đorđe'));
        self::assertSame(['fo', 'utca', '8b'], NameIndex::words('Fő u. 8/b'));
    }

    public static function fields(): array {
        return [
            'település'           => ['Kvarcfalva'],
            'ékezet nélkül'       => ['orvenyko'],
            'név'                 => ['Szent Örvénykő'],
            'ismertnév'           => ['Zöldkereszt kápolna'],
            'OSM-név'             => ['Vrtlogkamen'],
            'utca és település'   => ['Bazaltsor utca Kvarcfalva'],
            'más házszám'         => ['Bazaltsor u. 99, Kvarcfalva'],
            'a szó eleje'         => ['Kvarcf'],
            'a szó része'         => ['azaltso'],
            'egy hiányzó betű'    => ['Kvacfalva'],
            'felcserélt betűk'    => ['Kvarcafvla Örvénykő'],
            'két hiba 8 betűtől'  => ['Kvorcfalvo'],
        ];
    }

    #[DataProvider('fields')]
    public function testMindenMezobenEsElutveIsMegtalalja(string $text): void {
        $id = $this->church('Kvarcfalva', 'Szent Örvénykő-templom', 'Zöldkereszt kápolna', 'Bazaltsor u. 8/b',
            ['alt_name:sr' => 'Vrtlogkamen']);

        self::assertSame([$id], $this->find($text));
    }

    public function testRovidSzobanKetHibaMarNemTalalat(): void {
        $this->church('Kvarcos', 'Örvénykő-templom');

        self::assertSame([], $this->find('Kvorcas'));
    }

    public function testMindenSzonakMegKellLennie(): void {
        $both = $this->church('Kvarcfalva', 'Örvénykő-templom');
        $this->church('Kvarcfalva', 'Zöldkereszt-templom');
        $this->church('Bazaltsor', 'Örvénykő-templom');

        self::assertSame([$both], $this->find('Örvénykő Kvarcfalva'));
    }

    public function testHaEgyikbenSincsMindenSzoALegtobbSzotTartalmazoJon(): void {
        $two = $this->church('Kvarcfalva', 'Örvénykő-templom');
        $this->church('Kvarcfalva', 'Zöldkereszt-templom');

        self::assertSame([$two], $this->find('Örvénykő Kvarcfalva qqxyzqq'));
    }

    public function testATelepulesNeveCsakAzEgeszSzotTalaljaMeg(): void {
        $town = $this->church('Gránitpart', 'Zöldkereszt-templom');
        $street = $this->church('Bazaltsor', 'Zöldkereszt-templom', '', 'Gránitpart utca 1.');
        $this->church('Bazaltsor', 'Gránitpartos-templom');
        $this->church('Nagygránitpart', 'Zöldkereszt-templom');

        self::assertSame([$town, $street], $this->find('gránitpart'));
        self::assertCount(4, NameSearch::find('gránitpart', true)['churches'], 'gépelés közben a hosszabb szavak is');
    }

    public function testAzATelepulesnevAmiInkabbNevAReszekbenIsKell(): void {
        $this->church('Gránitpart', 'Zöldkereszt-templom');
        for ($i = 0; $i < 11; $i++) {
            $this->church('Bazaltsor', 'Gránitpart-templom');
        }
        $part = $this->church('Bazaltsor', 'Nagygránitpart-templom');

        self::assertContains($part, $this->find('gránitpart'));
    }

    public function testARoviditesekIsSzavak(): void {
        self::assertSame(['szent', 'istvan', 'budapest'], NameIndex::words('Szt. István, Bp.'));
    }

    public function testReszlegesTalalatnalARitkabbSzoSzamit(): void {
        $rare = $this->church('Bazaltsor', 'Örvénykő-templom');
        $this->church('Bazaltsor', 'Zöldkereszt-templom');
        $this->church('Bazaltsor', 'Zöldkereszt-kápolna');

        self::assertSame([$rare], $this->find('Örvénykő Zöldkereszt'));
    }

    public static function townWithOtherWords(): array {
        return [
            'elütve egy másik falu'    => ['Gránitos Kvarcfalva'],
            'egy hosszabb szó eleje'   => ['Kvarcfalva mészvir'],
            'egy hosszabb szó része'   => ['Kvarcfalva szvirá'],
            'ugyanaz a szó egy névben' => ['Kvarcfalva örvénykő'],
            'több szó'                 => ['örvénykő gránitos Kvarcfalva qqxyzqq'],
        ];
    }

    #[DataProvider('townWithOtherWords')]
    public function testReszlegesTalalatnalATelepulesNeveDont(string $text): void {
        $towns = [$this->church('Kvarcfalva', 'Zöldkereszt-templom'), $this->church('Kvarcfalva', 'Bazaltsor-templom')];
        $this->church('Gránitás', 'Örvénykő-templom');
        $this->church('Örvényhely', 'Mészvirágos-templom');

        $found = NameSearch::find($text);
        self::assertTrue($found['partial']);
        self::assertEqualsCanonicalizing($towns, array_keys($found['churches']));
    }

    public function testReszlegesTalalatnalAGyengebbEgyezesCsakASorrendbenSzamit(): void {
        $plain = $this->church('Kvarcfalva', 'Bazaltsor-templom');
        $similar = $this->church('Kvarcfalva', 'Mészvirágos-templom');

        self::assertSame([$similar, $plain], $this->find('Kvarcfalva mészvir qqxyzqq'));
    }

    public static function everydayWords(): array {
        return [
            'egy név eleje'       => ['Kvarcfalva mise'],
            'egy név része'       => ['Kvarcfalva este'],
            'elöl, több szó'      => ['Vasárnapi MISÉK, Kvarcfalva'],
            'egy másik szó része' => ['római katolikus Kvarcfalva'],
        ];
    }

    /** A „Győr mise" ne csak a győri Misézőhelyet adja. */
    #[DataProvider('everydayWords')]
    public function testAHetkoznapiSzavakNemSzukitenek(string $text): void {
        $all = [$this->church('Kvarcfalva', 'Misézőhely', '', 'Kecskéstelep'), $this->church('Kvarcfalva', 'Görögkatolikus templom'),
            $this->church('Kvarcfalva', 'Bazaltsor-templom')];

        $found = NameSearch::find($text);
        self::assertFalse($found['partial']);
        self::assertEqualsCanonicalizing($all, array_keys($found['churches']));
        self::assertSame(['kvarcfalva'], array_keys($found['words']));
    }

    public function testHaCsakHetkoznapiSzotIrtakBeAzABeirtSzo(): void {
        $id = $this->church('Kvarcfalva', 'Misézőhely');

        self::assertContains($id, $this->find('mise'));
        self::assertSame([$id], array_keys(NameSearch::find('Kvarcfalva mise', true)['churches']), 'gépelés közben az utolsó szó számít');
    }

    public function testAzEgeszSzoElorebbVanMintAzIgyKezdodoTelepules(): void {
        $longer = $this->church('Kvarcosd', 'Zöldkereszt-templom');
        $whole = $this->church('Bazaltsor', 'Zöldkereszt-templom', 'Bazaltsori Kvarcos');

        self::assertSame([$whole, $longer], $this->find('Kvarcos'));
    }

    public function testATelepulesElorebbVanMintANevEsAzUtca(): void {
        $street = $this->church('Bazaltsor', 'Zöldkereszt-templom', '', 'Kvarcfalva utca 1.');
        $other = $this->church('Bazaltsor', 'Zöldkereszt-templom', 'Kvarcfalva');
        $name = $this->church('Bazaltsor', 'Kvarcfalva-templom');
        $town = $this->church('Kvarcfalva', 'Zöldkereszt-templom');

        self::assertSame([$town, $name, $other, $street], $this->find('Kvarcfalva'));
    }

    public function testAKetBetusSzoElejeCsakAVegenTalalat(): void {
        $id = $this->church('Kvarcfalva', 'Örvénykő-templom');

        self::assertSame([$id], $this->find('Kvarcfalva te'));
        self::assertSame([], $this->find('te qqxyzqq'));
    }

    public function testATeruletTemplomaiIsTalalatok(): void {
        $id = $this->church('Kvarcfalva', 'Örvénykő-templom');
        DB::table('lookup_boundary_church')->insert(['church_id' => $id, 'boundary_id' => $this->boundary('Gránit vármegye', 6)]);

        self::assertSame([$id], $this->find('Gránit vármegye'));

        // A terület után más szó is állhat: annak is meg kell lennie.
        $other = $this->church('Kvarcfalva', 'Zöldkereszt-templom');
        self::assertSame([$id], $this->find('Gránit vármegye örvénykő'));
        self::assertNotContains($other, $this->find('Gránit vármegye qqxyzqq'));
    }

    public function testABudapestiKeruletArabSzammalIs(): void {
        $town = $this->boundary('Budapest', 8);
        foreach (['VII. kerület', 'VIII. kerület'] as $district) {
            $id = $ids[] = $this->church('', 'Örvénykő-templom');
            DB::table('lookup_boundary_church')->insert([
                ['church_id' => $id, 'boundary_id' => $town],
                ['church_id' => $id, 'boundary_id' => $this->boundary($district, 9)],
            ]);
            NameIndex::refresh([$id]);
        }

        self::assertSame([$ids[0]], $this->find('Örvénykő Budapest 7. kerület'));
        self::assertSame([$ids[1]], $this->find('Örvénykő Budapest VIII. kerület'));
    }

    public function testABudapestVIINemAVIII(): void {
        DB::table('boundaries')->where('name', 'like', '%Budapest%')->delete();
        foreach (['VII', 'VIII', 'XVII'] as $district) {
            $ids[$district] = $this->church("Budapest $district. kerület", 'Örvénykő-templom');
        }

        self::assertSame([$ids['VII']], $this->find('Budapest VII'));
        self::assertSame([$ids['VIII']], $this->find('Budapest VIII'));
    }

    public function testMentesUtanARegiNevMarNemTalalat(): void {
        $id = $this->church('Kvarcfalva', 'Örvénykő-templom');
        DB::table('templomok')->where('id', $id)->update(['nev' => 'Zöldkereszt-templom']);
        NameIndex::refresh([$id]);

        self::assertSame([], $this->find('Örvénykő'));
        self::assertSame([$id], $this->find('Zöldkereszt'));
    }

    /** Amíg a táblák nem kellenek, mentés és cron sem nyúl hozzájuk: lehet, hogy meg sincsenek. */
    public function testHasznalatonKivulNemFrissul(): void {
        $id = $this->church('Kvarcfalva', 'Örvénykő-templom');
        $masses = $_SERVER['MASS_SEARCH'] ?? null;
        $_SERVER['MASS_SEARCH'] = 'elastic';
        $queries = [];
        foreach (['elastic', 'sql'] as $_SERVER['NAME_SEARCH']) {
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();
            NameIndex::refreshAfterSave([$id]);
            foreach (\Eloquent\Cron::registry() as $job) {
                if ($job['class'] === '\NameIndex') {
                    (new NameIndex())->{$job['function']}();
                }
            }
            $queries[] = count(DB::connection()->getQueryLog());
            DB::connection()->disableQueryLog();
        }
        if ($masses === null) {
            unset($_SERVER['MASS_SEARCH']);
        } else {
            $_SERVER['MASS_SEARCH'] = $masses;
        }

        self::assertSame(0, $queries[0]);
        self::assertGreaterThan(0, $queries[1]);
    }

    public function testALetiltottTemplomKikerul(): void {
        $id = $this->church('Kvarcfalva', 'Örvénykő-templom');
        DB::table('templomok')->where('id', $id)->update(['ok' => 'n']);
        NameIndex::refresh([$id]);

        self::assertSame([], $this->find('Örvénykő'));
    }

    public function testFurcsaSzovegreSincsHibaEsNemJonMindenTemplom(): void {
        NameIndex::refreshAll();
        $all = DB::table('templomok')->where('ok', 'i')->whereNull('deleted_at')->count();
        $texts = ['', '  ', str_repeat('a', 300), '%', '_', '___', '\'"`', '1234567', '0', '\\', "\xC3(", '中文'];

        foreach ($texts as $text) {
            self::assertSame([], NameSearch::find($text)['churches'], 'Beírt szöveg: ' . $text);
        }
        foreach (['s', str_repeat('szent ', 300), "Szent' OR 1=1 -- "] as $text) {
            self::assertLessThan($all * 0.75, count(NameSearch::find($text)['churches']), 'Beírt szöveg: ' . $text);
        }
    }

    public function testAzElasticMisekeresesIsEzeketATemplomokatKeri(): void {
        $id = $this->church('Kvarcfalva', 'Örvénykő-templom');

        $search = new Search('masses');
        $search->keyword('Kvarcfalva');
        self::assertStringContainsString('"terms":{"church.id":["' . $id . '"]}', json_encode($search->query));

        $search = new Search('masses');
        $search->keyword('qqxyzqq');
        $query = json_encode($search->query);
        self::assertStringNotContainsString('church.id', $query);
        self::assertStringContainsString('"title"', $query, 'A mise címe templom nélkül is találat.');
    }
}
