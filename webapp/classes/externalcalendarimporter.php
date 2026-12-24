<?php



/**
 * External Calendar Importer
 * Imports masses from Google Calendar iCalendar (ICS) format
 */
class ExternalCalendarImporter {

    public const IMPORT_MARKER = 'External calendar import';
    private const CRON_CLASS = '\\ExternalCalendarImporter';

    /** #959: ennyi cron-periódus után elavult egy naptár — ugyanaz a türelem, mint a Cron::stuckReason()-ban. */
    private const STALE_AFTER_PERIODS = 3;

    /** #959: a tárolt hibaüzenet felső korlátja (karakter). */
    private const LAST_ERROR_MAX = 1000;

    /**
     * Main cron entry point: Import all active external calendars
     * This is called daily from the cron system
     */
    public static function importAllExternalCalendars(?callable $calendarImporter = null) {
        set_time_limit(600);
        $calendars = \Eloquent\ExternalCalendar::where('active', 1)->get();

        if ($calendars->isEmpty()) {
            echo "ℹ No active external calendars to import.<br>\n";
            return;
        }

        $import = $calendarImporter ?? static function ($calendar): void {
            self::importFromUrl($calendar->url, (int)$calendar->church_id, (int)$calendar->id, $calendar);
        };
        $failures = [];

        foreach ($calendars as $calendar) {
            try {
                // A név a feed X-WR-CALNAME-jéből jöhet: a böngészőben nyitott cron-kimenetbe csak escape-elve.
                echo "▶ Importing: Church #{$calendar->church_id} - " . htmlspecialchars((string) $calendar->name) . "...<br>\n";
                $import($calendar);

                // #959: a sikeres import törli az előző hibát, így a kitöltött `last_error`
                // mindig a LEGUTÓBBI próbálkozásról szól.
                $calendar->last_import_at = \Carbon\Carbon::now();
                $calendar->last_error = null;
                $calendar->last_error_at = null;
                $calendar->save();
                echo "✓ Import successful: Church #{$calendar->church_id}<br>\n";
            } catch (\Throwable $e) {
                $failures[] = self::recordFailure($calendar, $e);
            }
        }

        if ($failures === []) {
            return;
        }

        /*
         * #959: a futás csak akkor bukik el, ha MINDEN naptár elhasalt.
         *
         * Eddig egyetlen hibás feed is kivételt dobott: élesben egy rossz naptár hónapokig
         * pirosan tartotta a cront, és ez elfedte, hogy a többi rendben frissül. Ha viszont
         * mind elhasal, az már nem a feedek baja, hanem rendszerszintű (hálózat, DNS) — azt
         * továbbra is a cron jelzi. Az egyes naptárak hibáját a /health listázza.
         */
        if (count($failures) === $calendars->count()) {
            throw new \RuntimeException(sprintf(
                'Mind a(z) %d aktív külső naptár importja elhasalt, ez rendszerszintű hibára utal (hálózat, DNS?). Az első: %s',
                count($failures),
                $failures[0]
            ));
        }

        echo '⚠ ' . count($failures) . ' / ' . $calendars->count()
            . " naptár importja elhasalt, a többi frissült. A hibásakat a /health listázza.<br>\n";
    }

    /**
     * #959: egy naptár importhibájának nyoma — napló és adatbázis.
     *
     * A PHP hibanaplóba `[miserend]` előtaggal megy (docs/logok.md), az URL-ből csak a
     * hoszt. A hosztról ütemezett, CLI-s futásnál ez a futtató folyamat hibakimenete, nem a
     * `docker logs`. A tartós nyom az adatbázisban van: a hiba szövege és ideje, ebből
     * listázza a /health a hibás naptárakat.
     *
     * A naptár URL-jét itt, a közös kijáratnál cseréljük hosztra, nem csak ott, ahol az
     * üzenet készül: a Google privát iCal-címe titkos tokent hordoz, ez a szöveg pedig a
     * naplóba, a cron kimenetébe és a /health-re is kimegy.
     *
     * Célzott UPDATE, nem `$calendar->save()`: a modellen ottmaradhat egy félbemaradt
     * módosítás (pl. egy név, amelynek a mentése épp elhasalt), azt nem írhatjuk vissza
     * a hibával együtt. A rögzítés hibája pedig nem állíthatja meg a többi naptárat.
     *
     * @return string egysoros leírás: naptár, templom, hoszt, hiba
     */
    private static function recordFailure(\Eloquent\ExternalCalendar $calendar, \Throwable $e): string {
        $url = (string) $calendar->url;
        $host = self::urlHost($url);
        $uzenet = $url !== '' ? str_replace($url, $host, $e->getMessage()) : $e->getMessage();
        $leiras = sprintf('naptár #%d (templom #%d, %s): %s', $calendar->id, $calendar->church_id, $host, $uzenet);

        echo '✗ Import failed: ' . htmlspecialchars($leiras) . "<br>\n";
        error_log('[miserend] Naptár-import hiba, ' . $leiras . ' (' . get_class($e) . ')');

        try {
            \Eloquent\ExternalCalendar::whereKey($calendar->id)->update([
                'last_error' => mb_substr($uzenet, 0, self::LAST_ERROR_MAX),
                'last_error_at' => \Carbon\Carbon::now(),
            ]);
        } catch (\Throwable $mentes) {
            error_log('[miserend] Naptár-import: a(z) #' . $calendar->id . ' naptár hibája nem menthető: ' . $mentes->getMessage());
        }

        return $leiras;
    }

    private static function urlHost(string $url): string {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : 'ismeretlen hoszt';
    }

    /**
     * #959: a /health „Külső naptárak importja" blokkja.
     *
     * A hiba SOHA ne vigye le a /health-et (pl. ha a migráció még nem futott le): ilyenkor
     * az okát adjuk vissza, nem kivételt.
     *
     * @return array{available:bool,reason?:string,calendars?:array}
     */
    public static function healthReport(): array {
        try {
            return ['available' => true, 'calendars' => self::problemCalendars()];
        } catch (\Throwable $e) {
            return ['available' => false, 'reason' => $e->getMessage()];
        }
    }

    /**
     * #959: a hibás vagy elavult aktív naptárak.
     *
     * Hibás: a legutóbbi próbálkozás elhasalt (`last_error` ki van töltve). Elavult: a
     * cron gyakoriságának háromszorosánál régebben volt sikeres importja — napi cronnál
     * 3 nap. Egy kimaradt futás még nem baj, három már igen. A soha nem importált naptárt
     * a felvétele óta mérjük, különben minden új naptár azonnal riasztana. Az elavult
     * lista azt is elkapja, amiről hiba sem maradt: pl. ha a futás időtúllépéssel halt el.
     *
     * Csak az aktív naptárak számítanak: a cron is csak azokat importálja.
     *
     * @param  string|null $frequency strtotime-kompatibilis gyakoriság; null = a cron sorából
     * @param  int|null    $now       időbélyeg (teszthez); null = most
     * @return array<int,array<string,mixed>> elöl a hibásak, utánuk a legrégebben frissültek
     */
    public static function problemCalendars(?string $frequency = null, ?int $now = null): array {
        $now = $now ?? time();
        $periodus = strtotime('+' . ($frequency ?? self::cronFrequency()), $now);
        $periodusMp = ($periodus !== false && $periodus > $now) ? $periodus - $now : 86400;
        $hatar = $now - self::STALE_AFTER_PERIODS * $periodusMp;

        $sorok = \Illuminate\Database\Capsule\Manager::table('external_calendars AS c')
            ->leftJoin('templomok AS t', 't.id', '=', 'c.church_id')
            ->where('c.active', 1)
            ->orderByRaw('c.last_error IS NULL')
            ->orderByRaw('c.last_import_at IS NOT NULL')
            ->orderBy('c.last_import_at')
            ->orderBy('c.id')
            ->get(['c.id', 'c.church_id', 't.nev AS church_name', 'c.name', 'c.last_import_at',
                   'c.last_error', 'c.last_error_at', 'c.created_at']);

        $lista = [];
        foreach ($sorok as $sor) {
            $elavult = self::staleReason($sor->last_import_at, $sor->created_at, $hatar, $now);
            if ($sor->last_error === null && $elavult === null) {
                continue;
            }
            $lista[] = (array) $sor + ['stale_reason' => $elavult];
        }

        return $lista;
    }

