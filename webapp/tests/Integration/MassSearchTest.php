<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';

/** A misekeresés a cal_mass_dates táblából: a szűrők szabályai, és hogy mentés után rögtön jó. */
class MassSearchTest extends TestCase {

    private const DAY = '2026-09-09';

    private int $church;
    /** @var array<string, ?string> */
    private array $settings = [];

    protected function setUp(): void {
        foreach (['NAME_SEARCH', 'MASS_SEARCH'] as $name) {
            $this->settings[$name] = $_SERVER[$name] ?? null;
            $_SERVER[$name] = 'sql';
        }
        $this->church = szabadTemplomId();
    }

    protected function tearDown(): void {
        if (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach (['cal_masses', 'cal_mass_dates', 'cal_mass_dates_stale'] as $table) {
            DB::table($table)->where('church_id', $this->church)->delete();
        }
        DB::table('templomok')->where('id', $this->church)->delete();
        foreach ($this->settings as $name => $value) {
            if ($value === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value;
            }
        }
        unset($_REQUEST['cron_init']);
    }

    private function addChurch(int $id, array $data = []): void {
        DB::table('templomok')->insert($data + ['id' => $id, 'nev' => 'Próba templom', 'ok' => 'i', 'lat' => 10.0, 'lon' => 10.0,
            'plebania' => '', 'leiras' => '', 'megjegyzes' => '', 'misemegj' => '', 'bucsu' => '', 'adminmegj' => '', 'log' => '']);
    }

    private function addMass(string $start, array $data = [], ?int $church = null): int {
        $start = self::DAY . 'T' . $start . ':00';
        $id = DB::table('cal_masses')->insertGetId($data + ['church_id' => $church ?? $this->church, 'title' => 'Szentmise',
            'types' => '[]', 'rite' => 'ROMAN_CATHOLIC', 'start_date' => $start, 'duration' => '{"hours":1}', 'lang' => 'hu',
            'comment' => '', 'rrule' => json_encode(['freq' => 'daily', 'count' => 1, 'dtstart' => $start])]);
        MassDateTable::refresh([$church ?? $this->church]);
        return $id;
    }

    /** @return string[] a kezdések sorban, óra:perc */
    private function times(callable $filter): array {
        $search = new MassSearch();
        $search->churchIds([$this->church, $this->church + 1]);
        $filter($search);
        $times = array_map(static fn($m) => substr($m->start_date, 11, 5), $search->getResults(0, 100));
        self::assertFalse($search->searchFailed);
        self::assertSame(count($times), $search->total);
        return $times;
    }

    public function testRulesOfTheFilters(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $this->addMass('08:00', ['lang' => 'sk,va', 'types' => '["GUITAR","FAMILY"]']);
        $this->addMass('09:00', ['title' => 'Tábori mise', 'comment' => 'Péter atya']);
        $this->addMass('10:00', ['title' => 'Képviselőtestületi ülés', 'types' => null]);
        $this->addMass('11:00', ['title' => 'Szentségimádás', 'rite' => 'GREEK_CATHOLIC']);

        $cases = [
            'mindkét vége beleszámít' => [['09:00', '10:00'], fn($s) => $s->timeRange(self::DAY . 'T09:00:00', self::DAY . 'T10:00:00')],
            'több nyelvű mise' => [['08:00'], fn($s) => $s->languages(['va', 'de'])],
            'nincs ilyen nyelvű mise a templomban' => [[], fn($s) => $s->notLanguages(['sk'])],
            'más nyelv nem zárja ki' => [['08:00', '09:00', '10:00', '11:00'], fn($s) => $s->notLanguages(['de'])],
            'típus' => [['08:00'], fn($s) => $s->ritesAndTypes(['should' => 'ROMAN_CATHOLIC'], ['ROMAN_CATHOLIC' => ['should' => 'FAMILY,SILENT']])],
            'típus kizárva' => [['09:00', '10:00'], fn($s) => $s->ritesAndTypes(['should' => 'ROMAN_CATHOLIC'], ['ROMAN_CATHOLIC' => ['must_not' => 'GUITAR']])],
            'rítus kizárva' => [['11:00'], fn($s) => $s->ritesAndTypes(['must_not' => 'ROMAN_CATHOLIC'], [])],
            'kategória egyedi címből' => [['08:00', '09:00'], fn($s) => $s->categories(['MASS'])],
            'ismeretlen kategória nem szűr' => [['08:00', '09:00', '10:00', '11:00'], fn($s) => $s->categories(['SZEMET'])],
            'a cím betűre pontos' => [[], fn($s) => $s->titles(['SZENTMISE', 'Szentsegimadas'])],
            'közelség' => [['08:00', '09:00', '10:00', '11:00'], fn($s) => $s->nearby(10.001, 10.0, 1.0)],
            'távol' => [[], fn($s) => $s->nearby(11.0, 10.0, 5.0)],
        ];
        foreach ($cases as $name => [$expected, $filter]) {
            self::assertSame($expected, $this->times($filter), $name);
        }

        DB::table('templomok')->where('id', $this->church)->update(['ok' => 'n']);
        self::assertSame([], $this->times(static fn() => null), 'rejtett templom');
    }

    /** #938: a szentségimádásnál az is találat, ami az időszak elején már folyik. Az Elasticsearch-ös szűrő párja. */
    public function testOngoingEventsAreFound(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $this->addMass('08:00', ['duration' => '{"hours":4}']);
        $this->addMass('09:00');
        $this->addMass('09:30', ['duration' => null]);
        $this->addMass('10:00');
        $this->addMass('10:45', ['duration' => null]);

        $range = fn(string $from, string $to) => fn($s) => $s->timeRangeOverlapping(self::DAY . "T$from:00", self::DAY . "T$to:00");
        self::assertSame(['08:00', '10:00'], $this->times($range('10:00', '10:30')), 'ami az elején ér véget, már nem folyik');
        self::assertSame(['08:00', '09:00', '09:30', '10:00'], $this->times($range('09:30', '10:00')), 'hossz nélkül a kezdés számít');
        self::assertSame(['08:00'], $this->times($range('11:00', '11:30')), 'a hossz nélküli nem folyik tovább');
        self::assertSame([], $this->times($range('12:00', '13:00')));
    }

    public function testEveryTypedWordMustMatchInTheChurchOrInTheMass(): void {
        DB::beginTransaction();
        $this->addChurch($this->church, ['nev' => 'Örvénykő templom', 'cim' => 'Kvarcfalva utca 3.']);
        $this->addChurch($this->church + 1, ['nev' => 'Bazaltsor templom']);
        $this->addMass('08:00');
        $this->addMass('09:00', ['title' => 'Gránitpart zsolozsma']);
        $this->addMass('10:00', ['comment' => 'Örvénykő kórusa'], $this->church + 1);
        NameIndex::refresh([$this->church, $this->church + 1]);

        $cases = [
            'örvénykő' => ['08:00', '09:00', '10:00'],
            'örvénykő gránitpart' => ['09:00'],
            'orvenyko kvarcfalva' => ['08:00', '09:00'],
            'zsoloz' => ['09:00'],
            'örvénykő bazaltsor' => ['10:00'],
            'kvarcfalva qqxyzqq' => ['08:00', '09:00'],
            'qqxyzqq' => [],
            str_repeat('qqxyzqq ', 20000) => [],
        ];
        foreach ($cases as $typed => $expected) {
            self::assertSame($expected, $this->times(fn($s) => $s->keyword($typed)), mb_substr($typed, 0, 40));
        }

        $notes = [];
        foreach (['örvénykő gránitpart', 'kvarcfalva qqxyzqq'] as $typed) {
            $search = new MassSearch();
            $search->keyword($typed);
            $notes[] = str_contains(implode(' ', $search->getFilters()), NameSearch::PARTIAL_NOTE);
        }
        self::assertSame([false, true], $notes, 'csak a részleges találatnál szólunk');
    }

    public function testNearbyOrder(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $this->addChurch($this->church + 1, ['lat' => 10.01]);
        $this->addMass('09:00');
        $this->addMass('08:00', [], $this->church + 1);

        self::assertSame(['09:00', '08:00'], $this->times(fn($s) => $s->nearby(10.0, 10.0, 5.0)), 'a közelebbi elöl');
        self::assertSame(['08:00', '09:00'], $this->times(fn($s) => $s->nearby(10.0, 10.0, 5.0, false)), 'a korábbi elöl');
    }

    public function testNextPageGivesEveryRowOnce(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        foreach (['08:00', '08:00', '08:00', '09:00', '10:00'] as $start) {
            $this->addMass($start);
        }
        $search = new MassSearch();
        $search->tids([$this->church]);
        $ids = [];
        while ($page = $search->nextPage(2)) {
            array_push($ids, ...array_column($page, 'mass_id'));
        }
        self::assertCount(5, $ids);
        self::assertCount(5, array_unique($ids));
    }

    public function testStaleChurchesAreRefreshed(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $mass = $this->addMass('08:00');
        DB::table('cal_masses')->where('id', $mass)->delete();

        MassDateTable::markAllStale();
        $marked = DB::table('cal_mass_dates_stale')->pluck('church_id')->all();
        self::assertContains($this->church, $marked, 'akinek csak régi sora maradt, az is kell');
        self::assertGreaterThanOrEqual(DB::table('cal_masses')->distinct()->count('church_id'), count($marked));

        DB::table('cal_mass_dates_stale')->where('church_id', '!=', $this->church)->delete();
        MassDateTable::refreshStale();
        self::assertSame(0, DB::table('cal_mass_dates_stale')->count());
        self::assertSame(0, DB::table('cal_mass_dates')->where('church_id', $this->church)->count());
    }

    /** A naptár egy POST hívása ebben a folyamatban, adminként. */
    private function post(string $class, array $path, array $input): void {
        $before = [$GLOBALS['user'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null];
        $GLOBALS['user'] = new User(DB::table('user')->where('jogok', 'LIKE', '%miserend%')->value('uid'));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        MockPhpInputStreamWrapper::mockPhpInput(json_encode($input));
        try {
            new $class($path);
        } finally {
            MockPhpInputStreamWrapper::restorePhpInput();
            [$GLOBALS['user'], $_SERVER['REQUEST_METHOD']] = $before;
        }
    }

    /** Egy új kiadás a miseidőpontok szabályát is módosíthatja, egy időszak pedig sok templomot érint. */
    public function testReleaseAndSeasonChangeRefreshEveryChurchWithTheNextCron(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $this->addMass('08:00');
        $changes = [
            'kiadás' => static function () {
                $_REQUEST['cron_init'] = 1;
                ob_start();
                new \Html\Cron();
                ob_end_clean();
            },
            'időszak' => fn() => $this->post(\Html\Ajax\Calendar\Periods::class, ['generate'], []),
        ];
        foreach ($changes as $name => $change) {
            DB::table('cal_mass_dates_stale')->delete();
            \Eloquent\Cron::init();
            DB::table('crons')->update(['deadline_at' => date('Y-m-d H:i:s', strtotime('+3 hours')), 'attempts' => 0]);
            $change();
            self::assertSame(['refreshStale'], \Eloquent\Cron::nextJobs()->pluck('function')->all(), $name);
            self::assertTrue(DB::table('cal_mass_dates_stale')->where('church_id', $this->church)->exists(), $name);
        }
    }

    public function testAcceptedSuggestionRefreshesBothChurches(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $this->addChurch($this->church + 1);
        $mass = $this->addMass('08:00');
        $now = date('Y-m-d H:i:s');
        $package = DB::table('cal_suggestion_packages')->insertGetId(['church_id' => $this->church, 'state' => 'PENDING',
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('cal_suggestions')->insert(['package_id' => $package, 'mass_id' => $mass, 'mass_state' => 'MODIFIED',
            'changes' => json_encode(['churchId' => $this->church + 1]), 'created_at' => $now, 'updated_at' => $now]);

        $this->post(\Html\Ajax\Calendar\Suggestions::class, ['accept', $package], ['state' => 'ACCEPTED']);

        self::assertSame([$this->church + 1], DB::table('cal_mass_dates')->where('mass_id', $mass)->pluck('church_id')->all());
    }

    /** Amíg a misekereső az Elasticsearch, senki nem nyúl a táblákhoz: lehet, hogy meg sincsenek. */
    public function testUnusedTablesAreNotTouched(): void {
        $_SERVER['MASS_SEARCH'] = 'elastic';
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        MassDateTable::refreshAfterSave([$this->church]);
        MassDateTable::markAllStale();
        foreach (\Eloquent\Cron::registry() as $job) {
            if ($job['class'] === '\MassDateTable') {
                (new MassDateTable())->{$job['function']}();
            }
        }
        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();
        self::assertSame([], $queries);
    }

    /** Az Elasticsearch sem lapoz ennél messzebb, és a túl nagy lap elfogyasztaná a memóriát. */
    public function testMoreThanTenThousandResultsAreRefused(): void {
        foreach ([[0, 10001, true], [9990, 11, true], [9990, 10, false]] as [$from, $size, $refused]) {
            $search = new MassSearch();
            $search->churchIds([$this->church]);
            $search->getResults($from, $size);
            self::assertSame($refused, $search->searchFailed, "$from, $size");
        }
    }

    public function testOneBrokenRuleDoesNotStopTheOtherChurches(): void {
        DB::beginTransaction();
        $this->addChurch($this->church);
        $this->addChurch($this->church + 1);
        $this->addMass('08:00');
        $this->addMass('09:00', [], $this->church + 1);
        DB::table('cal_masses')->where('church_id', $this->church)->update(['rrule' => json_encode(
            ['freq' => 'monthly', 'byweekday' => ['SU'], 'bysetpos' => -2, 'dtstart' => self::DAY . 'T08:00:00'])]);
        DB::table('cal_mass_dates')->where('church_id', $this->church + 1)->delete();
        DB::table('cal_mass_dates_stale')->delete();
        DB::table('cal_mass_dates_stale')->insert([
            ['church_id' => $this->church, 'marked_at' => '2026-01-01 00:00:00'],
            ['church_id' => $this->church + 1, 'marked_at' => '2026-01-01 00:00:01'],
        ]);

        MassDateTable::refreshStale();

        self::assertSame([$this->church], DB::table('cal_mass_dates_stale')->pluck('church_id')->all(), 'a hibás megjelölve marad');
        self::assertSame(['08:00', '09:00'], $this->times(static fn() => null), 'a hibásnak a régi sora marad, a másiké friss');
    }

    /**
     * A naptár mentése a saját címén: a következő keresés már az új állapotot látja. Ha a futó
     * oldal az Elasticsearch-ből keres, a tábla üres marad.
     */
    public function testSavedChangedAndDeletedMassIsInTheNextSearch(): void {
        $client = new CsrfFormClient();
        if (!$client->login('admin', 'miserend')) {
            $this->markTestSkipped('Nincs admin/miserend belépés ebben a környezetben.');
        }
        $this->addChurch($this->church);
        $save = function (array $masses, array $deleted = []) use ($client): array {
            $answer = $client->postJson('/ajax/calendar/masses/' . $this->church, ['masses' => $masses, 'deletedMasses' => $deleted]);
            self::assertStringContainsString(' 200 ', $client->utolsoStatusz, $answer);
            return json_decode($answer, true);
        };
        $mass = fn(string $time): array => ['churchId' => $this->church, 'periodId' => null, 'title' => 'Szentmise', 'types' => [],
            'rite' => 'ROMAN_CATHOLIC', 'lang' => 'hu', 'comment' => '', 'startDate' => self::DAY . "T$time:00", 'duration' => ['hours' => 1],
            'rrule' => ['freq' => 'daily', 'count' => 1, 'dtstart' => self::DAY . "T$time:00"]];

        $inUse = $this->settings['MASS_SEARCH'] === 'sql';
        $saved = $save([$mass('06:10')]);
        self::assertSame($inUse ? ['06:10'] : [], $this->times(static fn() => null));

        $id = $saved[0]['id'];
        $save([['id' => $id] + $mass('06:20')]);
        self::assertSame($inUse ? ['06:20'] : [], $this->times(static fn() => null));

        $save([], [$id]);
        self::assertSame([], $this->times(static fn() => null));
    }
}
