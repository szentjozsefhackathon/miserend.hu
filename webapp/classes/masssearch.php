<?php

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;

/**
 * Misekeresés a `cal_mass_dates` táblából, Elasticsearch nélkül (MASS_SEARCH=sql). A mise
 * többi adata a `cal_masses`-ból, a templomé a `templomok`-ból jön, ezért egy mentett mise
 * vagy egy elrejtett templom rögtön látszik.
 *
 * A szűrők feliratát a szülő írja, itt csak az SQL-feltétel kerül mellé.
 */
class MassSearch extends Search {

    use SqlSearch;

    /** Ennyi miséig a templomaikat is megadjuk a keresésnek. */
    private const FEW_MASSES = 999;

    /** Az időpont (d) és a templom (t) szűrői. A keyword() és a nearby() a `score` és a `near` listát köti hozzá. */
    private Builder $rows;
    /** A mise (m) szűrői: cím, nyelv, rítus, típus. */
    private Builder $masses;
    /** @var int[]|null a mise szűrőinek megfelelő misék templomai */
    private ?array $churchIds = null;
    private string $scoreSql = '0';
    private bool $distanceFirst = false;
    private bool $timeLimited = false;
    private ?object $lastRow = null;

    public function __construct() {
        parent::__construct('masses');
        $this->rows = self::visibleDates();
        $this->masses = DB::table('cal_masses as m');
    }

    public static function enabled(): bool {
        return env('MASS_SEARCH', 'elastic') === 'sql';
    }

    private static function visibleDates(): Builder {
        return DB::table('cal_mass_dates as d')
            ->join('templomok as t', 't.id', '=', 'd.church_id')
            ->where('t.ok', 'i')->whereNull('t.deleted_at');
    }

    // ---- szűrők ----

    function tids(array $tids) {
        parent::tids($tids);
        if ($tids !== []) {
            $this->rows->whereIn('d.church_id', array_map('intval', $tids));
        }
    }

    function churchIds(array $ids): void {
        parent::churchIds($ids);
        $ids = array_filter(array_map('intval', $ids));
        if ($ids !== []) {
            $this->rows->whereIn('d.church_id', $ids);
        }
    }

    protected function startBetween(string $fromUtc, string $toUtc): void {
        $this->rows->whereBetween('d.start_utc', [self::sqlTime($fromUtc), self::sqlTime($toUtc)]);
        $this->timeLimited = true;
    }

    /** Hossz nélkül a kezdés számít; ami épp az időszak elején ér véget, már nem találat. */
    protected function overlapping(Carbon $from, Carbon $to): void {
        $start = $from->format('Y-m-d H:i:s');
        $this->rows
            ->whereBetween('d.start_utc', [
                $from->copy()->subHours(self::FOLYO_ALKALOM_MAX_ORA)->format('Y-m-d H:i:s'),
                $to->format('Y-m-d H:i:s'),
            ])
            ->where(static function (Builder $q) use ($start) {
                $q->where('d.start_utc', '>=', $start)
                    ->orWhereRaw('d.start_utc + INTERVAL d.duration MINUTE > ?', [$start]);
            });
        $this->timeLimited = true;
    }

    function titles(array $titles): void {
        if ($titles !== []) {
            self::whereText($this->masses, 'm.title', $titles);
        }
    }

    function diocese(int $id): void {
        parent::diocese($id);
        $this->rows->where('t.egyhazmegye', $id);
    }

    function boundaries(array $boundaryIds) {
        parent::boundaries($boundaryIds);
        self::whereBoundaries($this->rows, 'd.church_id', $boundaryIds);
    }

    function languages(array $languageAbbrevs) {
        parent::languages($languageAbbrevs);
        self::whereLanguage($this->masses, $languageAbbrevs);
    }

    function notLanguages(array $languageAbbrevs): void {
        parent::notLanguages($languageAbbrevs);
        $churches = DB::table('cal_masses as m')->select('m.church_id');
        self::whereLanguage($churches, $languageAbbrevs);
        $this->rows->whereNotIn('d.church_id', $churches);
    }

    function wheelchair(array $values): void {
        parent::wheelchair($values);
        self::whereWheelchair($this->rows, 'd.church_id', $values);
    }

    function glutenFree(array $days): void {
        parent::glutenFree($days);
        self::whereGlutenFree($this->rows, 'd.church_id', $days);
    }