    private static function staleReason(?string $lastImportAt, ?string $createdAt, int $hatar, int $now): ?string {
        if ($lastImportAt === null || trim($lastImportAt) === '' || str_starts_with($lastImportAt, '0000-00-00')) {
            $felveve = strtotime((string) $createdAt);
            if ($felveve === false || $felveve >= $hatar) {
                return null;
            }
            return 'soha nem volt sikeres importja (' . (int) floor(($now - $felveve) / 86400) . ' napja van felvéve)';
        }

        $utolso = strtotime($lastImportAt);
        if ($utolso === false || $utolso >= $hatar) {
            return null;
        }
        return (int) floor(($now - $utolso) / 86400) . ' napja nincs sikeres importja';
    }

    /** A naptár-import cronjának gyakorisága az adatbázisból — élesben kézzel hangolt is lehet. */
    private static function cronFrequency(): string {
        $frequency = \Eloquent\Cron::whereIn('class', [self::CRON_CLASS, self::class])
            ->where('function', 'importAllExternalCalendars')
            ->value('frequency');

        return trim((string) $frequency) !== '' ? (string) $frequency : '1 day';
    }

    /*
     * #638: ez a függvény volt a kiindulópont ("jó-e ez a cron-kezelés?"). A felvétel
     * logikája átkerült a \Eloquent\Cron::ensureRegistered()-be, a munka maga pedig a
     * webapp/fajlok/crons.php registrybe — így új cron-függvénynél nincs kézi INSERT.
     * Ez a metódus megmarad kényelmi belépőnek (és a teszteknek).
     */
    public static function ensureCronRegistered(): \Eloquent\Cron {
        \Eloquent\Cron::ensureRegistered(self::CRON_CLASS, 'importAllExternalCalendars', '1 day');

        return \Eloquent\Cron::whereIn('class', [self::CRON_CLASS, self::class])
            ->where('function', 'importAllExternalCalendars')
            ->firstOrFail();
    }

    /**
     * Import a single calendar from URL
     * 
     * Flow:
     * 1. Download ICS content from URL
     * 2. Delete existing external calendar masses (period_id IS NULL)
     * 3. Parse iCalendar and create new CalMass objects
     * 4. Refresh Elasticsearch index
     */
    private static function importFromUrl($url, $churchId, ?int $calendarId = null, ?\Eloquent\ExternalCalendar $calendar = null) {
        // 1. Download ICS content
        $icsContent = self::downloadIcsFromUrl($url);
        
        if (empty($icsContent)) {
            // #959: az URL eleje is hordozhat tokent; a hoszt elég.
            throw new \Exception("Failed to download iCalendar from " . self::urlHost((string) $url));
        }
        
        if ($calendar !== null) {
            self::applyFeedName($calendar, $icsContent);
        }

        // 2-3. Parse the complete feed, then replace only earlier imported masses atomically.
        $feedModifiedOn = null;
        $eventsCreated = self::replaceFromIcs($icsContent, $churchId, $calendarId, $feedModifiedOn);

        echo "  Created $eventsCreated masses from iCalendar<br>\n";

        // #723: ha a naptárban van frissebb módosítás, mint a templom frissesség-dátuma,
        // vegyük át. Így a rendszeresen karbantartott külső naptár akkor is frissen tartja
        // a templomot, ha a gazdája sosem lép be a miserend.hu-ra — és fordítva: az évek
        // óta érintetlen naptár helyesen marad réginek.
        if ($feedModifiedOn !== null && self::touchChurchFreshness($churchId, $feedModifiedOn)) {
            echo "  Frissesség dátuma átvéve a naptárból: $feedModifiedOn<br>\n";
        }

        // 4. Refresh Elasticsearch index for this church
        $years = self::extractIndexedYears($icsContent);
        \ExternalApi\ElasticsearchApi::updateMasses($years, [$churchId],
            function($msg) { echo "  " . $msg . "<br>\n"; }
        );

        echo "  Elasticsearch index updated<br>\n";
    }

    /**
     * #157: a naptár NEVE magából a feedből.
     *
     * Több naptárnál a szerkesztőnek el kell tudnia igazodni köztük, viszont
     * nevet kitalálni fölösleges munka — a Google minden exportba beleírja az
     * `X-WR-CALNAME`-et. Csak az ideiglenes („Naptár 1") nevet cseréljük le, a
     * kézzel adottat nem írjuk felül.
     *
     * #959: ha a feed neve már a templom egy másik naptáráé (akár kikapcsolté, pl. egy
     * URL-csere után), marad az ideiglenes név. Különben a mentés az egyedi kulcson minden
     * futáskor elhasalna, és a naptár soha többé nem importálna.
     *
     * @return string|null az új név, vagy null, ha nem neveztük át
     */
    public static function applyFeedName(\Eloquent\ExternalCalendar $calendar, string $icsContent): ?string {
        $feedNev = self::calendarNameFromIcs($icsContent);
        if ($feedNev === null || !preg_match('/^(Naptár \d+|Google Calendar)$/u', (string) $calendar->name)) {
            return null;
        }

        if (self::isCalendarNameTaken((int) $calendar->church_id, $feedNev, (int) $calendar->id)) {
            echo "  A feed neve („" . htmlspecialchars($feedNev) . "”) a templom másik naptáráé, marad: "
                . htmlspecialchars((string) $calendar->name) . "<br>\n";
            return null;
        }

        $calendar->name = $feedNev;
        $calendar->save();
        echo "  Naptár neve a feedből: " . htmlspecialchars($feedNev) . "<br>\n";

        return $feedNev;
    }

