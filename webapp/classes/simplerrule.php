<?php

use Carbon\Carbon;
use Carbon\CarbonInterface;

class SimpleRRule
{
    private $start;
    private $until;
    private $count;
    private $freq;
    private $interval;
    private $byMonth;
    private $byMonthDay;
    private $byWeekday;
    private $bySetpos;
    private $byWeekNo;
    private $exDate;
    private $debugCallback;
    private $timezone;


    public function __construct(array $rrule, ?callable $debugCallback = null, string $timezone = 'Europe/Budapest')
    {
        $this->timezone   = $timezone;
        $this->start      = $this->inNamedZoneIfSameOffset(Carbon::parse($rrule['dtstart'], $this->timezone));
        $this->until      = !empty($rrule['until']) ? Carbon::parse($rrule['until'], $this->timezone) : null;
        $this->count      = $rrule['count'] ?? null;
        $this->freq       = strtoupper($rrule['freq'] ?? 'DAILY');
        $this->interval   = $rrule['interval'] ?? 1;
        $this->byMonth    = $this->normalizeIntList($rrule['bymonth'] ?? []);
        $this->byMonthDay = $this->normalizeIntList($rrule['bymonthday'] ?? []);
        $this->byWeekday  = $this->normalizeByWeekday($rrule['byweekday'] ?? []);
        $this->bySetpos   = $rrule['bysetpos'] ?? null;
        $this->byWeekNo   = $rrule['byweekno'] ?? [];
        $this->exDate     = $rrule['exdate'] ?? [];
        $this->debugCallback = $debugCallback;
    }

    /**
     * #832: egy JELLEMZŐ kezdet — a szabályból, előfordulás-generálás nélkül.
     *
     * Ahol csak azt kell tudni, MELYIK NAPON és hánykor van a mise (mise-lista,
     * rendezés, külső export), ott a teljes sorozat legenerálása nem csak fölösleges,
     * hanem félrevezető is: a `getOccurrences()` a szabály saját tartományában keres,
     * és ha az szűk, ÜRESET ad. Élesben mérve 4000 ismétlődő miséből 6 ilyen — az
     * `Api\ServiceTimes` náluk szó szerint „(ERROR/BUG no start_date)"-et írt ki.
     * A `Church::getMassRRulesByPeriodAttribute()`-ban ott is állt rá a jelzés:
     * „Itt ez hiba, mert nem egy konkrét legenerált Periodban nézünk szét".
     *
     * A `dtstart` adja az időt, a `byweekday` a napot: a `dtstart`-tól előrelépünk az
     * első olyan napra, amit a szabály megenged. `byweekday` nélkül maga a `dtstart`.
     * A `bysetpos` (pl. „minden hónap 4. vasárnapja") itt szándékosan nem számít — a
     * kérdés a NAP, nem a konkrét dátum, és a negyedik vasárnap is vasárnap.
     */
    public function representativeStart(): \Carbon\Carbon
    {
        $kezdet = $this->start->copy();
        if (empty($this->byWeekday)) {
            return $kezdet;
        }

        for ($lepes = 0; $lepes < 7; $lepes++) {
            // A Carbon vasárnapra 0-t ad, a szabály viszont ISO-t használ (hétfő = 1).
            $isoNap = $kezdet->dayOfWeek === 0 ? 7 : $kezdet->dayOfWeek;
            if (in_array($isoNap, $this->byWeekday)) {
                return $kezdet;
            }
            $kezdet->addDay();
        }

        // Ismeretlen nap-jelölésnél (a normalizálás átengedi) maradjon a dtstart.
        return $this->start->copy();
    }

    private function logDebug(string $msg, array $ctx = []): void
    {
        if ($this->debugCallback) {
            call_user_func($this->debugCallback, $msg, $ctx);
        }
    }

