<?php

use Illuminate\Database\Capsule\Manager as DB;

/**
 * „Jók az időpontok" és „Nem jók": a látogatók egykattintásos jelzése a templomoldalon.
 *
 * Templomonként két dátum: mikor jelezte valaki utoljára, hogy jók, és mikor, hogy nem jók az
 * időpontok. A látogatóról semmit sem tárolunk, sütit sem kap. Aki többször jelez, ugyanazt a
 * dátumot írja felül. A szerkesztők ellenőrzésétől független: a `frissites` dátumhoz nem nyúl.
 */
class VisitorConfirmation {

    public const GOOD = 'good';
    public const WRONG = 'wrong';

    /** Ennyi templomról fogadunk jelzést egy nap, hogy egy program ne írhassa tele az oldalt. */
    public const DAILY_LIMIT = 500;

    /**
     * Ennyi napig látszik a „nem jók" figyelmeztetés. Egy téves vagy rosszindulatú kattintás
     * különben egy ritkán gondozott templomnál évekig kint maradna.
     */
    public const WRONG_DAYS = 60;

    /**
     * Csak az utolsó változás UTÁNI jelzés számít: az aznapiról nem tudni, a régi vagy az új
     * időpontokra vonatkozik-e. A mise törlése a `frissites`-ben látszik, a naptárimport a misék
     * `updated_at`-jében. Aznap ezért gomb sincs.
     *
     * Az importált miséket a napi import mindig újraírja, és a plébánia naptára a forrásuk:
     * ott nincs gomb.
     *
     * @return ?array{changed:string, imported:bool, good:string, wrong:string} null, ha a tábla még nincs meg
     */
    public static function forChurch(\Eloquent\Church $church): ?array {
        $updated = substr((string) $church->frissites, 0, 10) ?: '0000-00-00';
        try {
            $row = DB::selectOne(
                'SELECT m.changed, m.imported, c.good_on, c.wrong_on
                 FROM (SELECT GREATEST(COALESCE(MAX(updated_at), ?), ?) AS changed, COUNT(external_calendar_id) AS imported
                       FROM cal_masses WHERE church_id = ?) m
                 LEFT JOIN visitor_confirmations c ON c.church_id = ?',
                [$updated, $updated, $church->id, $church->id]
            );
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '42S02') {
                return null;
            }
            throw $e;
        }
        $line = fn(?string $day, string $answer): string => !$row->imported && $day > $row->changed
            ? "Egy látogató szerint $answer az időpontok (" . self::date($day) . ').' : '';

        return [
            'changed' => $row->changed,
            'imported' => (bool) $row->imported,
            'good' => $line($row->good_on, 'jók'),
            'wrong' => $row->wrong_on >= date('Y-m-d', strtotime('-' . self::WRONG_DAYS . ' days'))
                ? $line($row->wrong_on, 'nem jók') : '',
        ];
    }

    /** @return bool false, ha a napi korlát miatt nem jegyeztük meg */
    public static function add(int $churchId, string $answer): bool {
        $today = date('Y-m-d');
        $count = DB::table('visitor_confirmations')->where('good_on', $today)->orWhere('wrong_on', $today)->count();
        if ($count >= self::DAILY_LIMIT) {
            return false;
        }
        $column = $answer === self::WRONG ? 'wrong_on' : 'good_on';
        DB::table('visitor_confirmations')->upsert([['church_id' => $churchId, $column => $today]], ['church_id'], [$column]);
        return true;
    }

    /** Ahol a látogató utánanézhet: a plébánia honlapja, ha nincs, a Facebook-oldala. Csak http(s) cím lehet link. */
    public static function parishPage(iterable $links): ?string {
        $facebook = null;
        foreach ($links as $link) {
            $href = trim((string) $link['href']);
            $host = preg_match('~^https?://~i', $href) ? strtolower((string) parse_url($href, PHP_URL_HOST)) : '';
            if ($host === '' || preg_match('~(^|\.)(youtube\.com|youtu\.be)$~', $host)) {
                continue;
            }
            if (!preg_match('~(^|\.)facebook\.com$~', $host)) {
                return $href;
            }
            $facebook ??= $href;
        }
        return $facebook;
    }

    /** Például „2026. december 23.". */
    private static function date(string $day): string {
        [$year, $month, $date] = array_map('intval', explode('-', $day));
        return "$year. " . \WeekSchedule::HONAPOK[$month] . " $date.";
    }
}