    /**
     * #959: foglalt-e a név a templom naptárai közt — a kikapcsoltakat is beleértve.
     *
     * A `unique_church_external` kulcs a (church_id, name) párra szól, az `active`-ot nem
     * nézi. Az összevetés az oszlop kollációjával megy (kis- és nagybetűre, ékezetre nem
     * érzékeny), tehát pontosan azt találja foglaltnak, amit a kulcs visszautasítana.
     */
    private static function isCalendarNameTaken(int $churchId, string $name, ?int $exceptId = null): bool {
        return \Eloquent\ExternalCalendar::where('church_id', $churchId)
            ->where('name', $name)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    /**
     * Parse a complete iCalendar feed and atomically replace this church's earlier import.
     * Manually entered one-off masses also have a null period_id, so ownership is identified
     * exclusively by IMPORT_MARKER.
     */
    public static function replaceFromIcs(string $icsContent, int $churchId, ?int $calendarId = null, ?string &$feedModifiedOn = null): int {
        if (!preg_match('/BEGIN:VCALENDAR/i', $icsContent) || !preg_match('/END:VCALENDAR/i', $icsContent)) {
            throw new \InvalidArgumentException('Invalid iCalendar document.');
        }

        $events = self::parseIcsEvents($icsContent);
        $masses = [];
        foreach ($events as $event) {
            // #157: az elmaradást jelző bejegyzésből nem lesz mise. Több szabályra bontott
            // ismétlődésből viszont több (l. normalizeRRule()).
            foreach (self::createCalMassesFromEvent($event, $churchId, $calendarId) as $mass) {
                $masses[] = $mass;
            }
        }
        $feedModifiedOn = self::lastModifiedDate($events);

        $connection = \Eloquent\CalMass::getConnectionResolver()->connection();
        $connection->transaction(function () use ($churchId, $calendarId, $masses): void {
            /*
             * #157: CSAK ENNEK A NAPTÁRNAK a korábbi importját töröljük.
             *
             * Eddig a templom minden jelölt miséje ment, tehát két naptárnál a második
             * import kitörölte az elsőét — templomonként egyetlen naptár működhetett.
             * borazslo példája pont ez: „Több külső naptárat is meg lehessen vele
             * etetni. Pl. Szegeden a szentségimádásosat vagy a kápolnát."
             *
             * A régi, `external_calendar_id` nélküli sorokat is ez a naptár viszi el,
             * ha ő az egyetlen — különben a migráció előtti import örökre ottragadna.
             */
            $torles = \Eloquent\CalMass::where('church_id', $churchId);

            if ($calendarId !== null) {
                $egyetlen = \Eloquent\ExternalCalendar::where('church_id', $churchId)->count() <= 1;
                $torles->where(function ($q) use ($calendarId, $egyetlen) {
                    $q->where('external_calendar_id', $calendarId);
                    if ($egyetlen) {
                        $q->orWhere(function ($r) {
                            $r->whereNull('external_calendar_id')
                              ->where('comment', self::IMPORT_MARKER);
                        });
                    }
                });
            } else {
                $torles->whereNull('external_calendar_id')->where('comment', self::IMPORT_MARKER);
            }

            $torles->delete();

            foreach ($masses as $mass) {
                $mass->save();
            }
        });

        return count($masses);
    }

    /**
     * #723: a feed legkésőbbi LAST-MODIFIED értéke, `Y-m-d` alakban.
     *
     * Jövőbe mutató értéket nem fogadunk el: egy elrontott naptár nem tolhatja előre a
     * templom frissesség-dátumát. Ha egyetlen esemény sem hordoz LAST-MODIFIED-et,
     * null jön vissza, és a `frissites`-hez nem nyúlunk.
     *
     * @param object[] $events
     */
    private static function lastModifiedDate(array $events): ?string {
        $today = date('Y-m-d');
        $latest = null;

        foreach ($events as $event) {
            $raw = $event->{'LAST-MODIFIED'} ?? null;
            if (empty($raw)) {
                continue;
            }
            try {
                $date = substr(self::parseIcsDateTime($raw), 0, 10);
            } catch (\Throwable $e) {
                continue;
            }
            if ($date > $today) {
                continue;
            }
            if ($latest === null || $date > $latest) {
                $latest = $date;
            }
        }

        return $latest;
    }

    /**
     * #723: a templom frissesség-dátumát csak ELŐRE mozgatjuk. Ha a kézi frissítés
     * újabb, mint a naptáré, marad a kézi.
     */
    public static function touchChurchFreshness(int $churchId, string $modifiedOn): bool {
        $church = \Eloquent\Church::find($churchId);
        if (!$church) {
            return false;
        }

        // #174-B: a '0000-00-00' truthy string, ezért nem elég a sima üresség-vizsgálat.
        $current = (string) $church->frissites;
        $hasCurrent = $current !== '' && strpos($current, '0000-00-00') !== 0;
        if ($hasCurrent && substr($current, 0, 10) >= $modifiedOn) {
            return false;
        }

        $church->frissites = $modifiedOn;
        $church->save();

        return true;
    }

    /**
     * #756: az indexelendő évek — ÉSSZERŰ ablakra vágva.
     *
     * Eddig a feed MINDEN `DTSTART` évét indexeltük. Egy régóta vezetett Google
     * naptárban viszont ott van a teljes múlt is, sőt hibás/epoch dátumból 1970 is —
     * a templom/276 naplója ezért volt tele „... in year 1970" sorokkal. Az 1970-es
     * misékre senki nem keres, viszont minden ilyen év végigfut a teljes
     * mise-generáláson, tehát csak a futásidőt szorozza.
     *
     * Az ablak alja a tavalyi év (ennyi kell a „mikor volt utoljára" jellegű
     * kérdésekhez), a teteje pedig egy felső korlát: enélkül egyetlen elgépelt
     * évszám (pl. 29999) beláthatatlanul sok kört jelentene.
     */
    private const INDEX_YEARS_BACK = 1;
    private const INDEX_YEARS_AHEAD = 5;

    /** @return int[] */
    private static function extractIndexedYears(string $icsContent): array {
        $thisYear = (int)date('Y');
        $min = $thisYear - self::INDEX_YEARS_BACK;
        $max = $thisYear + self::INDEX_YEARS_AHEAD;

        preg_match_all('/^DTSTART(?:;[^:]*)?:(\d{4})/mi', $icsContent, $matches);
        $years = array_filter(
            array_map('intval', $matches[1] ?? []),
            static fn (int $y): bool => $y >= $min && $y <= $max
        );

        // A kereséshez ez a három év mindig kell, akkor is, ha a feed egyetlen
        // eseménye sem esik ide (pl. csak régi vagy csak nagyon távoli dátumok).
        $years[] = $thisYear - 1;
        $years[] = $thisYear;
        $years[] = $thisYear + 1;

        $years = array_values(array_unique($years));
        sort($years);
        return $years;
    }

    /**
     * Download ICS content from URL using ExternalApi
     *
     * @param array|null $resolvedIps teszthez: a feloldott IP-k, hálózat nélkül
     */
    private static function downloadIcsFromUrl($url, ?array $resolvedIps = null) {
        try {
            $host = parse_url($url, PHP_URL_HOST);
            $ips = $resolvedIps ?? self::resolveHostIps((string)$host);
            // #959: a DNS-hiba nem URL-szabálysértés. A /health a valódi okot mutassa, ne
            // az URL-ben keresse a hibát a karbantartó. A gethostbynamel() csak IPv4-et ad,
            // ezért a csak AAAA-rekordos hoszt is ide fut.
            if ((string)$host !== '' && $ips === []) {
                throw new \Exception('a(z) ' . $host . ' nem oldható fel IPv4-címre (DNS)');
            }
            if (!self::isAllowedCalendarUrl($url, $ips)) {
                throw new \Exception('Only public HTTPS iCalendar URLs are allowed.');
            }
            
            // Download raw ICS content
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_USERAGENT, 'miserend.hu/ExternalCalendarImporter');
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_RESOLVE, [sprintf('%s:443:%s', $host, $ips[0])]);
            
            $content = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            
            if ($httpCode !== 200 || empty($content)) {
                // #959: a teljes URL helyett csak a hoszt. Az üzenet a naplóba és a /health-re
                // is kikerül, a Google privát iCal-címe pedig titkos tokent hordoz.
                throw new \Exception("HTTP $httpCode: Failed to download from $host" . ($curlError ? " ($curlError)" : ''));
            }
            
            return $content;
        } catch (\Exception $e) {
            throw new \Exception("Download failed: " . $e->getMessage());
        }
    }

    /**
     * SSRF guard for editor-provided calendar URLs. Resolved addresses may be supplied
     * by tests; production resolves and pins the same public address for cURL.
     */
    public static function isAllowedCalendarUrl(string $url, ?array $resolvedIps = null): bool {
        if (!filter_var($url, FILTER_VALIDATE_URL) || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return false;
        }

        $host = (string)parse_url($url, PHP_URL_HOST);
        if ($host === '' || strtolower($host) === 'localhost') {
            return false;
        }

        $ips = $resolvedIps ?? self::resolveHostIps($host);
        if (empty($ips)) {
            return false;
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }
        return true;
    }

    public static function saveCalendarUrl(int $churchId, string $url, ?array $resolvedIps = null): ?\Eloquent\ExternalCalendar {
        $naptarak = self::saveCalendarUrls($churchId, $url, $resolvedIps);

        return $naptarak[0] ?? null;
    }

    /**
     * #157: templomonként TÖBB külső naptár.
     *
     * borazslo kérése: „Több külső naptárat is meg lehessen vele etetni. Pl. Szegeden
     * a szentségimádásosat vagy a kápolnát."
     *
     * Soronként egy URL. Ez a legkevesebb, amit a szerkesztőnek meg kell tanulnia, és
     * a naptár NEVÉT sem kell kitalálnia: az import a feed `X-WR-CALNAME` mezőjéből
     * veszi (a Google minden exportba beleírja).
     *
     * Ami kimarad a listából, az `active = 0` lesz, nem törlődik: így a korábbi
     * importok nyomon követhetők maradnak, és egy véletlen törlés visszavonható.
     *
     * @param  string     $urls        soronként egy URL
     * @param  array|null $resolvedIps teszthez: a feloldott IP-k, hálózat nélkül
     * @return \Eloquent\ExternalCalendar[] a mostantól aktív naptárak
     */
    public static function saveCalendarUrls(int $churchId, string $urls, ?array $resolvedIps = null): array {
        $lista = [];
        foreach (preg_split('/\R/', $urls) ?: [] as $sor) {
            $sor = trim($sor);
            if ($sor !== '' && !in_array($sor, $lista, true)) {
                $lista[] = $sor;
            }
        }

        foreach ($lista as $url) {
            if (!self::isAllowedCalendarUrl($url, $resolvedIps)) {
                throw new \InvalidArgumentException('Csak publikus HTTPS iCalendar URL adható meg: ' . htmlspecialchars($url));
            }
        }

        // Ami kimaradt, az elalszik. Előbb, hogy a listában maradó azonos URL utána
        // biztosan aktívra álljon vissza.
        \Eloquent\ExternalCalendar::where('church_id', $churchId)
            ->when($lista !== [], fn($q) => $q->whereNotIn('url', $lista))
            ->update(['active' => 0]);

        $eredmeny = [];
        foreach ($lista as $i => $url) {
            $eredmeny[] = \Eloquent\ExternalCalendar::updateOrCreate(
                ['church_id' => $churchId, 'url' => $url],
                ['active' => 1, 'name' => self::calendarNameFor($churchId, $url, $i)]
            );
        }

        return $eredmeny;
    }

    /**
     * A naptár megjelenített neve.
     *
     * A meglévőét nem írjuk felül (az importból már lehet valódi neve), újnál pedig
     * ideiglenes sorszámot adunk — az első sikeres import cseréli le a feed
     * `X-WR-CALNAME` értékére.
     *
     * #959: az első SZABAD sorszámot. Ha egy sosem importált (pl. rossz) URL-t cserél a
     * szerkesztő, a régi sor kikapcsolva is megtartja a „Naptár 1" nevet; az új sor
     * ugyanezzel a névvel az egyedi kulcson elhasalt, és vele a templom mentése is.
     */
    private static function calendarNameFor(int $churchId, string $url, int $index): string {
        $meglevo = \Eloquent\ExternalCalendar::where('church_id', $churchId)->where('url', $url)->first();
        if ($meglevo && trim((string) $meglevo->name) !== '') {
            return $meglevo->name;
        }

        $sorszam = $index + 1;
        while (self::isCalendarNameTaken($churchId, 'Naptár ' . $sorszam, $meglevo?->id)) {
            $sorszam++;
        }

        return 'Naptár ' . $sorszam;
    }

    /**
     * A feed saját neve (`X-WR-CALNAME`), ha megadta.
     *
     * A Google minden exportba beleírja — a #157-ben megadott minta-naptáré
     * „Szent József templom - Miserend". Ettől a szerkesztőnek nem kell nevet
     * kitalálnia ahhoz, hogy több naptár közt eligazodjon.
     */
    public static function calendarNameFromIcs(string $icsContent): ?string {
        if (!preg_match('/^X-WR-CALNAME(?:;[^:]*)?:(.*)$/im', $icsContent, $m)) {
            return null;
        }

        $nev = \IcalEventProperties::unescapeText($m[1]);

        return ($nev ?? '') === '' ? null : mb_substr($nev, 0, 255);
    }

    /** @return string[] */
    private static function resolveHostIps(string $host): array {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = gethostbynamel($host);
        return $ips === false ? [] : array_values(array_unique($ips));
    }

    /**
     * Custom iCalendar parser - extracts VEVENT blocks and their properties
     * Returns array of event objects with SUMMARY, DTSTART, DTEND, DURATION, RRULE properties
     *
     * A sorozatok EXDATE-jében az egyenként módosított alkalmak is benne vannak,
     * l. excludeOverriddenOccurrences().
     */
    private static function parseIcsEvents($icsContent) {
        $events = [];
        
        // Split by VEVENT blocks
        $pattern = '/BEGIN:VEVENT\s*(.*?)\s*END:VEVENT/is';
        if (!preg_match_all($pattern, $icsContent, $matches)) {
            return [];
        }
        
        foreach ($matches[1] as $eventData) {
            // RFC 5545 line unfolding: a line starting with space/tab continues the previous one.
            $eventData = preg_replace("/\r?\n[ \t]/", '', $eventData);
            $event = (object) [
                'SUMMARY' => null,
                'DTSTART' => null,
                'DTEND' => null,
                'DURATION' => null,
                'RRULE' => null,
                'EXDATES' => [],  // To store EXDATE values if needed in the future
                // #723: az esemény utolsó VALÓDI módosítása. Ebből lesz a templom
                // frissesség-dátuma. Szándékosan NEM a DTSTAMP: azt a Google az
                // exportáláskor tölti ki, tehát minden lekérésnél mai — attól minden
                // naptár örökké "frissnek" látszana, akkor is, ha évek óta hozzá se nyúltak.
                'LAST-MODIFIED' => null,
                // #157: amit eddig eldobtunk.
                'SUMMARY_LANGUAGE' => null,
                'LOCATION' => null,
                'DESCRIPTION' => null,
                'GEO' => null,
                'STATUS' => null,
                // A sorozat egyetlen módosított alkalmánál: melyik sorozat, melyik alkalma.
                'UID' => null,
                'RECURRENCE-ID' => null,
            ];
            
            /*
             * EXDATE: paraméter nélkül is jöhet (`EXDATE:20260104T090000Z`), és egy sorban
             * több értéket is hozhat, vesszővel (RFC 5545 3.8.5.1). Eddig csak a
             * paraméteres sor jött át: a paraméter nélkülit a minta nem fogta meg, a
             * vesszős értéklistát pedig az `extractExDates()` egy dátumnak olvasta, és a
             * kivétele az egész naptár importját leállította. Értékenként egy elemet adok
             * tovább, a sor paramétereivel (`TZID=Europe/Budapest:20241222T183000`).
             */
            if (preg_match_all('/^EXDATE((?:;(?:"[^"\r\n]*"|[^":\r\n])*)?):(.*)$/im', $eventData, $exdateMatches, PREG_SET_ORDER)) {
                foreach ($exdateMatches as $m) {
                    $parameterek = ltrim($m[1], ';');
                    foreach (explode(',', $m[2]) as $ertek) {
                        $ertek = trim($ertek);
                        if ($ertek !== '') {
                            $event->EXDATE[] = $parameterek !== '' ? $parameterek . ':' . $ertek : $ertek;
                        }
                    }
                }
            }

            /*
             * #157: a SUMMARY-nak LEHETNEK paraméterei (RFC 5545), és van is: a
             * `SUMMARY;LANGUAGE=en:Holy Mass` alak korábban egyáltalán NEM illeszkedett,
             * tehát az ilyen bejegyzés címe elveszett, és „External Calendar Event"
             * néven jött be.
             *
             * A `\,` visszafejtése is hibás volt: `', -'`-ra cserélte, tehát minden
             * escape-elt vesszős címbe beszúrt egy fölösleges kötőjelet. A
             * minta-naptárban ez 100+ misét érint („P. Elek, - gyóntat: -").
             */
            if (preg_match('/^SUMMARY(;[^:]*)?:(.*)$/im', $eventData, $m)) {
                $event->SUMMARY = \IcalEventProperties::unescapeText($m[2]);
                if (($m[1] ?? '') !== '' && preg_match('/LANGUAGE=([^;:]+)/i', $m[1], $lang)) {
                    $event->SUMMARY_LANGUAGE = trim($lang[1]);
                }
            }

            // #157: a helyszín, a leírás, a koordináta és az állapot — mind eldobva eddig.
            if (preg_match('/^LOCATION(?:;[^:]*)?:(.*)$/im', $eventData, $m)) {
                $event->LOCATION = \IcalEventProperties::unescapeText($m[1]);
            }
            if (preg_match('/^DESCRIPTION(?:;[^:]*)?:(.*)$/im', $eventData, $m)) {
                $event->DESCRIPTION = \IcalEventProperties::unescapeText($m[1]);
            }
            if (preg_match('/^GEO(?:;[^:]*)?:(.*)$/im', $eventData, $m)) {
                $event->GEO = trim($m[1]);
            }
            if (preg_match('/^STATUS(?:;[^:]*)?:(.*)$/im', $eventData, $m)) {
                $event->STATUS = trim($m[1]);
            }
            
            // Parse DTSTART
            if (preg_match('/^DTSTART(?:;|:)(.*)$/im', $eventData, $m)) {
                $event->DTSTART = trim($m[1]);
            }
            
            // Parse DTEND
            if (preg_match('/^DTEND(?:;|:)(.*)$/im', $eventData, $m)) {
                $event->DTEND = trim($m[1]);
            }
            
            // Parse DURATION
            if (preg_match('/^DURATION\s*:\s*(.*)$/im', $eventData, $m)) {
                $event->DURATION = trim($m[1]);
            }
            
            // Parse RRULE
            if (preg_match('/^RRULE\s*:\s*(.*)$/im', $eventData, $m)) {
                $event->RRULE = trim($m[1]);
            }

            // Parse LAST-MODIFIED (#723)
            if (preg_match('/^LAST-MODIFIED(?:;|:)(.*)$/im', $eventData, $m)) {
                $event->{'LAST-MODIFIED'} = trim($m[1]);
            }

            if (preg_match('/^UID(?:;[^:]*)?:(.*)$/im', $eventData, $m)) {
                $event->UID = trim($m[1]);
            }
            if (preg_match('/^RECURRENCE-ID(?:;|:)(.*)$/im', $eventData, $m)) {
                $event->{'RECURRENCE-ID'} = trim($m[1]);
            }

            $events[] = $event;
        }

        self::excludeOverriddenOccurrences($events);

        return $events;
    }

    /**
     * A sorozatból kiveszi azokat az alkalmakat, amelyeket a feed egyenként módosított.
     *
     * Ha a plébánia egy ismétlődő mise egyetlen alkalmát teszi át vagy írja át, a feedben a
     * sorozat változatlan marad, és mellé kerül egy azonos UID-ű esemény, amelynek a
     * `RECURRENCE-ID`-je a kiváltott alkalom EREDETI kezdete (RFC 5545 3.8.4.4). Enélkül a
     * régi és az új időpont is misének látszana. A kiváltott alkalom ezért a sorozat
     * kizárt napjai közé kerül; a módosított alkalom a saját eseményéből lesz mise, vagy ha
     * lemondták, semmi.
     *
     * Külön kör a beolvasás után, mert a módosítás a sorozat előtt is állhat a fájlban.
     *
     * @param object[] $events
     */
    private static function excludeOverriddenOccurrences(array $events): void {
        $kivaltott = [];
        foreach ($events as $event) {
            if ($event->UID === null || $event->{'RECURRENCE-ID'} === null) {
                continue;
            }
            try {
                // Zóna nélküli helyi idő. A nyers értékből az extractExDates() a saját zónája
                // szerinti napot venné, ami éjfél körül nem a mi napunk.
                $eredeti = self::parseIcsDateTime($event->{'RECURRENCE-ID'});
            } catch (\Exception $e) {
                // Egy olvashatatlan érték miatt ne álljon le a naptár: a sorozat egészben marad.
                error_log('[miserend] ExternalCalendarImporter: ' . $event->UID . ': olvashatatlan RECURRENCE-ID: '
                    . $event->{'RECURRENCE-ID'});
                continue;
            }
            $kivaltott[$event->UID][] = str_replace(['-', ':'], '', $eredeti);
        }

        foreach ($events as $event) {
            if ($event->UID === null || $event->{'RECURRENCE-ID'} !== null) {
                continue;
            }
            foreach ($kivaltott[$event->UID] ?? [] as $alkalom) {
                $event->EXDATE[] = $alkalom;
            }
        }
    }

    /**
     * #765: az RRULE `BYDAY` értékének feldolgozása (RFC 5545).
     *
     * Alakja vesszős lista, elemenként opcionális előjeles sorszámmal:
     *   `SU,MO`      → minden vasárnap és hétfő
     *   `2SU`        → minden hónap 2. vasárnapja
     *   `-1FR`       → a hónap utolsó péntekje
     *   `1FR,1SA`    → a hónap első péntekje ÉS első szombatja
     *
     * Elemenként adom vissza a napot és a sorszámát. Az elemek sorszáma eltérhet
     * (`2TH,4TH`), a tárolható alakra a normalizeRRule() hozza őket.
     *
     * @return array<int, array{nap: string, sorszam: int|null}>|null null: nem értelmezhető
     */
    public static function parseByDay(string $value): ?array
    {
        $elemek = [];

        foreach (explode(',', $value) as $elem) {
            $elem = trim($elem);
            if ($elem === '' || !preg_match('/^([+-]?\d{1,2})?(SU|MO|TU|WE|TH|FR|SA)$/i', $elem, $m)) {
                return null;
            }
            $par = [
                'nap' => strtoupper($m[2]),
                'sorszam' => ($m[1] ?? '') !== '' ? (int) $m[1] : null,
            ];
            if (!in_array($par, $elemek, true)) {
                $elemek[] = $par;
            }
        }

        return $elemek === [] ? null : $elemek;
    }

    /** A hét napjai hétfőtől, ahogy a szerver (ISO-hét) számolja őket. */
    private const HET_NAPJAI = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** A hónap n-edik napjai, amiket a SimpleRRule ismer (a többinél kivételt dob). */
    private const HAVI_SORSZAMOK = [1, 2, 3, 4, 5, -1];

    /**
     * #990: a külső naptár szabálya olyan alakban, amit a szerver és a naptár UGYANÚGY bont ki.
     *
     * A tárolt szabályt a szerveren a `SimpleRRule` bontja ki (misék indexe, keresés, API), a
     * weboldal naptárában az rrule.js, az iCal- és az sqlite-exportét pedig a fogyasztó, mindkettő
     * az RFC 5545 szerint. A kettő a szerkesztő alakjain egyezik: heti napok, illetve a hónap
     * n-edik X napja (`byweekday` EGY nappal és `bysetpos`). Az import eddig ezen kívül is
     * nyersen tárolt, és a két oldal mást mutatott:
     *  - `BYDAY=1FR,1SA` (első péntek és első szombat) `bysetpos: 1, byweekday: [FR, SA]` lett;
     *    a szerver naponként veszi az elsőt (havonta kettő), az rrule.js a két nap közül a
     *    hónap legelsőjét (havonta egy);
     *  - a `BYDAY=2TH,4TH`-t elutasította, a sorozatból egy alkalom maradt;
     *  - `FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU` (október utolsó vasárnapja): a szerver éves ága a
     *    BYDAY-t nem nézi, a napot a kezdésből veszi, és csak a kezdéstől számított három évet
     *    bontja ki, így a régi éves bejegyzésből idén semmi sem lesz;
     *  - a `BYMONTH` és a `BYSETPOS` stringként ment: a `"10"` hónapra az rrule.js semmit nem
     *    talál, a `"-1"` pozíción elhasal; a `-2`-es pozíción a SimpleRRule dob kivételt.
     *
     * Ami pontos megfelelővel átírható, azt átírom: a több napos vagy több sorszámos havi
     * szabályt napra és sorszámra bontom (egy eseményből több mise lesz), az éves szabályt
     * 12 havonta ismétlődő havira cserélem. Amire nincs pontos megfelelő, azt elutasítom.
     *
     * @param string $rrule   az RRULE értéke, pl. `FREQ=MONTHLY;BYDAY=1FR,1SA`
     * @param string $dtstart a kezdés ISO alakban (`parseIcsDateTime()`)
     * @return array<int, array<string, mixed>> a tárolandó szabályok, legalább egy
     * @throws \InvalidArgumentException ha nincs pontos megfelelő; az üzenet az ok
     */
    public static function normalizeRRule(string $rrule, string $dtstart): array
    {
        $reszek = [];
        foreach (explode(';', trim($rrule)) as $resz) {
            if (trim($resz) === '') {
                continue;
            }
            $kulcsErtek = explode('=', $resz, 2);
            if (count($kulcsErtek) !== 2 || trim($kulcsErtek[1]) === '') {
                throw new \InvalidArgumentException("értelmezhetetlen rész: $resz");
            }
            $reszek[strtoupper(trim($kulcsErtek[0]))] = strtoupper(trim($kulcsErtek[1]));
        }

        // BYMONTHDAY, BYWEEKNO, BYYEARDAY, BYHOUR…: a szerver vagy nem nézi, vagy elhasal rajta.
        $ismeretlen = array_diff(array_keys($reszek), ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'BYMONTH', 'BYSETPOS', 'WKST']);
        if ($ismeretlen !== []) {
            throw new \InvalidArgumentException('nem támogatott rész: ' . implode(', ', $ismeretlen));
        }

        $freq = strtolower($reszek['FREQ'] ?? '');
        if (!in_array($freq, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            throw new \InvalidArgumentException('nem támogatott gyakoriság: ' . ($reszek['FREQ'] ?? 'nincs'));
        }

        $interval = isset($reszek['INTERVAL']) ? self::pozitivEgesz($reszek['INTERVAL'], 'INTERVAL') : 1;
        $count = isset($reszek['COUNT']) ? self::pozitivEgesz($reszek['COUNT'], 'COUNT') : null;
        $honapok = isset($reszek['BYMONTH']) ? self::egeszLista($reszek['BYMONTH'], 'BYMONTH') : [];
        $poziciok = isset($reszek['BYSETPOS']) ? self::egeszLista($reszek['BYSETPOS'], 'BYSETPOS') : [];
        $napok = [];
        if (isset($reszek['BYDAY'])) {
            $napok = self::parseByDay($reszek['BYDAY']);
            if ($napok === null) {
                throw new \InvalidArgumentException('értelmezhetetlen BYDAY: ' . $reszek['BYDAY']);
            }
        }

        // Egész számok, nem stringek: az rrule.js a `"10"` hónapot és a `"-1"` pozíciót nem érti.
        $alap = ['freq' => $freq];
        if ($interval > 1) {
            $alap['interval'] = $interval;
        }
        if ($count !== null) {
            $alap['count'] = $count;
        }
        if (isset($reszek['UNTIL'])) {
            $alap['until'] = self::parseIcsDateTime($reszek['UNTIL']);
        }

        if ($freq === 'daily' || $freq === 'weekly') {
            if ($honapok !== [] || $poziciok !== []) {
                throw new \InvalidArgumentException('a napi és a heti szabály BYMONTH-ját és BYSETPOS-át a szerver nem nézi');
            }
            if (array_filter($napok, static fn(array $n): bool => $n['sorszam'] !== null) !== []) {
                throw new \InvalidArgumentException('sorszámos nap napi vagy heti szabályban');
            }
            if ($napok !== []) {
                // Hétfőtől vasárnapig: a szerver ebben a sorrendben számolja a COUNT-ot a héten belül.
                $kodok = array_column($napok, 'nap');
                usort($kodok, static fn(string $a, string $b): int =>
                    array_search($a, self::HET_NAPJAI, true) <=> array_search($b, self::HET_NAPJAI, true));
                $alap['byweekday'] = $kodok;
            }
            // A hét kezdete csak a több hetente, több napon ismétlődő szabálynál számít. A szerver
            // hétfőtől számol; a naptárnak megmondjuk, különben a saját (vasárnapi) hétkezdetét veszi.
            if ($freq === 'weekly' && $interval > 1 && count($napok) > 1) {
                $wkst = $reszek['WKST'] ?? 'MO';
                // Vasárnapi hétkezdet csak akkor ad más hetet, ha a vasárnap is a napok közt van.
                if ($wkst !== 'MO' && !($wkst === 'SU' && !in_array('SU', $kodok, true))) {
                    throw new \InvalidArgumentException("WKST=$wkst: a szerver a hetet hétfőtől számolja");
                }
                $alap['wkst'] = 'MO';
            }
            $alap['dtstart'] = $dtstart;

            return [$alap];
        }

        if ($freq === 'yearly') {
            // Az éves szabály 12 havonta ismétlődő havi lesz, a kezdés hónapjában. A szerver havi
            // ága minden évre kibontja, és ismeri a hónap n-edik napját; az éves nem.
            $honap = (int) \Carbon\Carbon::parse($dtstart)->month;
            if ($honapok !== [] && $honapok !== [$honap]) {
                throw new \InvalidArgumentException('az éves szabály hónapja (BYMONTH) nem a kezdés hónapja');
            }
            if ($napok !== [] && $honapok === []) {
                throw new \InvalidArgumentException('éves szabály BYDAY-jel, BYMONTH nélkül (az év n-edik napja)');
            }
            $alap['freq'] = 'monthly';
            $alap['interval'] = 12 * $interval;
            $alap['bymonth'] = [$honap];
        } elseif ($honapok !== []) {
            throw new \InvalidArgumentException('a havi szabály BYMONTH-ját a szerver nem nézi');
        }

        if ($napok === []) {
            if ($poziciok !== []) {
                throw new \InvalidArgumentException('BYSETPOS BYDAY nélkül');
            }
            $alap['dtstart'] = $dtstart;

            return [$alap];
        }

        $sorszamos = array_filter($napok, static fn(array $n): bool => $n['sorszam'] !== null);
        if (count($sorszamos) === count($napok)) {
            if ($poziciok !== []) {
                throw new \InvalidArgumentException('BYSETPOS sorszámos BYDAY mellett');
            }
            $parok = $napok;
        } elseif ($sorszamos === []) {
            if ($poziciok === []) {
                throw new \InvalidArgumentException('a hónap minden ' . implode(', ', array_column($napok, 'nap')) . ' napja');
            }
            if (count($napok) > 1) {
                // Pl. `BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1`: a hónap utolsó hétköznapja. A szerver
                // naponként venné az utolsót, ennek nincs napokra bontott megfelelője.
                throw new \InvalidArgumentException('BYSETPOS több nap közös sorából');
            }
            $parok = array_map(static fn(int $p): array => ['nap' => $napok[0]['nap'], 'sorszam' => $p], $poziciok);
        } else {
            throw new \InvalidArgumentException('sorszámos és sorszám nélküli nap vegyesen');
        }

        foreach ($parok as $par) {
            if (!in_array($par['sorszam'], self::HAVI_SORSZAMOK, true)) {
                throw new \InvalidArgumentException('a hónap ' . $par['sorszam'] . '. ' . $par['nap'] . ' napja: a szerver csak az 1–5. és az utolsót ismeri');
            }
        }
        if (count($parok) > 1 && $count !== null) {
            throw new \InvalidArgumentException('COUNT mellett nem bonthatom több szabályra');
        }

        $szabalyok = [];
        foreach ($parok as $par) {
            $szabalyok[] = $alap + [
                'byweekday' => [$par['nap']],
                'bysetpos' => $par['sorszam'],
                'dtstart' => $dtstart,
            ];
        }

        return $szabalyok;
    }

    private static function pozitivEgesz(string $ertek, string $kulcs): int
    {
        if (!preg_match('/^\d{1,4}$/', $ertek) || (int) $ertek < 1) {
            throw new \InvalidArgumentException("$kulcs nem pozitív egész: $ertek");
        }

        return (int) $ertek;
    }

    /** @return int[] */
    private static function egeszLista(string $ertek, string $kulcs): array
    {
        $lista = [];
        foreach (explode(',', $ertek) as $elem) {
            if (!preg_match('/^[+-]?\d{1,3}$/', trim($elem))) {
                throw new \InvalidArgumentException("$kulcs nem egész szám: $ertek");
            }
            $lista[] = (int) trim($elem);
        }

        return array_values(array_unique($lista));
    }

    /**
     * #756: a `cal_masses.title` varchar(255) — a hosszabb SUMMARY-tól az import
     * elhasalt („Data too long"). Élő eset a templom/282 gyászmise-bejegyzése, ami a
     * teljes gyászjelentést beleírta a címbe (~430 karakter).
     *
     * Nem az egész eseményt dobjuk el egy hosszú cím miatt: levágjuk. Szóhatáron,
     * hogy ne maradjon csonka szó, és többájtos-biztosan (mb_*), különben egy
     * kettévágott ékezetes karakter érvénytelen UTF-8-at adna.
     *
     * A `comment` mezőbe NEM tehetjük át a maradékot: azt az IMPORT_MARKER foglalja,
     * és pontos egyezéssel dolgozik a `replaceAll()` törlése és az `isImported()` is.
     */
    private const TITLE_MAX_LENGTH = 255;

    public static function trimSummary(string $summary): string {
        // Az iCal SUMMARY tartalmazhat sortörést és folytatósort; egy sorba hozzuk.
        $summary = trim(preg_replace('/\s+/u', ' ', $summary) ?? $summary);

        if (mb_strlen($summary) <= self::TITLE_MAX_LENGTH) {
            return $summary;
        }

        $cut = mb_substr($summary, 0, self::TITLE_MAX_LENGTH - 1);

        // Csak akkor vágunk vissza szóhatárig, ha nem veszítjük el a cím felét.
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > (int)(self::TITLE_MAX_LENGTH / 2)) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " ,;:-–—") . '…';
    }

    /**
     * Convert iCalendar VEVENT to CalMass objects
     *
     * Egy eseményből általában egy mise lesz. Ha az ismétlődését több szabályra kell
     * bontani (l. normalizeRRule()), akkor szabályonként egy, minden más mezőjük azonos.
     * Az elmaradást jelző eseményből egy sem.
     *
     * @return \Eloquent\CalMass[]
     */
    private static function createCalMassesFromEvent($event, $churchId, ?int $calendarId = null): array {

        $summary = isset($event->SUMMARY) ? (string)$event->SUMMARY : 'External Calendar Event';

        /*
         * #157: ami épp azt mondja, hogy NINCS alkalom, az nem alkalom.
         *
         * A minta-naptárban 17 ilyen van („NINCS Szentmise", „ELMARAD! Szentségimádás").
         * Ezeket eddig miseként vettük fel, tehát a miserend PONT AZ ELLENKEZŐJÉT
         * állította annak, amit a naptár gazdája kiírt — és épp azon a napon, amikor a
         * hívő hiába megy el.
         */
        if (\IcalEventProperties::isCancelled($summary, $event->STATUS ?? null)) {
            return [];
        }
        $startDate = self::extractStartDate($event);
        $duration = self::extractDuration($event);
        $rrules = [null];

        if($event->RRULE) {
            try {
                $rrules = self::normalizeRRule((string) $event->RRULE, $startDate);
            } catch (\Exception $e) {
                /*
                 * #990: a nem átvehető szabályból nem lesz rossz napokra eső sorozat. Az
                 * esemény az első alkalmával kerül be, ahogy eddig is minden elutasított
                 * szabálynál. A kimenet a hosztról ütemezett cronnál elvész, ezért a
                 * szerver-naplóba is írom.
                 */
                $uzenet = "templom #$churchId, „" . self::trimSummary($summary) . "”: az ismétlődést nem veszem át ("
                    . $e->getMessage() . '), csak az első alkalmat. RRULE:' . $event->RRULE;
                echo "  ⚠ " . htmlspecialchars($uzenet) . "<br>\n";
                error_log('[miserend] ExternalCalendarImporter: ' . $uzenet);
                $rrules = [null];
            }
        }

        if(!empty($event->EXDATE)) {
            $exdates = self::extractExDates($event);
        }

        // Ismétlődés nélkül (pl. át nem vehető szabálynál) egyetlen alkalom van. Ha a feed
        // épp azt zárta ki vagy váltotta ki, nem marad belőle mise.
        if ($rrules === [null] && in_array(substr($startDate, 0, 10), $exdates ?? [], true)) {
            return [];
        }

        $title = self::trimSummary($summary);
        if ($title !== trim(preg_replace('/\s+/u', ' ', $summary) ?? $summary)) {
            // A vágás nem hiba, de nem is némán történik: a naptár gazdája így
            // megtudja, hogy a bejegyzés címe hosszabb, mint amit meg tudunk jeleníteni.
            echo "  ⚠ A cím túl hosszú volt, levágtam: " . htmlspecialchars($title) . "<br>\n";
        }

        $geo = \IcalEventProperties::parseGeo($event->GEO ?? null);

        $mezok = [
            'church_id' => $churchId,
            'external_calendar_id' => $calendarId,
            'title' => $title,
            'start_date' => $startDate,
            'exdate' => !empty($exdates) ? $exdates : null,
            'duration' => $duration,
            // #157: eddig mindkettő be volt drótozva. A nyelvet a szabványos
            // `LANGUAGE=` paraméter, ennek híján a cím adja; a rítust a cím.
            'rite' => \IcalEventProperties::detectRite($summary),
            'lang' => \IcalEventProperties::detectLanguage($summary, $event->SUMMARY_LANGUAGE ?? null),
            'types' => \IcalEventProperties::detectTypes($summary),
            'period_id' => null,  // External calendars don't belong to periods
            /*
             * #157: a `comment` felszabadult — a tulajdonost mostantól az
             * `external_calendar_id` mondja meg, nem ez a szövegkonstans. Így a
             * naptár LEÍRÁSA is átjön, ahogy borazslo kérte.
             *
             * Naptár-azonosító NÉLKÜL viszont semmi nem kötné a misét a forrásához:
             * a szinkron nem tudná többé kicserélni, a szerkesztő pedig engedné
             * szerkeszteni. Ilyenkor marad a régi jelölés — a leírás árán, mert az
             * azonosíthatóság a fontosabb.
             */
            'comment' => $calendarId === null ? self::IMPORT_MARKER : ($event->DESCRIPTION ?? ''),
            // A helyszínt a #431 óta tudja a mise; az iCal `LOCATION`-je pont ez.
            'location_name' => ($event->LOCATION ?? '') !== '' ? $event->LOCATION : null,
            'location_lat' => $geo['lat'] ?? null,
            'location_lon' => $geo['lon'] ?? null,
        ];

        return array_map(
            static fn(?array $rrule): \Eloquent\CalMass => \Eloquent\CalMass::make(['rrule' => $rrule] + $mezok),
            $rrules
        );
    }

    /**
     * Extract EXDATE from iCalendar event
     * Returns array of ISO 8601 datetime strings
     */
    private static function extractExDates($event) {
        if (!isset($event->EXDATE)) {
            return [];
        }

        $exdates = [];
        foreach ($event->EXDATE as $exdate) {            
            try {
                $exdate = trim($exdate);

                // If format contains TZID=Zone:YYYYMMDDTHHMM[SS]
                if (preg_match('/TZID=([^:;]+):(.+)$/i', $exdate, $m)) {
                    $tzid = $m[1];
                    $dtStr = $m[2];

                    // Date-only (YYYYMMDD)
                    if (preg_match('/^\d{8}$/', $dtStr)) {
                        $exdates[] = substr($dtStr, 0, 4) . '-' . substr($dtStr, 4, 2) . '-' . substr($dtStr, 6, 2);
                        continue;
                    }

                    // If seconds missing (YYYYMMDDTHHMM), append seconds
                    if (preg_match('/^\d{8}T\d{4}$/', $dtStr)) {
                        $dtStr .= '00';
                    }

                    // Try to create DateTime in the given TZ and convert to UTC
                    $dt1 = \DateTime::createFromFormat('Ymd\THis', $dtStr, new \DateTimeZone($tzid));
                    $dt = \DateTime::createFromFormat('Ymd\THis', $dtStr);
                    if ($dt === false) {
                        // Fallback: try generic parser and take date part
                        $iso = self::parseIcsDateTime($dtStr);
                        $exdates[] = substr($iso, 0, 10);
                        continue;
                    }

                    $dt->setTimezone(new \DateTimeZone('UTC'));
                    $exdates[] = $dt->format('Y-m-d\TH:i:s');
                    $exdates[] = $dt1->format('Y-m-d\TH:i:s');
                    $exdates[] = $dt1->format('Y-m-d');
                    continue;
                }

                // No TZID present: parse normally and return date part (YYYY-MM-DD)
                $iso = self::parseIcsDateTime($exdate);
                $exdates[] = substr($iso, 0, 10);
            } catch (\Exception $e) {
                // Best-effort fallback: try generic parse and extract date, otherwise skip
                try {
                    $iso = self::parseIcsDateTime($exdate);
                    $exdates[] = substr($iso, 0, 10);
                } catch (\Exception $ignored) {
                    throw new \Exception("Failed to parse EXDATE: $exdate - " . $e->getMessage());
                }
            }
            $exdates[] = self::parseIcsDateTime($exdate);
        }
        return $exdates;
    }

    /**
     * Extract DTSTART from iCalendar event
     * Returns ISO 8601 datetime string
     */
    private static function extractStartDate($event) {
        if (!isset($event->DTSTART)) {
            throw new \Exception("DTSTART is missing from event: ".json_encode($event));
        }
        
        $dtstart = $event->DTSTART;
        // Parse iCalendar datetime format (YYYYMMDDTHHMMSS or YYYYMMDD)
        return self::parseIcsDateTime($dtstart);
    }

    /**
     * Extract DURATION or calculate from DTEND
     * Returns JSON: {"hours": int, "minutes": int}
     */
    private static function extractDuration($event) {
        try {
            // Try DURATION field first
            if (isset($event->DURATION)) {
                return self::parseDurationString($event->DURATION);
            }
            
            // Try DTSTART and DTEND
            if (isset($event->DTSTART) && isset($event->DTEND)) {
                $start = self::parseIcsDateTime($event->DTSTART);
                $end = self::parseIcsDateTime($event->DTEND);
                
                $startDt = new \DateTime($start);
                $endDt = new \DateTime($end);
                $diff = $endDt->diff($startDt);
                
                $hours = $diff->h + ($diff->days * 24);
                $minutes = $diff->i;
                return ['hours' => $hours, 'minutes' => $minutes];
            }
            
            // Default: 1 hour
            return ['hours' => 1, 'minutes' => 0];
        } catch (\Exception $e) {
            // On any duration parsing error, default to 1 hour
            return ['hours' => 1, 'minutes' => 0];
        }
    }

    /**
     * Szétválasztja egy iCalendar tulajdonság paramétereit az értékétől (RFC 5545 3.2).
     *
     * A hívók a `DTSTART`/`DTEND`/`EXDATE` sorok jobb oldalát adják át, ami bármennyi
     * paramétert hordozhat, tetszőleges sorrendben:
     *   TZID=Europe/Budapest:20221201T060000
     *   VALUE=DATE:20260326
     *   VALUE=DATE;TZID=Europe/Budapest:20260326
     * A parser eddig csak a TZID-t ismerte fel, minden más paramétert az értékbe
     * számolt bele — egyetlen egész napos esemény (`VALUE=DATE`) az egész naptár
     * importját megbuktatta.
     *
     * Csak akkor eszik paramétert, ha a sor tényleg `NEV=` alakkal kezdődik, így a
     * paraméter nélküli értékek (`20221201T060000`, `2026-12-23T23:59:00`) érintetlenek
     * maradnak — utóbbiban a `:` az időhöz tartozik, nem elválasztó.
     *
     * @return array{0: array<string,string>, 1: string} [paraméterek nagybetűs kulccsal, érték]
     */
    private static function splitIcsParameters($raw) {
        $params = [];
        $rest = trim((string) $raw);

        while (preg_match('/^([A-Za-z0-9-]+)=("[^"]*"|[^";:]*)([;:])(.*)$/s', $rest, $m)) {
            $params[strtoupper($m[1])] = trim($m[2], '"');
            $rest = $m[4];
            if ($m[3] === ':') {
                break;
            }
        }

        return [$params, trim($rest)];
    }

    /**
     * Parse iCalendar datetime string with support for property parameters
     * Handles formats like:
     * - TZID=Europe/Budapest:20221201T060000
     * - VALUE=DATE:20260326
     * - 20221201T060000
     * - 20221201T060000Z
     * - YYYY-MM-DDTHH:MM:SS
     *
     * Returns ISO 8601 datetime string in UTC (Y-m-d\TH:i:s format)
     */
    private static function parseIcsDateTime($dateStr) {
        $dateStr = trim($dateStr);

        [$params, $dtString] = self::splitIcsParameters($dateStr);
        $tzid = $params['TZID'] ?? null;

        // Handle date-only format (YYYYMMDD)
        if (strlen($dtString) == 8 && ctype_digit($dtString)) {
            $year = substr($dtString, 0, 4);
            $month = substr($dtString, 4, 2);
            $day = substr($dtString, 6, 2);
            
            // Create Carbon instance in the specified timezone or default to UTC
            try {
                if ($tzid) {
                    $carbon = \Carbon\Carbon::createFromFormat('Y-m-d', "$year-$month-$day", $tzid);
                    return $carbon->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i:s');
                } else {
                    return "$year-$month-$day" . "T00:00:00";
                }
            } catch (\Exception $e) {
                return "$year-$month-$day" . "T00:00:00";
            }
        }
        
        // Handle datetime format (YYYYMMDDTHHMMSS or YYYYMMDDTHHMMSSZ)
        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z)?$/', $dtString, $matches)) {
            $year = $matches[1];
            $month = $matches[2];
            $day = $matches[3];
            $hour = $matches[4];
            $minute = $matches[5];
            $second = $matches[6];
            
            try {
                // Create Carbon instance with the datetime string
                $dateTimeStr = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
                
                if ($tzid) {
                    // Create in the specified timezone and convert to UTC
                    $carbon = \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $dateTimeStr, $tzid);
                    return $carbon->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i:s');
                } elseif (!empty($matches[7])) {
                    $carbon = \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $dateTimeStr, 'UTC');
                    return $carbon->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i:s');
                } else {
                    // Floating local time: keep the wall-clock value in the application timezone.
                    $carbon = \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $dateTimeStr, 'Europe/Budapest');
                    return $carbon->format('Y-m-d\TH:i:s');
                }
            } catch (\Exception $e) {
                // Fallback: return formatted without timezone conversion
                return "$year-$month-$day" . "T$hour:$minute:$second";
            }
        }
        
        // If already in ISO 8601 format (YYYY-MM-DDTHH:MM:SS, optionally Z or ±HH:MM), parse and return in UTC
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+\-]\d{2}:\d{2})?$/', $dtString)) {
            try {
                $carbon = \Carbon\Carbon::parse($dtString);
                return $carbon->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i:s');
            } catch (\Exception $e) {
                return $dtString;
            }
        }
        
        // Fallback: try to parse with Carbon
        try {
            if ($tzid) {
                $carbon = \Carbon\Carbon::parse($dtString, $tzid);
                return $carbon->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i:s');
            } else {
                $carbon = \Carbon\Carbon::parse($dtString);
                return $carbon->setTimezone('Europe/Budapest')->format('Y-m-d\TH:i:s');
            }
        } catch (\Exception $e) {
            throw new \Exception("Unable to parse datetime: $dateStr - " . $e->getMessage());
        }
    }

    /**
     * Parse iCalendar duration string (e.g., "PT1H30M" means 1 hour 30 minutes)
     * Returns JSON: {"hours": int, "minutes": int}
     */
    private static function parseDurationString($durationStr) {
        $durationStr = trim($durationStr);
        
        // Initialize hours and minutes
        $hours = 0;
        $minutes = 0;
        
        // Parse ISO 8601 duration format: P[n]D[T[n]H[n]M[n]S]
        // Examples: PT1H, PT30M, PT1H30M, P1DT2H
        
        // Extract time part (after T)
        if (preg_match('/T(.+)/', $durationStr, $timeMatch)) {
            $timePart = $timeMatch[1];
            
            // Extract hours
            if (preg_match('/(\d+)H/', $timePart, $hMatch)) {
                $hours = (int)$hMatch[1];
            }
            
            // Extract minutes
            if (preg_match('/(\d+)M/', $timePart, $mMatch)) {
                $minutes = (int)$mMatch[1];
            }
        }
        
        // Extract days part (before T) and add to hours
        if (preg_match('/P(\d+)D/', $durationStr, $dMatch)) {
            $days = (int)$dMatch[1];
            $hours += $days * 24;
        }
        
        return ['hours' => $hours, 'minutes' => $minutes];
    }
}