    /**
     * #765: a `byweekday` STRINGKÉNT is érkezhet, nem csak tömbként.
     *
     * A külső naptár importálója a `BYDAY=2SU` alakot (minden hónap 2. vasárnapja)
     * egyetlen stringgel adta vissza, míg a `BYDAY=SU,MO` alakot tömbbel — a típus-
     * kikötés miatt az előbbi TypeError-ral megölte az egész import futását.
     *
     * Az importálót külön javítom, de itt is elfogadjuk: az adatbázisban MÁR ott vannak
     * a korábbi futások stringes sorai, és azok különben minden generáláskor újra
     * elhasalnának.
     *
     * @param array|string|null $days
     */
    private function normalizeByWeekday($days): array
    {
        if ($days === null || $days === '') {
            return [];
        }
        if (!is_array($days)) {
            $days = [$days];
        }

        $map = [
            'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4,
            'FR' => 5, 'SA' => 6, 'SU' => 7,
        ];

        $out = [];
        foreach ($days as $d) {
            if ($d === null || $d === '') {
                continue;
            }
            $out[] = $map[strtoupper((string) $d)] ?? $d;
        }
        // #950: a BYDAY halmaz. A naptár néha kétszer menti ugyanazt a napot
        // (`['WE', 'WE']`), és a szerver ilyenkor minden alkalmat kétszer adott ki.
        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * #950: a dtstart a beállított zónában, ha az eltolása azzal egyezik.
     *
     * A generált időszak-példányok dtstart-ja rögzített eltolással érkezik
     * (`2027-03-25T08:00:00+01:00`). Az első hét vagy hónap alkalmai ebből készülnek,
     * tehát az óraátállításon túliak egy órával elcsúsztak: 2027 húsvétvasárnapja
     * épp az átállítás napja, és minden húsvéti mise egy órával később látszott.
     *
     * A budapesti templomoknál az eltolás mindig a zónáé, ott névvel adott zónában
     * számolunk tovább. Ha eltér (más zónájú templom), marad a régi viselkedés.
     */
    private function inNamedZoneIfSameOffset(Carbon $time): Carbon
    {
        $named = $time->copy()->setTimezone($this->timezone);
        return $named->getOffset() === $time->getOffset() ? $named : $time;
    }

    /**
     * #950: a `bymonth` és a `bymonthday` SKALÁRKÉNT is érkezhet.
     *
     * A naptár karácsonyi szabálya `bymonth: 12`-t ment (számot), a `bymonthday`-t
     * viszont tömbként. A tömböt váró kód a skalárt vagy nem vette észre, vagy a
     * `foreach` elhasalt rajta.
     *
     * @param mixed $values
     * @return int[]
     */
    private function normalizeIntList($values): array
    {
        if ($values === null || $values === '') {
            return [];
        }
        if (!is_array($values)) {
            $values = [$values];
        }

        $out = [];
        foreach ($values as $v) {
            if (is_numeric($v)) {
                $out[] = (int) $v;
            }
        }
        return $out;
    }

    /**
     * #950: a BYDAY nélküli havi szabály napjai az adott hónapban.
     *
     * A BYMONTHDAY sorolja fel őket; ha üres, a dtstart napja számít (RFC 5545). A
     * negatív érték a hónap végéről számol (-1 = utolsó nap). A hónapban nem létező
     * napot (február 30.) kihagyjuk, nem csordítjuk át a következő hónapra — a
     * naptár rrule.js-e is így tesz.
     *
     * @return int[] növekvő sorrendben, ismétlés nélkül
     */
    private function daysOfMonth(int $year, int $month): array
    {
        $daysInMonth = Carbon::create($year, $month, 1, 0, 0, 0, $this->timezone)->daysInMonth;
        $days = [];
        foreach (!empty($this->byMonthDay) ? $this->byMonthDay : [(int) $this->start->day] as $day) {
            if ($day < 0) {
                $day = $daysInMonth + $day + 1;
            }
            if ($day >= 1 && $day <= $daysInMonth) {
                $days[$day] = $day;
            }
        }
        ksort($days);
        return array_values($days);
    }

    /**
     * #950: a következő havi lépés kezdete.
     *
     * A hónap ELEJÉRŐL lépünk, és a falióra szerinti évből-hónapból. A régi
     * `addMonths()->startOfMonth()` két ponton csúszott:
     *  - a 29–31-éről induló szabály átcsordult: aug. 31. + 1 hónap a Carbonnál
     *    okt. 1., és a szeptember kimaradt;
     *  - a dtstart rögzített eltolású (+02:00), a hónap eleje viszont már téli időre
     *    esik: nov. 1. 00:00+02:00 Budapesten okt. 31. 23:00, tehát az október
     *    még egyszer sorra került, a november pedig kimaradt.
     */
    private function nextMonthStart(Carbon $current): Carbon
    {
        return Carbon::create($current->year, $current->month, 1, 0, 0, 0, $this->timezone)
            ->addMonths($this->interval);
    }

    public function getOccurrences(): array
    {
        $occurrences = [];
        $current = clone $this->start;
        $generated = 0;

        $weekdayMap = [
            1 => CarbonInterface::MONDAY,
            2 => CarbonInterface::TUESDAY,
            3 => CarbonInterface::WEDNESDAY,
            4 => CarbonInterface::THURSDAY,
            5 => CarbonInterface::FRIDAY,
            6 => CarbonInterface::SATURDAY,
            7 => CarbonInterface::SUNDAY,
        ];

        $this->logDebug("getOccurrences indul", [
            'start'     => $this->start->toIso8601String(),
            'until'     => $this->until?->toIso8601String(),
            'freq'      => $this->freq,
            'count'     => $this->count,
            'interval'  => $this->interval,
            'byMonth'   => $this->byMonth,
            'byMonthDay'=> $this->byMonthDay,
            'byWeekday' => $this->byWeekday,
            'bySetpos'  => $this->bySetpos,
        ]);

        $maxIterationsPerFreq = [
            'DAILY' => 100000,
            'WEEKLY' => 10000,
            'MONTHLY' => 2000,
            'YEARLY' => 3  // Limit to 3 iterations to support count up to 3
        ];
        $iterations = 0;
        $maxIterations = $maxIterationsPerFreq[$this->freq] ?? 10000;
        // Egyszer olvassuk ki: a Carbon minden tulajdonságot függvényhívással ad.
        [$hour, $minute, $second] = [$this->start->hour, $this->start->minute, $this->start->second];
        $inOwnZone = $this->start->getTimezone()->getName() === $this->timezone;
        
        while (true) {
            // Check if we should stop
            if ($this->count !== null && $generated >= $this->count) {
                break;
            }
            if ($this->until && $current > $this->until) {
                break;
            }
            // Safety check: prevent infinite loops with iteration limit
            if (++$iterations > $maxIterations) {
                break;
            }
            
            switch ($this->freq) {
                case 'DAILY':
                    // Ha van BYDAY, akkor csak a megadott napokon generálunk
                    $weekday = $current->dayOfWeek === 0 ? 7 : $current->dayOfWeek;
                    if (empty($this->byWeekday) || in_array($weekday, $this->byWeekday)) {
                        $occurrences[] = clone $current;
                        $generated++;
                        if ($this->debugCallback) $this->logDebug("Daily occurrence", [
                            'date' => $current->toIso8601String(),
                            'weekday' => $weekday,
                            'generated' => $generated
                        ]);
                    }
                    // Use addDay on a clone to avoid timezone issues with direct mutation
                    $current = $current->copy()->addDays($this->interval)->setTimezone($this->timezone);
                    break;

                case 'WEEKLY':
                    // Heti frekvencia: minden héten BYDAY szerinti napokat generálunk
                    // Az első kör után a $current maga a hétfő (más zónájú szabálynál nem biztos).
                    $weekStart = $iterations > 1 && $inOwnZone ? $current : $current->copy()->startOfWeek(Carbon::MONDAY);

                    // ha van megadva byWeekNo, és az aktuális hét száma nincs benne, akkor ugorjuk át
                    if (!empty($this->byWeekNo) && !in_array((int)$weekStart->format('W'), $this->byWeekNo, true)) {
                        $current = $weekStart->copy()->addWeeks($this->interval)->setTimezone($this->timezone);
                        break;
                    }

                    // Ha nincs BYDAY megadva, akkor az indulás napját használjuk
                    $weekdaysToProcess = !empty($this->byWeekday) ? $this->byWeekday : [($this->start->dayOfWeek === 0 ? 7 : $this->start->dayOfWeek)];
                    
                    [$year, $month, $monday] = explode('-', $weekStart->format('Y-n-j'));
                    foreach ($weekdaysToProcess as $weekday) {
                        if ($weekday < 1 || $weekday > 7) {
                            continue;
                        }
                        // Create occurrence by first getting the date, then explicitly setting time components
                        // This avoids DST issues by not relying on setTimeFrom() after date arithmetic
                        $occurrence = $weekStart->copy()->setDate((int) $year, (int) $month, $monday + $weekday - 1);
                        $occurrence->setTime($hour, $minute, $second, 0);
                        if (!$inOwnZone) {
                            $occurrence->setTimezone($this->timezone); // Ensure timezone is consistent
                        }
                        if ((!$this->until || $occurrence <= $this->until) &&
                            (!$this->count || $generated < $this->count) &&
                            $occurrence >= $this->start) {
                            $occurrences[] = $occurrence;
                            $generated++;
                            if ($this->debugCallback) $this->logDebug("Weekly occurrence", [
                                'date' => $occurrence->toIso8601String(),
                                'weekday' => $weekday,
                                'weekNo' => (int)$weekStart->format('W'),
                                'generated' => $generated
                            ]);
                        }
                    }
                    $current = $weekStart->copy()->addWeeks($this->interval)->setTimezone($this->timezone); 
                    break;

                case 'MONTHLY':
                    /*
                     * #950: a BYMONTH a havi szabálynál SZŰRŐ: csak a felsorolt
                     * hónapokban van alkalom (RFC 5545, és a naptár rrule.js-e is így
                     * bontja ki). Eddig egyik ág sem nézte.
                     */
                    $monthAllowed = empty($this->byMonth) || in_array((int) $current->month, $this->byMonth, true);

                    // Havi frekvencia: ha van BYDAY → hónapon belüli napokat számoljuk
                    if (!empty($this->byWeekday)) {
                        foreach ($monthAllowed ? $this->byWeekday : [] as $weekday) {
                            $monthStart = $current->copy()->startOfMonth();
                            if ($this->bySetpos) {
                                if($this->bySetpos > 0) {
                                    // Pozitív BYSETPOS esetén az adott hónap elejétől számolunk
                                    $occurrence = $monthStart->copy()->nthOfMonth($this->bySetpos, $weekdayMap[$weekday]);
                                } elseif($this->bySetpos == -1)  {
                                    // -1 BYSETPOS esetén a hónap utolsóját számoljuk
                                    $occurrence = $monthStart->copy()->lastOfMonth($weekdayMap[$weekday]);
                                } else {
                                    throw new Exception("Unsupported BYSETPOS value: {$this->bySetpos}");
                                }
                                // pySetpos 5 esetén gyarkan előfordulhat, hogy nincs ilyen nap a hónapban
                                if($occurrence) {
                                    $occurrence->setTime($this->start->hour, $this->start->minute, $this->start->second, 0);
                                    $occurrence->setTimezone($this->timezone); // Ensure timezone is consistent
                                }

                            } else {
                                // Ha nincs BYSETPOS → alapértelmezés: első ilyen nap
                                $occurrence = $monthStart->copy()->nthOfMonth(1, $weekdayMap[$weekday]);
                                $occurrence->setTime($this->start->hour, $this->start->minute, $this->start->second, 0);
                                $occurrence->setTimezone($this->timezone); // Ensure timezone is consistent
                            }

                            if ($occurrence &&
                                (!$this->until || $occurrence->lte($this->until)) &&
                                (!$this->count || $generated < $this->count) &&
                                $occurrence->gte($this->start)) {
                                $occurrences[] = $occurrence;
                                $generated++;
                                $this->logDebug("Monthly occurrence", [
                                    'date' => $occurrence->toIso8601String(),
                                    'weekday' => $weekday,
                                    'bySetpos' => $this->bySetpos,
                                    'generated' => $generated
                                ]);
                            }
                        }
                        $current = $this->nextMonthStart($current);
                    } else {
                        /*
                         * #950: BYDAY nélkül a BYMONTHDAY adja a napot. Eddig itt a
                         * dtstart napja ismétlődött havonta, a BYMONTHDAY-t senki nem
                         * nézte. A Karácsony időszak szabályai pedig épp így néznek ki:
                         * a dtstart mindig 12-24 (az időszak kezdete), a valódi napot a
                         * `bymonthday` mondja meg. Ezért került minden 25-i és 26-i mise
                         * 24-ére a v4 API-ban, az sqlite-exportban és az iCal-ban.
                         */
                        foreach ($monthAllowed ? $this->daysOfMonth((int) $current->year, (int) $current->month) : [] as $day) {
                            $occurrence = $current->copy()
                                ->setDate((int) $current->year, (int) $current->month, $day)
                                ->setTime($this->start->hour, $this->start->minute, $this->start->second, 0)
                                ->setTimezone($this->timezone);
                            if ($occurrence->gte($this->start) &&
                                (!$this->until || $occurrence->lte($this->until)) &&
                                (!$this->count || $generated < $this->count)) {
                                $occurrences[] = $occurrence;
                                $generated++;
                                $this->logDebug("Monthly occurrence (no BYDAY)", [
                                    'date' => $occurrence->toIso8601String(),
                                    'generated' => $generated
                                ]);
                            }
                        }
                        $current = $this->nextMonthStart($current);
                    }
                    break;
                
                case 'YEARLY':
                    // Éves ismétlődés: csak byMonth és byMonthDay tömbök alapján generálunk konkrét dátumokat
                    // Use start date's month/day when not explicitly specified to avoid changing them across years
                    $months = !empty($this->byMonth) ? $this->byMonth : [$this->start->month];
                    $days = !empty($this->byMonthDay) ? $this->byMonthDay : [$this->start->day];

                    $yearToProcess = (int)$current->year;
                    
                    // Generate all valid date combinations for this year
                    foreach ($months as $m) {
                        if ($this->count && $generated >= $this->count) break; // Early exit if count reached
                        foreach ($days as $d) {
                            if ($this->count && $generated >= $this->count) break; // Early exit if count reached
                            
                            $m = (int)$m; $d = (int)$d;
                            // Ellenőrizzük, hogy létezik-e ilyen nap az adott évben
                            if (!checkdate($m, $d, $yearToProcess)) {
                                continue;
                            }

                            try {
                                // Create date without time first, then set time explicitly to avoid DST issues
                                $occurrence = Carbon::createFromDate($yearToProcess, $m, $d, $this->timezone);
                                $occurrence->setTime($this->start->hour, $this->start->minute, $this->start->second, 0);
                                $occurrence->setTimezone($this->timezone); // Ensure timezone is consistent
                            } catch (Exception $e) {
                                continue;
                            }

                            if ($occurrence->gte($this->start) &&
                                (!$this->until || $occurrence->lte($this->until)) &&
                                (!$this->count || $generated < $this->count)) {
                                $occurrences[] = $occurrence;
                                $generated++;
                                $this->logDebug("Yearly occurrence", [
                                    'date' => $occurrence->toIso8601String(),
                                    'month' => $m,
                                    'day' => $d,
                                    'generated' => $generated
                                ]);
                            }
                        }
                    }

                    // Tovább lépünk az év intervallumával
                    // Simply advance by the interval - this preserves month and day
                    $current = $current->copy()->addYears($this->interval)->setTimezone($this->timezone);
                    break;

                default:
                    throw new Exception("Unsupported frequency: {$this->freq}");
            }
        }

        $occurrences = $this->filterDates($occurrences);

        // #950: időrendben adjuk vissza, mint az rrule.js. A heti ág a napokat a
        // felsorolás sorrendjében gyűjti (`['SU', 'TU']` → előbb a vasárnap), az
        // iCal és a templomoldal pedig a lista ELSŐ elemét veszi kezdetnek.
        usort($occurrences, fn($a, $b) => $a <=> $b);

        $this->logDebug("getOccurrences vége", ['total' => count($occurrences)]);
        return $occurrences;
    }

    function filterDates(array $occurrences) {
        if (!$this->exDate) {
            return $occurrences;
        }
        $excluded = array_flip(array_filter($this->exDate, 'is_string'));
        return array_filter($occurrences, static fn($date) => !isset($excluded[$date->format('Y-m-d')]));
    }
    

    // EZt át kéne venni a miserend.hu/calendar/src/app/components/church-calendar/church-calendar.component.ts 
    // private getReadableRRule(mass: Mass) függvénye alapján

    function toText(): string {
        $parts = [];
        $parts[] = "Freq: " . $this->freq;
        $parts[] = "Interval: " . $this->interval;
        if (!empty($this->byWeekday)) {
            $parts[] = "ByWeekday: " . implode(',', $this->byWeekday);
        }
        if ($this->bySetpos) {
            $parts[] = "BySetpos: " . $this->bySetpos;
        }
        if (!empty($this->byWeekNo)) {
            $parts[] = "ByWeekNo: " . implode(',', $this->byWeekNo);
        }
        // Nem kell, mert időszakok végéig tart mindig.        
        //if ($this->until) {
        //    $parts[] = "Until: " . $this->until->toIso8601String();
        //}
        if(!empty($this->byMonth)) {
            if(!is_array($this->byMonth)) {
                $this->byMonth = [$this->byMonth];
            }   
            $parts[] = "ByMonth: " . implode(',', $this->byMonth);
        }
        if(!empty($this->byMonthDay)) {
            $parts[] = "ByMonthDay: " . implode(',', $this->byMonthDay);
        }   
        if ($this->count) {
            $parts[] = "Count: " . $this->count;
        }
        if (!empty($this->exDate)) {
            $parts[] = "ExDate: " . implode(',', $this->exDate);
        }
        return implode('; ', $parts);
    }

    /**
     * #307/#536: az RRULE emberi nyelvre fordítása — mert a
     * „FREQ=WEEKLY;BYDAY=MO,WE,FR;BYSETPOS=-1" éjfél után legfeljebb egy
     * elszánt naptár-szerzetesnek árul el bármit. A gondnok inkább azt
     * olvassa: „hétfőn, szerdán, pénteken, minden héten".
     *
     * Az Angular getReadableRRule() ikertestvére, statikus és Carbon nélkül
     * (tiszta tömb→szöveg). Ha ott változik a logika, ITT is pofozd meg,
     * különben a két oldal szép lassan hazudni kezd egymásnak, és senki nem
     * érti majd, miért mást mutat a naptár, mint az e-mail. (A húsvét a
     * period-kontextust igényli, ami itt nincs → csak a karácsonyt fejtjük.)
     *
     * @param array|null $rrule freq, byweekday, bysetpos, bymonth, bymonthday,
     *                          byweekno, count, dtstart
     * @return string emberi-olvasható magyar leírás, vagy '' ha nincs rrule
     */
    /**
     * #800: az ismétlődési szabály RFC 5545 szerinti RRULE-sztringje.
     *
     * Eddig ez a Html\Church\Ical privát metódusa volt. Az sqlite-exportnak (API v5)
     * ugyanez kell — borazslo kifejezetten az iCal formátumát kérte referenciának —,
     * ezért ide kerül, hogy egy helyen legyen és ne csússzon szét a kettő.
     *
     * Az `exdate` NEM része: az külön mező, mert a szabályhoz képest kivétel.
     *
     * @param array<string,mixed>|null $rrule
     */
    static function toRfcString($rrule): string {
        if (!$rrule || !is_array($rrule)) {
            return '';
        }

        $parts = [];
        foreach ($rrule as $kulcs => $ertek) {
            if ($kulcs === 'exdate' || $kulcs === 'dtstart') {
                continue;
            }
            if ($kulcs === 'byweekday') {
                $kulcs = 'byday';
            }
            if ($kulcs === 'until') {
                $parts[] = 'UNTIL=' . self::rfcDatum($ertek);
                continue;
            }
            if (is_array($ertek)) {
                $parts[] = strtoupper($kulcs) . '=' . implode(',', array_map(
                    fn($x) => strtoupper((string) $x),
                    $ertek
                ));
                continue;
            }
            $parts[] = strtoupper($kulcs) . '=' . strtoupper((string) $ertek);
        }

        return implode(';', $parts);
    }

    /**
     * #800: a kizárt alkalmak KONKRÉT dátumai.
     *
     * borazslo pontosan ezt kérte: "az exdates azok konkrét dátumok". A táblázatos
     * exportnak nem szabály kell, hanem lista — a fogyasztó így egyszerűen kiveszi
     * az rrule-lal felszorzott sorozatból.
     *
     * @param array<string,mixed>|null $rrule
     * @return array<int,string> Y-m-d dátumok, rendezve, duplikátum nélkül
     */
    static function exdates($rrule): array {
        if (!$rrule || !is_array($rrule) || empty($rrule['exdate']) || !is_array($rrule['exdate'])) {
            return [];
        }

        $datumok = [];
        foreach ($rrule['exdate'] as $ertek) {
            try {
                $datumok[] = (new \DateTime((string) $ertek))->format('Y-m-d');
            } catch (\Throwable $e) {
                // Értelmezhetetlen dátumot inkább kihagyunk, mint hogy szemetet exportáljunk.
            }
        }

        $datumok = array_values(array_unique($datumok));
        sort($datumok);

        return $datumok;
    }

    /** UTC-re normalizált, RFC 5545 alakú időbélyeg. */
    private static function rfcDatum($ertek): string {
        try {
            return (new \DateTime((string) $ertek))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Ymd\\THis\\Z');
        } catch (\Throwable $e) {
            return (string) $ertek;
        }
    }

    static function humanText($rrule): string
    {
        if (empty($rrule) || !is_array($rrule)) {
            return '';
        }
        $parts = [];

        $christmas = self::humanChristmas($rrule);
        if ($christmas !== null) {
            $parts[] = $christmas;
        } else {
            $days = self::humanDays($rrule);
            if ($days !== '') $parts[] = $days;
            $week = self::humanWeek($rrule);
            if ($week !== null) $parts[] = $week;
            $month = self::humanMonth($rrule);
            if ($month !== null) $parts[] = $month;
            $yearCombined = array_filter([
                self::humanYear($rrule),
                self::humanMonths($rrule),
                self::humanMonthDays($rrule),
            ], fn($p) => $p !== null && $p !== '');
            if (!empty($yearCombined)) $parts[] = implode(' ', $yearCombined);
            $simple = self::humanSimpleEvent($rrule);
            if ($simple !== null) $parts[] = $simple;
        }

        return implode(', ', $parts);
    }

    private static function humanDays($rrule): string
    {
        $days = $rrule['byweekday'] ?? null;
        if (empty($days)) return '';
        if (!is_array($days)) $days = [$days];
        $map = ['MO' => 'hétfőn', 'TU' => 'kedden', 'WE' => 'szerdán',
                'TH' => 'csütörtökön', 'FR' => 'pénteken', 'SA' => 'szombaton', 'SU' => 'vasárnap'];
        $codes = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];
        $out = [];
        foreach ($days as $d) {
            // Elfogad 'MO'.. kódot és 1..7 (MO=1) számot is.
            if (is_numeric($d)) {
                $i = (int) $d;
                $code = ($i >= 1 && $i <= 7) ? $codes[$i - 1] : null;
            } else {
                $u = strtoupper((string) $d);
                $code = in_array($u, $codes, true) ? $u : null;
            }
            if ($code !== null) $out[] = $map[$code];
        }
        return implode(', ', $out);
    }

