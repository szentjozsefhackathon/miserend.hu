<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A `cal_mass_dates` tábla: minden mise minden időpontja egy sor. A MassSearch ebből keres.
 * A sorok a MassDates-ből jönnek, tehát ez csak gyorsítótár: bármikor újraírható.
 */
class MassDateTable {

    /** A refreshStale() ennyi másodperc után abbahagyja, a többit a következő futás viszi. */
    private const STALE_SECONDS = 120;

    /**
     * Újraírja ezeknek a templomoknak a sorait: tavaly, idén, jövőre, ahogy az
     * ElasticsearchApi::updateMasses(). Templomonként egy tranzakció, közben a keresés a
     * régi sorokat látja.
     *
     * @param int[] $churchIds
     */
    public static function refresh(array $churchIds): void {
        foreach (array_unique(array_map('intval', $churchIds)) as $churchId) {
            DB::connection()->transaction(static fn() => self::refreshChurch($churchId), 3);
        }
    }

    private static function refreshChurch(int $churchId): void {
        // A zár után olvassuk a miséket: két egyszerre futó frissítésből a későbbi a friss adatot írja.
        DB::table('templomok')->where('id', $churchId)->lockForUpdate()->value('id');
        DB::table('cal_mass_dates_stale')->where('church_id', $churchId)->delete();

        $from = CarbonImmutable::now('Europe/Budapest')->startOfYear()->subYear();
        $rows = [];
        foreach (MassDates::forChurches([$churchId], $from, $from->addYears(3)) as $row) {
            // Egy kétszer eltárolt időszak ugyanazt az időpontot kétszer adja: egyszer kell.
            $rows[$row['mass_id'] . ' ' . $row['start_utc']] = $row;
        }

        DB::table('cal_mass_dates')->where('church_id', $churchId)->delete();
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('cal_mass_dates')->insert($chunk);
        }
    }

    /**
     * Miserend mentése után. A hiba nem állíthatja meg a mentést: naplózzuk, és a templom
     * jelölést kap, hogy a refreshStale() újra megpróbálja.
     *
     * @param int[] $churchIds
     */
    public static function refreshAfterSave(array $churchIds): void {
        if (!\MassSearch::enabled()) {
            return;
        }
        try {
            self::refresh($churchIds);
        } catch (\Throwable $e) {
            error_log('[MassDateTable] ' . implode(', ', $churchIds) . ': ' . $e->getMessage());
            self::markStale($churchIds);
        }
    }

    /** A napi munka. Ez hozza be az új évet is. */
    public static function cron(): void {
        if (\MassSearch::enabled()) {
            self::refreshAll();
        }
    }

    /** Minden templom. Átállás előtt a beállítástól függetlenül is futtatható. */
    public static function refreshAll(): void {
        self::refreshEach(self::allChurchIds());
    }

    /**
     * Az időszakok változása és egy új kiadás minden templomot érinthet. Itt csak megjelöljük
     * őket, a refreshStale() a következő cron-futással indul (minden templom egy perc körül).
     */
    public static function markAllStale(): void {
        if (!\MassSearch::enabled()) {
            return;
        }
        try {
            self::markStale(self::allChurchIds());
            \Eloquent\Cron::moveToFront([['\MassDateTable', 'refreshStale']]);
        } catch (\Throwable $e) {
            error_log('[MassDateTable] a jelölés nem sikerült: ' . $e->getMessage());
        }
    }

    /**
     * A megjelölt templomok frissítése, negyedóránkénti munkának. Hibát nem dob: attól a cron
     * egyre ritkábban indítaná, és egy rossz szabályú mise miatt mindenki várna. A hibás
     * templom megjelölve marad.
     */
    public static function refreshStale(): void {
        if (!\MassSearch::enabled()) {
            return;
        }
        $ids = DB::table('cal_mass_dates_stale')->orderBy('marked_at')->orderBy('church_id')->pluck('church_id')->all();
        try {
            self::refreshEach($ids, self::STALE_SECONDS);
        } catch (\RuntimeException $e) {
            error_log('[MassDateTable] ' . $e->getMessage());
        }
    }

    /** Akinek miséje van, és akinek még sora van, pedig a miséit már törölték. */
    private static function allChurchIds(): array {
        return DB::table('cal_masses')->select('church_id')
            ->union(DB::table('cal_mass_dates')->select('church_id'))
            ->orderBy('church_id')->pluck('church_id')->all();
    }

    private static function markStale(array $churchIds): void {
        try {
            $now = date('Y-m-d H:i:s');
            foreach (array_chunk($churchIds, 1000) as $chunk) {
                DB::table('cal_mass_dates_stale')->insertOrIgnore(
                    array_map(static fn($id) => ['church_id' => (int) $id, 'marked_at' => $now], $chunk)
                );
            }
        } catch (\Throwable $e) {
            error_log('[MassDateTable] ' . $e->getMessage());
        }
    }

    /** Egy hibás templom nem állítja meg a többit. A végén dobunk, hogy a /health is mutassa. */
    private static function refreshEach(array $churchIds, ?int $seconds = null): void {
        set_time_limit(3000);
        $start = time();
        $failed = [];
        foreach ($churchIds as $churchId) {
            if ($seconds !== null && time() - $start >= $seconds) {
                break;
            }
            try {
                self::refresh([$churchId]);
            } catch (\Throwable $e) {
                $failed[] = $churchId . ': ' . $e->getMessage();
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException(count($failed) . " templom miseidőpontjait nem sikerült frissíteni:\n"
                . implode("\n", array_slice($failed, 0, 20)));
        }
    }
}
