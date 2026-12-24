<?php

namespace Html\Ajax\Calendar;

use Carbon\Carbon;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

/**
 * Egy templom miséinek időpontjai, ahogy a templomoldal listája, a kereső és az iCal is
 * számolja. A templomoldal naptára ezt mutatja, nem maga bontja ki a szabályokat.
 *
 * GET /ajax/calendar/occurrences/{templom}?from=2026-12-20&until=2027-01-24
 *
 * Az `until` napja már nincs benne. Válasz: {"mise azonosítója": ["2026-12-24T18:00", ...]},
 * falióra szerint, ahogy a mise `startDate`-je is.
 */
class Occurrences extends CalendarApi {

    /** A hónap nézet hat hetet mutat, a naptár pedig néhány hetet előre is elkér. */
    const MAX_DAYS = 92;

    public function __construct($path) {
        // #392: váratlan kivétel -> tiszta JSON hiba (nem HTML).
        try {
            $this->handle($path);
        } catch (\Throwable $e) {
            error_log('[calendar] ' . static::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->sendJsonError('Váratlan hiba a naptár-műveletben.', 500);
        }
    }

    private function handle($path): void {
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit();
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            $this->sendJsonError('Method not allowed', 405);
        }

        $church = ctype_digit((string) ($path[0] ?? '')) ? \Eloquent\Church::find((int) $path[0]) : null;
        // A nem nyilvános templom ugyanúgy „nincs ilyen", mint a nem létező.
        if (!$church || !$church->readAccess) {
            $this->sendJsonError('Nincs ilyen templom.', 404);
        }

        $from = self::day($_GET['from'] ?? null);
        $until = self::day($_GET['until'] ?? null);
        if (!$from || !$until || $until <= $from || $from->copy()->addDays(self::MAX_DAYS) < $until) {
            $this->sendJsonError('A from és az until ÉÉÉÉ-HH-NN alakú, legfeljebb ' . self::MAX_DAYS . ' nap.', 400);
        }

        $this->content = json_encode((object) self::starts($church, $from, $until));
    }

    /** Az első hetek, amelyeket a naptár a templom adataival együtt kap meg (l. Church). */
    public static function firstWeeks(\Eloquent\Church $church): array {
        $today = Carbon::now(Church::TIMEZONE)->startOfDay();
        [$from, $until] = [$today->copy()->subWeek(), $today->copy()->addWeeks(5)];
        return [
            'from'   => $from->toDateString(),
            'until'  => $until->toDateString(),
            'starts' => (object) self::starts($church, $from, $until),
        ];
    }

    /** @return array<int, string[]> mise azonosítója => kezdetek, az until napja nélkül */
    private static function starts(\Eloquent\Church $church, Carbon $from, Carbon $until): array {
        $starts = [];
        foreach (\WeekSchedule::occurrencesByDate($church, $from, (int) round($from->diffInDays($until))) as $date => $masses) {
            if ($date >= $until->toDateString()) {
                continue; // az until éjféle már a következő kérésé
            }
            foreach ($masses as $mass) {
                $starts[$mass['mise']][] = substr($mass['kezdet'], 0, 16);
            }
        }
        return $starts;
    }

    private static function day($value): ?Carbon {
        // A naptár a tavalyi év elejétől a jövő év végéig lapozható.
        $years = [(int) date('Y') - 2, (int) date('Y') + 3];
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $value, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || $m[1] < $years[0] || $m[1] > $years[1]) {
            return null;
        }
        return Carbon::parse($value, Church::TIMEZONE);
    }
}