    protected function riteConditions(array $wanted, array $excluded): void {
        if ($excluded !== []) {
            self::whereText($this->masses, 'm.rite', $excluded, true);
        }
        if ($wanted === []) {
            return;
        }
        $this->masses->where(static function (Builder $any) use ($wanted) {
            foreach ($wanted as $rite => $types) {
                $any->orWhere(static function (Builder $q) use ($rite, $types) {
                    self::whereText($q, 'm.rite', [$rite]);
                    if ($types['should'] !== []) {
                        $q->whereRaw('JSON_OVERLAPS(m.types, ?)', [json_encode($types['should'])]);
                    }
                    if ($types['must_not'] !== []) {
                        $q->whereRaw('NOT COALESCE(JSON_OVERLAPS(m.types, ?), 0)', [json_encode($types['must_not'])]);
                    }
                });
            }
        });
    }

    function categories(array $categories): void {
        parent::categories($categories);
        $definitions = new \MassDefinitions();
        $categories = array_intersect($categories, array_column($definitions->categories(), 'key'));
        if ($categories !== []) {
            $listed = $definitions->titleFiltersByCategories($categories);
            self::whereText($this->masses, 'm.title', self::distinctValues('title',
                static fn($title) => in_array($title, $listed, true)
                    || in_array($definitions->categoryForTitle($title), $categories, true)));
        }
    }

    /**
     * Minden beírt szónak meg kell lennie: a templomnál (l. NameSearch) vagy a mise címében,
     * megjegyzésében. Így a „Szeged rorate" a szegedi rorate miséket adja. Ha nincs ilyen mise,
     * akkor a templomok szerinti részleges találatok. A nevek mindig a NameIndex tábláiból
     * jönnek, a NAME_SEARCH beállítástól függetlenül.
     */
    function keyword($keyword, bool $typing = false) {
        if (empty($keyword)) return;

        try {
            ['churches' => $churches, 'words' => $byWord, 'partial' => $partial] = NameSearch::find($keyword, $typing);
            $withAllWords = DB::table('cal_masses as m');
            foreach ($byWord as $word => $churchIds) {
                $word = (string) $word;
                $titles = self::titlesWithWord($word, count($byWord) === 1);
                $massIds = self::massIdsByComment($word);
                $withAllWords->where(static function (Builder $any) use ($churchIds, $titles, $massIds) {
                    $any->whereIntegerInRaw('m.church_id', $churchIds)->orWhereIntegerInRaw('m.id', $massIds);
                    if ($titles !== []) {
                        $any->orWhere(static fn(Builder $q) => self::whereText($q, 'm.title', $titles));
                    }
                });
            }
            $complete = $byWord !== [] && $withAllWords->exists();
            if ($complete) {
                $this->masses->addNestedWhereQuery($withAllWords);
            } else {
                $this->masses->whereIntegerInRaw('m.church_id', array_keys($churches));
            }
        } catch (\Illuminate\Database\QueryException $e) {
            error_log('[MassSearch] ' . $e->getMessage());
            $this->searchFailed = true;
            return;
        }

        $this->filters[] = 'Kulcsszó: ' . htmlspecialchars($keyword) . ($partial && !$complete ? NameSearch::PARTIAL_NOTE : '');

        // A pontszám csak az azonos időpontú misék sorrendjéhez kell.
        if ($churches !== []) {
            self::joinList($this->rows, 'd.church_id', 'score', $churches, true);
            $this->scoreSql = 'COALESCE(score.value, 0)';
        }
    }

    function nearby(float $latitude, float $longitude, float $radiusKm, bool $sortByDistance = true): void {
        parent::nearby($latitude, $longitude, $radiusKm, $sortByDistance);
        $this->distanceFirst = $sortByDistance;
        $near = self::churchesNear($latitude, $longitude, $radiusKm);
        self::joinList($this->rows, 'd.church_id', 'near', $near);
        $this->rows->whereIntegerInRaw('d.church_id', array_keys($near));
    }

    // ---- lekérdezés ----