    private static function humanWeek($rrule): ?string
    {
        if (strtolower($rrule['freq'] ?? '') !== 'weekly') return null;
        $byWeekNo = $rrule['byweekno'] ?? [];
        if (!empty($byWeekNo)) {
            if (!is_array($byWeekNo)) $byWeekNo = [$byWeekNo];
            $allEven = true; $allOdd = true;
            foreach ($byWeekNo as $n) {
                if ((int) $n % 2 === 0) $allOdd = false; else $allEven = false;
            }
            if ($allEven) return 'páros heteken';
            if ($allOdd) return 'páratlan heteken';
            return null;
        }
        return 'minden héten';
    }

    private static function humanMonth($rrule): ?string
    {
        if (!isset($rrule['bysetpos']) || $rrule['bysetpos'] === '' || $rrule['bysetpos'] === null) {
            return null;
        }
        $map = [
            1 => 'minden hónapban az első', 2 => 'minden hónapban a második',
            3 => 'minden hónapban a harmadik', 4 => 'minden hónapban a negyedik',
            5 => 'minden hónapban az ötödik', -1 => 'minden hónapban az utolsó',
        ];
        return $map[(int) $rrule['bysetpos']] ?? null;
    }

    private static function humanYear($rrule): ?string
    {
        return strtolower($rrule['freq'] ?? '') === 'yearly' ? 'minden évben' : null;
    }

