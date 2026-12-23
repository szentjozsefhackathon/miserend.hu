<?php

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;

/**
 * Templomkeresés az adatbázisból, Elasticsearch nélkül (NAME_SEARCH=sql). A beírt szöveget a
 * NameSearch keresi meg, a szűrők a `templomok`, a `cal_masses` és az `attributes` mostani
 * adatait nézik, ezért egy mentés rögtön látszik.
 *
 * A szűrők feliratát a szülő írja, itt csak az SQL-feltétel kerül mellé.
 */
class ChurchSearch extends Search {

    use SqlSearch;

    /** Az a név, amelyik a találati listában elöl áll, l. Eloquent\Church::getNamesAttribute(). */
    private const NAME_SQL = "COALESCE(name_hu.value, name.value, NULLIF(t.nev, ''), '(Név nélküli misézőhely)')";

    /** A templom (t) szűrői. */
    private Builder $rows;
    /** @var array<int, float> templom => pontszám, ha van beírt szöveg */
    private array $scores = [];

    public function __construct() {
        parent::__construct('churches');
        $this->rows = DB::table('templomok as t')->where('t.ok', 'i')->whereNull('t.deleted_at');
    }

    public static function enabled(): bool {
        return env('NAME_SEARCH', 'elastic') === 'sql';
    }

    // ---- szűrők ----

    function tids(array $tids) {
        parent::tids($tids);
        if ($tids !== []) {
            $this->rows->whereIntegerInRaw('t.id', $tids);
        }
    }

    function churchIds(array $ids): void {
        parent::churchIds($ids);
        $ids = array_filter(array_map('intval', $ids));
        if ($ids !== []) {
            $this->rows->whereIntegerInRaw('t.id', $ids);
        }
    }

    function withoutChurches(array $ids): void {
        parent::withoutChurches($ids);
        $this->rows->whereIntegerNotInRaw('t.id', array_filter(array_map('intval', $ids)));
    }

    function keyword($keyword, bool $typing = false) {
        if (empty($keyword)) return;
        try {
            ['churches' => $churches, 'partial' => $partial] = NameSearch::find($keyword, $typing);
        } catch (\Illuminate\Database\QueryException $e) {
            error_log('[ChurchSearch] ' . $e->getMessage());
            $this->searchFailed = true;
            return;
        }
        $this->filters[] = 'Kulcsszó: ' . htmlspecialchars($keyword) . ($partial ? NameSearch::PARTIAL_NOTE : '');
        $this->scores = $churches;
        $this->rows->whereIntegerInRaw('t.id', array_keys($churches));
    }

    function diocese(int $id): void {
        parent::diocese($id);
        $this->rows->where('t.egyhazmegye', $id);
    }

    function boundaries(array $boundaryIds) {
        parent::boundaries($boundaryIds);
        self::whereBoundaries($this->rows, 't.id', $boundaryIds);
    }

    function wheelchair(array $values): void {
        parent::wheelchair($values);
        self::whereWheelchair($this->rows, 't.id', $values);
    }

    function glutenFree(array $days): void {
        parent::glutenFree($days);
        self::whereGlutenFree($this->rows, 't.id', $days);
    }

    protected function churchHas(string $what, array $wanted, array $excluded): void {
        parent::churchHas($what, $wanted, $excluded);
        foreach ([[$wanted, false], [$excluded, true]] as [$values, $not]) {
            if ($values === []) {
                continue;
            }
            $churches = DB::table('cal_masses as m')->select('m.church_id');
            if ($what === 'nyelvek') {
                self::whereLanguage($churches, $values);
            } else {
                self::whereText($churches, 'm.rite', $values);
            }
            $this->rows->whereIn('t.id', $churches, 'and', $not);
        }
    }

    function nearLocation(float $lat, float $lon, float $km, string $label = ''): void {
        parent::nearLocation($lat, $lon, $km, $label);
        if ($km > 0) {
            // A 0,0 koordináta hiányzó adat, nem hely.
            $this->rows->whereIntegerInRaw('t.id', array_keys(self::churchesNear($lat, $lon, $km)))
                ->whereRaw('(t.lat <> 0 OR t.lon <> 0)');
        }
    }

    // ---- lekérdezés ----

    /** Pontszám, aztán név szerint. */
    function getResults($from = 0, $size = 10, $groupByChurch = false) {
        $this->total = 0;
        $this->searchFailed = $this->searchFailed || $from + $size > self::MAX_RESULTS;
        if ($this->searchFailed) {
            return [];
        }
        try {
            $this->total = (clone $this->rows)->count();
            $result = $this->total > $from ? $this->page($from, $size) : [];
        } catch (\Illuminate\Database\QueryException $e) {
            error_log('[ChurchSearch] ' . $e->getMessage());
            $this->total = 0;
            $this->searchFailed = true;
            return [];
        }
        $this->countHits = count($result);
        return $result;
    }

    /** Azok a mezők, amelyeket a keresők hívói használnak, ugyanazzal a névvel, mint az Elasticsearch-ből. */
    private function page(int $from, int $size): array {
        $rows = clone $this->rows;
        if ($this->scores !== []) {
            self::joinList($rows, 't.id', 'score', $this->scores);
            $rows->orderByDesc('score.value');
        }
        // A névsor betűre pontos, ahogy az Elasticsearch-ben: a templomok rendezése mindenhol ugyanaz.
        $ids = $rows
            ->leftJoin('attributes as name_hu', static fn($join) => $join->on('name_hu.church_id', '=', 't.id')->where('name_hu.key', 'name:hu'))
            ->leftJoin('attributes as name', static fn($join) => $join->on('name.church_id', '=', 't.id')->where('name.key', 'name'))
            ->orderByRaw('CONVERT(' . self::NAME_SQL . ' USING utf8mb4) COLLATE utf8mb4_nopad_bin')->orderBy('t.id')
            ->offset($from)->limit($size)->pluck('t.id')->all();

        $churches = \Eloquent\Church::with(['attributes', 'boundaries'])->whereIn('id', $ids)->get()->keyBy('id');
        $result = [];
        foreach ($ids as $id) {
            if (!isset($churches[$id])) {
                continue;
            }
            $names = $churches[$id]->names;
            $otherNames = $churches[$id]->alternative_names;
            $result[] = (object) [
                'id'                => (int) $id,
                'nev'               => $names[0],
                'names'             => $names,
                'ismertnev'         => $otherNames[0] ?? '',
                'alternative_names' => $otherNames,
                'varos'             => $churches[$id]->locationCityName(),
                'score'             => (float) ($this->scores[$id] ?? 0),
            ];
        }
        return $result;
    }
}
