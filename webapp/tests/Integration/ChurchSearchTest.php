<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/** A templomkeresés az adatbázisból (NAME_SEARCH=sql), és hogy mikor nincs szükség Elasticsearch-re. */
class ChurchSearchTest extends TestCase {

    /** @var array<string, ?string> */
    private array $settings = [];
    /** @var int[] */
    private array $ids = [];

    protected function setUp(): void {
        foreach (['NAME_SEARCH', 'MASS_SEARCH'] as $name) {
            $this->settings[$name] = $_SERVER[$name] ?? null;
        }
        $this->set('sql', 'sql');
        DB::beginTransaction();
    }

    protected function tearDown(): void {
        DB::rollBack();
        foreach ($this->settings as $name => $value) {
            if ($value === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value;
            }
        }
    }

    private function set(string $names, string $masses): void {
        $_SERVER['NAME_SEARCH'] = $names;
        $_SERVER['MASS_SEARCH'] = $masses;
    }

    private function church(string $name, array $data = [], array $attributes = []): int {
        $id = szabadTemplomId();
        DB::table('templomok')->insert($data + ['id' => $id, 'nev' => $name, 'ok' => 'i', 'lat' => 10.0, 'lon' => 10.0,
            'plebania' => '', 'leiras' => '', 'megjegyzes' => '', 'misemegj' => '', 'bucsu' => '', 'adminmegj' => '', 'log' => '']);
        foreach ($attributes as $key => $value) {
            DB::table('attributes')->insert(['church_id' => $id, 'key' => $key, 'value' => $value, 'fromOSM' => 0]);
        }
        NameIndex::refresh([$id]);
        return $this->ids[] = $id;
    }

    private function mass(int $church, string $lang, string $rite): void {
        $start = '2026-09-09T08:00:00';
        DB::table('cal_masses')->insert(['church_id' => $church, 'title' => 'Szentmise', 'types' => '[]', 'rite' => $rite,
            'start_date' => $start, 'duration' => '{"hours":1}', 'lang' => $lang, 'comment' => '',
            'rrule' => json_encode(['freq' => 'daily', 'count' => 1, 'dtstart' => $start])]);
    }

    /** @return int[] */
    private function found(callable $filter): array {
        $search = Search::churches();
        self::assertInstanceOf(ChurchSearch::class, $search);
        $search->churchIds($this->ids);
        $filter($search);
        $ids = array_column($search->getResults(0, 100), 'id');
        self::assertFalse($search->searchFailed);
        self::assertSame(count($ids), $search->total);
        return $ids;
    }

    public function testRulesOfTheFilters(): void {
        $a = $this->church('Aaa', ['egyhazmegye' => 9], ['wheelchair' => 'yes']);
        $b = $this->church('Bbb', ['egyhazmegye' => 18, 'lat' => 11.0], ['wheelchair' => 'no', GlutenFreeCommunion::HOLIDAYS_KEY => 'always']);
        $c = $this->church('Ccc', ['egyhazmegye' => 18, 'lat' => 0, 'lon' => 0], ['wheelchair' => 'limited', GlutenFreeCommunion::HOLIDAYS_KEY => 'no']);
        $this->mass($a, 'sk,va', 'ROMAN_CATHOLIC');
        $this->mass($a, 'hu', 'ROMAN_CATHOLIC');
        $this->mass($b, 'hu', 'GREEK_CATHOLIC');
        $region = DB::table('boundaries')->insertGetId(['boundary' => 'administrative', 'admin_level' => 6, 'name' => 'Kvarcmegye',
            'alt_name' => '', 'osmtype' => 'relation', 'osmid' => 699999]);
        DB::table('lookup_boundary_church')->insert(['church_id' => $b, 'boundary_id' => $region]);

        $cases = [
            'szűrő nélkül név szerint' => [[$a, $b, $c], static fn($s) => null],
            'egyházmegye' => [[$b, $c], fn($s) => $s->diocese(18)],
            'terület' => [[$b], fn($s) => $s->boundaries([$region])],
            'nyelv több nyelvű miséből' => [[$a], fn($s) => $s->churchLanguages(['va', 'de'], [])],
            'nincs ilyen nyelv' => [[$b, $c], fn($s) => $s->churchLanguages([], ['sk'])],
            'van ez, nincs az' => [[$b], fn($s) => $s->churchLanguages(['hu'], ['sk'])],
            'rítus' => [[$b], fn($s) => $s->churchRites(['GREEK_CATHOLIC'], [])],
            'rítus kizárva' => [[$b, $c], fn($s) => $s->churchRites([], ['ROMAN_CATHOLIC'])],
            'kerekesszék' => [[$a, $c], fn($s) => $s->wheelchair(['yes', 'limited'])],
            'a „nem" nem szűrhető' => [[$a, $b, $c], fn($s) => $s->wheelchair(['no'])],
            'gluténmentes' => [[$b], fn($s) => $s->glutenFree(['holidays'])],
            'közelség' => [[$a], fn($s) => $s->nearLocation(10.001, 10.0, 1.0)],
            'nagy sugár, koordináta nélkül nem' => [[$a, $b], fn($s) => $s->nearLocation(47.0, -100.0, 20000.0)],
            'kizárt templom' => [[$a, $c], fn($s) => $s->withoutChurches([$b])],
        ];
        foreach ($cases as $name => [$expected, $filter]) {
            self::assertSame($expected, $this->found($filter), $name);
        }

        DB::table('templomok')->where('id', $a)->update(['ok' => 'n']);
        self::assertSame([$b, $c], $this->found(static fn() => null), 'rejtett templom');
    }