    private static function humanMonths($rrule): ?string
    {
        $byMonth = $rrule['bymonth'] ?? null;
        if ($byMonth === null || $byMonth === '' || $byMonth === []) return null;
        if (!is_array($byMonth)) $byMonth = [$byMonth];
        $names = [1 => 'január', 2 => 'február', 3 => 'március', 4 => 'április',
                  5 => 'május', 6 => 'június', 7 => 'július', 8 => 'augusztus',
                  9 => 'szeptember', 10 => 'október', 11 => 'november', 12 => 'december'];
        $out = [];
        foreach ($byMonth as $m) {
            $mi = (int) $m;
            if (isset($names[$mi])) $out[] = $names[$mi];
        }
        return empty($out) ? null : implode(', ', $out);
    }

    private static function humanMonthDays($rrule): ?string
    {
        $md = $rrule['bymonthday'] ?? null;
        if ($md === null || $md === '' || $md === []) return null;
        if (!is_array($md)) $md = [$md];
        $out = [];
        foreach ($md as $d) {
            if (is_numeric($d)) $out[] = ((int) $d) . '-én';
        }
        return empty($out) ? null : implode(', ', $out);
    }

    private static function humanChristmas($rrule): ?string
    {
        $byMonth = $rrule['bymonth'] ?? null;
        if (is_array($byMonth)) {
            $byMonth = count($byMonth) === 1 ? (int) $byMonth[0] : null;
        }
        if ((int) $byMonth !== 12) return null;

        $md = $rrule['bymonthday'] ?? null;
        if (!is_array($md)) $md = ($md === null || $md === '') ? [] : [$md];
        if (count($md) !== 1) return null;

        $map = [24 => 'Szenteste', 25 => 'Karácsony', 26 => 'Karácsony másnapja'];
        return $map[(int) $md[0]] ?? null;
    }

    private static function humanSimpleEvent($rrule): ?string
    {
        $count = $rrule['count'] ?? null;
        $countIsOne = ($count === 1 || $count === '1');
        if (strtolower($rrule['freq'] ?? '') === 'daily' && $countIsOne && !empty($rrule['dtstart'])) {
            $ts = strtotime($rrule['dtstart']);
            if ($ts !== false) {
                return 'Egyszeri alkalom: ' . date('Y.m.d', $ts);
            }
        }
        return null;
    }

}
