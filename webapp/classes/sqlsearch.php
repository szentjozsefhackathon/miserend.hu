<?php

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;

/**
 * Az adatbázisból dolgozó keresők közös SQL-feltételei. A $church mindenhol a templom
 * azonosítójának oszlopa abban a lekérdezésben, amelyhez a feltétel kerül.
 */
trait SqlSearch {

    private const EARTH_RADIUS_KM = 6371.0088;

    /** Ennél messzebb nem lapozunk, ahogy az Elasticsearch sem (max_result_window): a hívónak ez is kereső-hiba. */
    private const MAX_RESULTS = 10000;

    /** Az azonosító => érték lista táblaként, hogy szűrni és rendezni is lehessen vele. */
    protected static function joinList(Builder $rows, string $church, string $name, array $values, bool $optional = false): void {
        // A 0. sor adja az oszlopneveket, és üres listánál is érvényes marad a lekérdezés.
        $sql = 'SELECT 0 AS id, 0e0 AS value';
        if ($values !== []) {
            $sql .= ' UNION ALL VALUES ' . implode(',', array_map(
                static fn($id, $value) => sprintf('(%d,%.9e)', $id, $value), array_keys($values), $values));
        }
        $rows->joinSub($sql, $name, $name . '.id', '=', $church, $optional ? 'left' : 'inner');
    }

    protected static function whereBoundaries(Builder $rows, string $church, array $boundaryIds): void {
        if ($boundaryIds !== []) {
            // Kész listával (nem alkérdéssel) a templomok felől indul az adatbázis.
            $rows->whereIntegerInRaw($church, DB::table('lookup_boundary_church')
                ->whereIn('boundary_id', array_map('intval', $boundaryIds))->distinct()->pluck('church_id')->all());
        }
    }

    protected static function whereWheelchair(Builder $rows, string $church, array $values): void {
        $values = array_intersect($values, self::WHEELCHAIR_VALUES);
        if ($values !== []) {
            self::whereAttribute($rows, $church, 'wheelchair', $values);
        }
    }

    protected static function whereGlutenFree(Builder $rows, string $church, array $days): void {
        foreach (['holidays' => \GlutenFreeCommunion::HOLIDAYS_KEY, 'weekdays' => \GlutenFreeCommunion::WEEKDAYS_KEY] as $day => $key) {
            if (in_array($day, $days, true)) {
                self::whereAttribute($rows, $church, $key, self::GLUTEN_FREE_POSSIBLE);
            }
        }
    }

    private static function whereAttribute(Builder $rows, string $church, string $key, array $values): void {
        $rows->whereIn($church, DB::table('attributes')->select('church_id')
            ->where('key', $key)->whereIn('value', $values));
    }

    /** @return array<int, float> a körön belüli templomok => távolság km-ben. Előbb egy doboz, aztán a pontos távolság. */
    protected static function churchesNear(float $latitude, float $longitude, float $radiusKm): array {
        $angle = $radiusKm / self::EARTH_RADIUS_KM;
        $dLat = rad2deg($angle) + 0.001;
        // Ha a sarkpont is a körben van, minden hosszúság számít.
        $dLon = abs($latitude) + $dLat >= 90 ? 360
            : rad2deg(asin(min(1, sin($angle) / max(cos(deg2rad($latitude)), 1e-9)))) + 0.001;
        $near = [];
        foreach (DB::table('templomok')->where('ok', 'i')
            ->whereBetween('lat', [$latitude - $dLat, $latitude + $dLat])
            ->whereBetween('lon', [$longitude - $dLon, $longitude + $dLon])
            ->get(['id', 'lat', 'lon']) as $church) {
            $km = self::distanceKm($latitude, $longitude, (float) $church->lat, (float) $church->lon);
            if ($km <= $radiusKm) {
                $near[$church->id] = $km;
            }
        }
        return $near;
    }

    /** Betűre pontos egyezés: az oszlopok rendezése szerint az „é” és az „e” egyforma lenne. */
    protected static function whereText(Builder $query, string $column, array $values, bool $not = false): void {
        if ($values === []) {
            $query->whereRaw($not ? '1' : '0');
            return;
        }
        $marks = implode(',', array_fill(0, count($values), '?'));
        $query->whereRaw("$column COLLATE utf8mb4_nopad_bin " . ($not ? 'NOT ' : '') . "IN ($marks)",
            array_map('strval', array_values($values)));
    }

    /** A `lang` vesszős lista is lehet („sk,va”), l. CalMass::splitLanguages(). */
    protected static function whereLanguage(Builder $query, array $languages): void {
        $query->where(static function (Builder $any) use ($languages) {
            foreach ($languages as $language) {
                $any->orWhereRaw("FIND_IN_SET(?, REPLACE(m.lang, ' ', ''))", [$language]);
            }
        });
    }

    private static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
        return 2 * self::EARTH_RADIUS_KM * asin(sqrt($a));
    }
}
