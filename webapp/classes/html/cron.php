<?php

namespace Html;


class Cron extends Html {

    public $template = 'layout_empty.twig';

    public function __construct($path = false) {
        set_time_limit('300');
        ini_set('memory_limit', '512M');

        // #638: az éles adatbázis nem futtatja újra az initdb seedet, ezért új cron-függvénynél
        // eddig kézzel kellett INSERT INTO-t nyomni. A registry (webapp/fajlok/crons.php)
        // hiányzó sorait itt vesszük fel; meglévőt nem módosít, nem töröl.
        // Deploy után célzottan is futtatható: /index.php?q=cron&cron_init=1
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

    private const LOCK_NAME = 'miserend_cron';

    private static function acquireLock(): bool {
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

    private static function releaseLock(): void {
        try {
            \Illuminate\Database\Capsule\Manager::selectOne(
                'SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]
            );
        } catch (\Throwable $e) {
            error_log('[cron] a zár elengedése nem sikerült: ' . $e->getMessage());
        }
    }

    /**
     * #1066: egy kör eddig egyetlen munkát futtatott, a hoszt crontabja pedig 5 percenként
     * kopog: óránként legfeljebb 12 munka. A hajnali 1–6 közti ablakban a registry ennél
     * többet kér, ezért élesben a 15 perces Email::sendQueued() kiszorult az ablakából, és
     * a sorban álló levelek a következő éjjelig vártak.
     *
     * Most egy kör addig visz, amíg van esedékes munka, de e keret után újat nem indít. A
     * futót nem szakítja meg. Ha egy munka átnyúlik a következő kopogásba, az a zár miatt
     * kihagyja a kört, és az attempts sem nő (l. CronOverlapTest).
     */
    private const ROUND_SECONDS = 240;

    /**
     * Webről (kézi futás a böngészőből) egy munka jár, mint eddig: a kérés ne lógjon
     * perceken át. Parancssorból (hoszt crontab, cron-loop.sh) a teljes keret.
     */
    protected function roundSeconds(): int {
        return PHP_SAPI === 'cli' ? self::ROUND_SECONDS : 0;
    }

    /** A memória felénél sem indítunk újat: a maradék a következő kopogással friss folyamatot kap. */
    private static function memoryIsRunningLow(): bool {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        return $limit > 0 && memory_get_usage(true) > $limit / 2;
    }

    private function run(): void {
        if ($jobId = \Request::Integer('cron_id')) {
            // Kézi futás: pontosan a kért munka, akkor is, ha nem esedékes.
            if ($job = \Eloquent\Cron::find($jobId)) {
                $this->runOne($job);
            }
            return;
        }

        $roundStart = microtime(true);
        $done = [];
        // Mindig a legrégebben esedékes munka, amelyiknek most nyitva van az ablaka.
        while ($job = \Eloquent\Cron::nextDue()) {
            // Siker és bukás után is előre lép a deadline_at, tehát egy munka nem jöhet
            // újra ugyanabban a körben. Ha mégis, álljunk meg, ne forogjunk körbe.
            if (isset($done[$job->id])) {
                break;
            }
            $done[$job->id] = true;

            $this->runOne($job);

            if (microtime(true) - $roundStart >= $this->roundSeconds() || self::memoryIsRunningLow()) {
                break;
            }
        }
    }

    private function runOne(\Eloquent\Cron $job): void {
        // Minden munka a saját 300 másodpercét kapja, mint amikor külön folyamat volt.
        set_time_limit(300);
        $failed = false;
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
            //
            // #1066: helyi jelző, nem a példány $this->error-ja: az a kör többi munkájára is
            // ráragadna, és azok sikerét sem írnánk be. Mást az a mező nem jelzett.
            $failed = true;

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

        if (!$failed) {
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
            $object->$functionName();
        } else {
            throw new \Exception("Function " . $className . "->" . $functionName . "() does not exists.");
        }
    }
	    

}
