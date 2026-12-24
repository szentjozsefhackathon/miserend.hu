<?php

namespace Html;


class Cron extends Html {

    public $template = 'layout_empty.twig';

    public function __construct($path = false) {
        // Az őr áll legelöl: jogosulatlan kérésre semmi ne fusson, a registry-szinkron
        // (ami töröl is) sem.
        global $user;
        if (!self::mayRun(static::sapi(), $user)) {
            if (!headers_sent()) {
                http_response_code(403);
            }
            throw new \Exception('A cron webes indításához miserend jogú bejelentkezés kell.');
        }

        // Webről a jog sem elég: POST és CSRF-token kell. A `token` süti a felső szintű
        // GET-navigációval idegen oldalról is elmegy, így egy link vagy átirányítás az
        // admin nevében indított munkát. A /health gombjai tokenes POST-ot küldenek. A
        // parancssor nem küld tokent, rá ez nem vonatkozik.
        if (static::sapi() !== 'cli') {
            \Csrf::guard();
        }

        // A munkák kimenete külső forrásból jövő szöveget is visszaír, escapelés nélkül: a
        // naptár-feed nevét (X-WR-CALNAME) és URL-jét, az OSM url:miserend értékét, a
        // szentségimádás-oldal HTML-jét. HTML-oldalként ez tárolt XSS lenne az admin
        // munkamenetében, szövegként nem. Parancssorban (docker logs) nincs fejléc.
        if (static::sapi() !== 'cli' && !headers_sent()) {
            header('Content-Type: text/plain; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
        }

        set_time_limit('300');
        ini_set('memory_limit', '512M');

        // #638: az éles adatbázis nem futtatja újra az initdb seedet, ezért új cron-függvénynél
        // eddig kézzel kellett INSERT INTO-t nyomni. A registry (webapp/fajlok/crons.php)
        // hiányzó sorait itt vesszük fel; meglévőt nem módosít, nem töröl.
        // Deploy után célzottan is futtatható: `php index.php q=cron cron_init=1` (a deploy
        // így hívja). Böngészőből a /health futtató gombjai is lefuttatják, miserend joggal.
        $created = \Eloquent\Cron::init();
        foreach ($created as $job) {
            echo "Új cron felvéve: " . htmlspecialchars($job) . "<br>\n";
        }

        $healed = \Eloquent\Cron::healUnschedulable();
        foreach ($healed as $job) {
            echo "Ütemezhetővé tett cron (hiányzott a deadline_at): " . htmlspecialchars($job) . "<br>\n";
        }

        // #724: a registryből kivett munkák sorát is takarítjuk. Enélkül egy megszűnt
        // függvény sora örökre ottmarad, és minden esedékességnél hibát dob.
        $removed = \Eloquent\Cron::pruneRemoved();
        foreach ($removed as $job) {
            echo "Eltávolított cron (már nincs a registryben): " . htmlspecialchars($job) . "<br>\n";
        }

        if (\Request::Integer('cron_init')) {
            self::refreshSearchData();
            if ($created === [] && $healed === [] && $removed === []) {
                echo "Minden cron a helyén van, nem kellett újat felvenni.<br>\n";
            }
            return;
        }

        // Az updateMasses fél óráig is futhat (500 ezer liturgikus esemény), a hoszt
        // crontabja viszont 5 percenként kopogtat. Zár nélkül tehát 6-8 futás indult
        // egymásra: mindegyik megnövelte az attempts-et, egyik sem ért véget, és 10
        // fölött a scopeNextJobs 12 órára kizárta a munkát. A konténerbeli cron-loop
        // sorosan fut, ezért ott ez nem látszott — élesben viszont a hosztról ütemezünk.
        //
        // Az adatbázis-szintű zár azért jó ide, mert a hoszt-cron, a konténer-loop és a
        // böngészőből indított kézi futás mind ugyanahhoz a MySQL-hez megy, és a zár a
        // kapcsolat megszakadásakor magától elenged (nincs beragadó lockfile).
        if (!self::acquireLock()) {
            echo "Már fut egy cron-munka, ezt a kört kihagyom.<br>\n";
            return;
        }

        try {
            $this->run();
        } finally {
            self::releaseLock();
        }
    }

    /**
     * Indíthat-e cront ez a kérés?
     *
     * A parancssor mindig: a konténer cron-loop.sh-ja, a hoszt crontabja és a deploy
     * (`php index.php q=cron …`) így hív, bejelentkezés nélkül. Webről csak `miserend`
     * joggal. Eddig a `/index.php?q=cron&cron_id=<id>` bárkinek lefuttatta a munkát, a
     * nehezeket (SQLite-export, ES-újraindexelés) is, akárhányszor egymás után.
     *
     * A `cli-server` (a PHP beépített webszervere) nem parancssor: HTTP-kérést szolgál ki.
     */
    public static function mayRun(string $sapi, $user): bool {
        if ($sapi === 'cli') {
            return true;
        }
        return $user instanceof \User && $user->checkRole('miserend');
    }

    /** A futtató környezet. Külön metódus, hogy a teszt webes kérést is mérhessen. */
    protected static function sapi(): string {
        return PHP_SAPI;
    }

    private const LOCK_NAME = 'miserend_cron';

    /**
     * A cron zárja. A /josm kézi OSM-szinkronja is ezt veszi fel, hogy ne fusson egyszerre
     * az éjszakaival (l. Html\Josm).
     */
    public static function acquireLock(): bool {
        try {
            $row = \Illuminate\Database\Capsule\Manager::selectOne(
                'SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK_NAME]
            );
        } catch (\Throwable $e) {
            // Ha a zár nem kérhető, inkább fussunk le, mint hogy a cron néma legyen.
            error_log('[cron] a zár nem kérhető: ' . $e->getMessage());
            return true;
        }

        return (int) ($row->acquired ?? 0) === 1;
    }

    public static function releaseLock(): void {
        try {
            \Illuminate\Database\Capsule\Manager::selectOne(
                'SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]
            );
        } catch (\Throwable $e) {
            error_log('[cron] a zár elengedése nem sikerült: ' . $e->getMessage());
        }
    }

    private function run(): void {
        if ($jobId = \Request::Integer('cron_id')) {
            $nextjob = \Eloquent\Cron::find($jobId);
        } else {
            // A legrégebben esedékes munka, amelyiknek most nyitva van az ablaka.
            $nextjob = \Eloquent\Cron::nextDue();
        }
        if (!$nextjob) return;
		
		$job = $nextjob;
        $job->attempts++;
        $job->save();
        $start = microtime(true);
        try {
            $this->runJob($job);
        } catch (\Throwable $exception) {
            // \Throwable, nem \Exception: a TypeError/Error a PHP 8-ban NEM \Exception,
            // ezért eddig átment ezen a catch-en, megölte az egész kérést, és a job
            // némán annyiban maradt — se hibaüzenet, se success. Így akadt el hónapokra
            // a \User::deleteNonActivatedUsers() is.
            $this->error = true;

            /*
             * A hiba eddig CSAK a kimenetre ment. A konténerbeli cron-loop ezt a
             * `docker logs`-ba fűzi, a hosztról ütemezett futásnál viszont a kimenet
             * jellemzően a semmibe megy — ott a bukás nyomtalanul eltűnt. A /health
             * annyit mutatott, hogy „soha nem futott le sikeresen", az OKÁT viszont
             * sehol nem lehetett megnézni. Ezért a szerver-naplóba is kiírjuk.
             */
            logThrowable('Cron ' . $job->class . '->' . $job->function . '()', $exception);

            echo "<strong>" . $job->class . "->" . $job->function . "() futtatása sikertelen.</strong>\n";
            $this->printExceptionVerbose($exception);
            // A következő próbálkozás a szokásos ritmus szerint jöjjön. Enélkül a bukott
            // munka „esedékes" maradt, minden kopogás újrapróbálta, és percek alatt
            // átlépte a 10-es korlátot — onnan pedig 12 órára kizárta magát.
            $job->backOff();
        }

        if (!isset($this->error)) {
            $job->success();
        }
        $elapsed = microtime(true) - $start;
        // A `%` egészre vár, az $elapsed viszont float: PHP 8.1 óta minden cron-futás
        // "Implicit conversion from float ... to int loses precision" figyelmeztetést
        // hagyott maga után. fmod()-dal ugyanaz az eredmény, zaj nélkül.
        $hours = (int) floor($elapsed / 3600);
        $minutes = (int) floor(fmod($elapsed, 3600) / 60);
        $seconds = $elapsed - ($hours * 3600) - ($minutes * 60);
        $s = round($seconds, 2);

        $parts = [];
        if ($hours > 0) $parts[] = $hours . ' hour' . ($hours > 1 ? 's' : '');
        if ($minutes > 0) $parts[] = $minutes . ' minute' . ($minutes > 1 ? 's' : '');
        $parts[] = $s . ' second' . ($s != 1 ? 's' : '');

        echo "Cron job " . $job->class . "->" . $job->function . "() completed in " . implode(' ', $parts) . ".<br>\n";
    }

    /**
     * Ha az új kód mást ír a keresőindexbe, mint ami benne van, az index és az app adatbázisa
     * a következő kopogásokkal frissül, nem a 6 órás és a napi ütem szerint.
     */
    private static function refreshSearchData(): void {
        // Az új kód a miseidőpontok szabályát is módosíthatta, ezért ez minden kiadásnál kell.
        \MassDateTable::markAllStale();
        try {
            if (!\ExternalApi\ElasticsearchApi::massIndexIsOutdated()) {
                return;
            }
            // Az app adatbázisa az indexből készül, ezért a második.
            \Eloquent\Cron::moveToFront([
                ['\ExternalApi\ElasticsearchApi', 'updateMasses'],
                ['\Api\Sqlite', 'cron'],
            ]);
            echo "A keresőindex elavult, az újraépítése a következő cron-futással indul.<br>\n";
        } catch (\Throwable $e) {
            // A deploy ettől nem állhat meg: legrosszabb esetben marad a szokásos ütem.
            logThrowable('A keresőindex ellenőrzése', $e);
            echo "A keresőindex állapotát nem sikerült megnézni, marad a szokásos ütem.<br>\n";
        }
    }

    function runJob($job) {
        $className = $job->class;
        $functionName = $job->function;
        if (class_exists($className)) {
            $object = new $className();
        } else {
            throw new \Exception("Class '$className' does not exists.");
        }
        if (method_exists($object, $functionName)) {
            // A `$logger`-t váró munkák (updateMasses és a pótindexelők) eddig nem kaptak
            // semmit, így a néma alapértelmezés minden sorukat elnyelte.
            if (\CronLog::acceptsLogger($object, $functionName)) {
                // A napló menet közben ír a kimenetre. Ha közben bezárják a böngészőt, a
                // PHP a következő kiírásnál leállítaná a munkát, egy félbehagyott
                // mise-újraindexelés pedig lyukat hagy az indexben. Fusson végig.
                ignore_user_abort(true);
                $log = \CronLog::forJob($className . '->' . $functionName . '()');
                try {
                    $object->$functionName(logger: $log);
                } finally {
                    $log->finish();
                }
            } else {
                $object->$functionName();
            }
        } else {
            throw new \Exception("Function " . $className . "->" . $functionName . "() does not exists.");
        }
    }
	    

}