    function getResults($from = 0, $size = 10, $groupByChurch = false) {
        $this->total = 0;
        $this->searchFailed = $this->searchFailed || $from + $size > self::MAX_RESULTS;
        if ($this->searchFailed) {
            return [];
        }
        try {
            $this->applyMassFilters();
            $page = $this->ordered();
            if (!$this->timeLimited && !$this->distanceFirst) {
                // Időszak nélkül minden évet rendezni kellene: a lap utolsó kezdése a felső határ.
                $last = $this->matching()->orderBy('d.start_utc')->offset($from + $size - 1)->limit(1)->value('d.start_utc');
                $page->when($last, static fn(Builder $q) => $q->where('d.start_utc', '<=', $last));
            }
            $rows = $page->offset($from)->limit($size)->get()->all();
            // Ha a lap nem telt meg, a végén járunk, nem kell még egyszer számolni.
            $atEnd = count($rows) < $size && ($rows !== [] || $from == 0);
            $this->total = $atEnd ? $from + count($rows) : $this->countRows();
        } catch (\Illuminate\Database\QueryException $e) {
            error_log('[MassSearch] ' . $e->getMessage());
            $this->searchFailed = true;
            return [];
        }
        $this->countHits = count($rows);
        return $this->prepareRows($rows, $groupByChurch);
    }

    /** A következő adag az utolsó sor kulcsa után indul, így a sokadik adag is ugyanolyan gyors. */
    function nextPage(int $size): array {
        if ($this->lastRow === null) {
            $this->applyMassFilters();
        }
        $rows = $this->matching(true);
        if ($this->lastRow === null) {
            $this->total = $this->countRows();
        } else {
            $last = $this->lastRow;
            $rows->where('d.start_utc', '>=', $last->start_utc)->whereRaw(
                '(d.start_utc, d.church_id, d.mass_id) > (?, ?, ?)',
                [$last->start_utc, $last->church_id, $last->mass_id]
            );
        }
        $rows = self::withColumns($rows)->orderBy('d.start_utc')->orderBy('d.church_id')->orderBy('d.mass_id')
            ->limit($size)->get()->all();
        $this->countHits = count($rows);
        $this->lastRow = end($rows) ?: $this->lastRow;
        return $this->prepareRows($rows, false);
    }

    /** A mise szűrői az időpontokra: néhány tízezer mise van, az azonosítóik listája gyorsabb, mint soronként összekötni. */
    private function applyMassFilters(): void {
        if ($this->masses->wheres === []) {
            return;
        }
        $masses = $this->masses->pluck('m.church_id', 'm.id')->all();
        $this->churchIds = array_unique($masses);
        $this->rows->whereIntegerInRaw('d.mass_id', array_keys($masses));
        if (count($masses) <= self::FEW_MASSES) {
            // Kevés templomnál azok sorai felől indul az adatbázis, nem az időpontok felől.
            $this->rows->whereIntegerInRaw('d.church_id', $this->churchIds);
        }
        $this->masses = DB::table('cal_masses as m');
    }

    private function matching(bool $withMass = false): Builder {
        $rows = clone $this->rows;
        return $withMass ? $rows->join('cal_masses as m', 'm.id', '=', 'd.mass_id') : $rows;
    }

    private function countRows(): int {
        if ($this->timeLimited) {
            return $this->matching()->count();
        }
        // Egymillió sort nem kötünk össze egyenként a misékkel: előbb misénként számolunk.
        $perMass = DB::table('cal_mass_dates')->selectRaw('church_id, mass_id, COUNT(*) AS n')->groupBy('church_id', 'mass_id');
        if ($this->churchIds !== null) {
            $perMass->whereIntegerInRaw('church_id', $this->churchIds);
        }
        return (int) $this->matching()->fromSub($perMass, 'd')->sum('d.n');
    }

    private function ordered(): Builder {
        $near = $this->distanceSortIndex !== null;
        $rows = self::withColumns($this->matching(true))->selectRaw($this->scoreSql . ' AS score');
        if ($near) {
            $rows->addSelect('near.value as distance_km');
        }
        if ($near && $this->distanceFirst) {
            $rows->orderBy('near.value');
        }
        $rows->orderBy('d.start_utc');
        if ($near && !$this->distanceFirst) {
            $rows->orderBy('near.value');
        }
        return $rows->orderByDesc('score')->orderBy('d.church_id')->orderBy('d.mass_id');
    }

    private static function withColumns(Builder $rows): Builder {
        return $rows->select('d.church_id', 'd.mass_id', 'd.start_utc', 'd.duration',
            'm.title', 'm.types', 'm.rite', 'm.lang', 'm.comment');
    }