    public function testBestMatchFirstThenByName(): void {
        $part = $this->church('Aaa Örvénykövi kápolna');
        $second = $this->church('Örvénykő Ééé');
        $first = $this->church('Örvénykő Eee');
        self::assertSame([$first, $second, $part], $this->found(fn($s) => $s->keyword('örvénykő')));
        self::assertSame([], $this->found(fn($s) => $s->keyword('qqxyzqq')), 'találat nélkül nem jöhet minden templom');

        $search = Search::churches();
        $search->keyword('örvénykő');
        self::assertSame([$second], array_column($search->getResults(1, 1), 'id'), 'második lap');
        self::assertSame(3, $search->total);
    }

    public function testWhileTypingTheLastWordCanBeLonger(): void {
        // A „Kvarcos" itt település, a kész szövegnél csak az számít, gépelés közben a hosszabb szó is.
        $longer = $this->church('Kvarcoskúti kápolna');
        $exact = $this->church('Próba templom');
        $town = DB::table('boundaries')->insertGetId(['boundary' => 'administrative', 'admin_level' => 8, 'name' => 'Kvarcos',
            'alt_name' => '', 'osmtype' => 'relation', 'osmid' => 699998]);
        DB::table('lookup_boundary_church')->insert(['church_id' => $exact, 'boundary_id' => $town]);
        NameIndex::refresh([$exact]);

        self::assertSame([$exact], $this->found(fn($s) => $s->keyword('kvarcos')));
        self::assertSame([$exact, $longer], $this->found(fn($s) => $s->keyword('kvarcos', true)));
    }

    /** Az Elasticsearch sem lapoz ennél messzebb, és a túl nagy lap elfogyasztaná a memóriát. */
    public function testMoreThanTenThousandResultsAreRefused(): void {
        foreach ([[0, 10001, true], [9990, 11, true], [9990, 10, false]] as [$from, $size, $refused]) {
            $search = Search::churches();
            $search->getResults($from, $size);
            self::assertSame($refused, $search->searchFailed, "$from, $size");
        }
    }

    public function testFieldsOfTheResult(): void {
        $id = $this->church('Régi név', [], ['name:hu' => 'Kvarckő-templom', 'alt_name' => 'Kristálytemplom']);
        $search = Search::churches();
        $search->churchIds([$id]);
        [$church] = $search->getResults();
        self::assertSame(['id' => $id, 'nev' => 'Kvarckő-templom', 'names' => ['Kvarckő-templom'], 'ismertnev' => 'Kristálytemplom',
            'alternative_names' => ['Kristálytemplom'], 'varos' => '', 'score' => 0.0], (array) $church);
    }

    public function testElasticsearchIsUsedWhileOneSearchNeedsIt(): void {
        foreach ([['elastic', 'elastic', true], ['sql', 'elastic', true], ['elastic', 'sql', true], ['sql', 'sql', false]] as [$names, $masses, $used]) {
            $this->set($names, $masses);
            self::assertSame($used, Search::usesElasticsearch(), "$names, $masses");
            self::assertSame($names === 'sql', Search::churches() instanceof ChurchSearch);
        }
    }

    public function testNothingIsIndexedWithoutElasticsearch(): void {
        $log = [];
        $logger = static function ($line) use (&$log) { $log[] = $line; };
        $before = DB::table('stats_externalapi')->where('name', 'elasticsearch')->sum('count');

        \ExternalApi\ElasticsearchApi::updateChurches([1]);
        \ExternalApi\ElasticsearchApi::updateChurches();
        \ExternalApi\ElasticsearchApi::deleteChurches([1]);
        self::assertSame([], \ExternalApi\ElasticsearchApi::updateMasses([], [1], $logger));
        self::assertSame(0, \ExternalApi\ElasticsearchApi::reindexMissingMasses(100, $logger)['reindexed']);
        self::assertSame(0, \ExternalApi\ElasticsearchApi::reindexChurchesWithoutLocation(500, $logger)['reindexed']);

        self::assertCount(3, $log);
        self::assertSame($before, DB::table('stats_externalapi')->where('name', 'elasticsearch')->sum('count'));
    }
}