    /** Ugyanazok a mezők, mint az Elasticsearch-ből (l. Search::prepareMassesResults()). */
    private function prepareRows(array $rows, bool $groupByChurch): array {
        $definitions = new \MassDefinitions();
        $category = [];
        $result = [];
        foreach ($rows as $row) {
            $start = Carbon::parse($row->start_utc, 'UTC')->setTimezone($this->timezone);
            $mass = (object) [
                'church_id'        => (int) $row->church_id,
                'mass_id'          => (int) $row->mass_id,
                'start_date'       => $start->format('c'),
                'start_minutes'    => $start->hour * 60 + $start->minute,
                'title'            => $row->title,
                'types'            => json_decode((string) $row->types),
                'rite'             => $row->rite,
                'duration_minutes' => (int) $row->duration,
                'lang'             => \Eloquent\CalMass::splitLanguages($row->lang),
                'comment'          => $row->comment,
                'score'            => (float) ($row->score ?? 0),
            ];
            $category[$row->title] ??= $definitions->categoryForTitle($row->title) ?? '';
            if ($category[$row->title] !== '') {
                $mass->category = $category[$row->title];
            }
            if (isset($row->distance_km)) {
                $mass->distance_km = round((float) $row->distance_km, 2);
            }

            if ($groupByChurch) {
                $result[$mass->church_id][] = $mass;
            } else {
                $result[] = $mass;
            }
        }
        return $result;
    }

    // ---- a hétvégi misék és a /health lekérdezése ----

    /** Az ElasticsearchApi::massesByChurch() párja. */
    public static function massesByChurch(array $churchIds, string $fromUtc, string $toUtc, array $titles = [], int $perChurch = 8): array {
        $rows = self::visibleDates()->join('cal_masses as m', 'm.id', '=', 'd.mass_id')
            ->whereIntegerInRaw('d.church_id', $churchIds)
            ->whereBetween('d.start_utc', [self::sqlTime($fromUtc), self::sqlTime($toUtc)]);
        if ($titles !== []) {
            self::whereText($rows, 'm.title', $titles);
        }

        $byChurch = [];
        foreach ($rows->orderBy('d.start_utc')->orderBy('d.mass_id')->get(['d.church_id', 'd.start_utc', 'm.title']) as $row) {
            if (count($byChurch[$row->church_id] ?? []) < $perChurch) {
                $byChurch[$row->church_id][] = ['start_date' => $row->start_utc . 'Z', 'title' => $row->title];
            }
        }
        return $byChurch;
    }

    /** Az ElasticsearchApi::churchIdsWithMassesInPeriod() párja. Mindkét nap beleszámít. */
    public static function churchIdsWithMassesInPeriod(string $startDate, string $endDate): array {
        return DB::table('cal_mass_dates')
            ->whereBetween('start_utc', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->distinct()->pluck('church_id')->all();
    }

    // ---- segédek ----

    /**
     * A `cal_masses` egy oszlopának azok a különböző értékei, amelyekre a feltétel igaz.
     * Kevés van belőlük, így a szabály maradhat a PHP-ban.
     */
    private static function distinctValues(string $column, callable $matches): array {
        return DB::table('cal_masses')->selectRaw("DISTINCT $column COLLATE utf8mb4_nopad_bin AS value")
            ->pluck('value')->filter($matches)->values()->all();
    }

    /** @return string[] a címek, amelyekben ott van a szó, vagy ha $part, egy szó részeként */
    private static function titlesWithWord(string $word, bool $part): array {
        return self::distinctValues('title', static fn($title) => array_filter(NameIndex::words((string) $title),
            static fn($known) => $known === $word || ($part && str_contains($known, $word))));
    }

    /** @return int[] misék, amelyeknek a megjegyzésében ott van a szó */
    private static function massIdsByComment(string $word): array {
        // Az SQL csak előszűr (ékezet nélkül), a szóhatárt a PHP nézi.
        return DB::table('cal_masses')->whereRaw('comment COLLATE utf8mb4_unicode_ci LIKE ?', ["%$word%"])
            ->pluck('comment', 'id')
            ->filter(static fn($comment) => in_array($word, NameIndex::words($comment), true))->keys()->all();
    }

    private static function sqlTime(string $iso): string {
        return strtr($iso, ['T' => ' ', 'Z' => '']);
    }
}
