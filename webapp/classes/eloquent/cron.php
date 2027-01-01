<?php

namespace Eloquent;

class Cron extends \Illuminate\Database\Eloquent\Model {

    protected $fillable = array('class', 'function');

    /** @param int|null $now  időbélyeg (teszthez); null = most */
    public function success(?int $now = null) {
        $now = $now ?? time();
        $this->attempts = 0;
        $this->lastsuccess_at = date('Y-m-d H:i:s', $now);
        $this->renewDeadline($now);
        $this->save();
    }

    /** @param int|null $now  időbélyeg (teszthez); null = most */
    public function renewDeadline(?int $now = null) {
        $this->deadline_at = self::nextDeadline(
            (string) $this->frequency,
            $this->from,
            $this->until,
            $now ?? time()
        );
    }

    /**
     * A következő esedékesség egy most (`$now`) véget ért futás után.
     *
     * Ablak nélkül, és a napnál sűrűbb munkánál marad a „most + gyakoriság".
     *
     * A legalább napi, ABLAKOS munkánál viszont ez kúszott. A futtató ötpercenként
     * kopogtat, körönként egy munkát indít, a határidőt pedig a futás VÉGÉHEZ mértük.
     * A munka így mindig legalább egy kopogással a határideje után futott, a határidő
     * naponta legalább öt percet késett, és visszafelé soha nem mozdult. Amikor az ablak
     * végére ért, a munka kihagyott egy napot: élesben a szentségimádás-cron (2–5 óra)
     * határideje 04:52-re csúszott, és aznap nem futott le. A pontos napra célzó
     * emlékeztetők (búcsú 21, ünnep 14 nappal előtte) a kihagyott napon elvesznek.
     *
     * Ezért az ilyen munka a következő ablak ELEJÉRE kerül. A futás ahhoz az ablakhoz
     * tartozik, amelyik utoljára kezdődött (kézi futtatásnál is); a következő
     * esedékesség a gyakoriság utáni nap ablakának kezdete. Így a sorban állásra egész
     * ablaknyi idő marad, és a délutáni kézi futtatás sem tolja át a munkát a következő
     * éjszakán.
     *
     * Tiszta függvény, hogy rögzített órával tesztelhető legyen.
     */
    public static function nextDeadline(string $frequency, ?string $from, ?string $until, int $now): string {
        $mostPlusz = date('Y-m-d H:i:s', strtotime('+' . $frequency, $now));
        if (!self::hasWindow($from, $until)) {
            return $mostPlusz;
        }

        // Az ablak, amelyikhez ez a futás tartozik: amelyik utoljára kezdődött.
        $kezdet = strtotime(date('Y-m-d', $now) . ' ' . $from);
        if ($kezdet !== false && $kezdet > $now) {
            $kezdet = strtotime(date('Y-m-d', strtotime('-1 day', $now)) . ' ' . $from);
        }
        if ($kezdet === false) {
            return $mostPlusz;
        }
        $ablakNapja = strtotime(date('Y-m-d', $kezdet));

        // A napnál sűrűbb munka (15-20 perc) egy ablakban többször is fut; neki a
        // „most + gyakoriság" a jó ritmus, az ablak vége nem vesz el tőle napot.
        $celNap = strtotime('+' . $frequency, $ablakNapja);
        if ($celNap === false || $celNap < strtotime('+1 day', $ablakNapja)) {
            return $mostPlusz;
        }

        $horgony = strtotime(date('Y-m-d', $celNap) . ' ' . $from);
        if ($horgony === false || $horgony <= $now) {
            return $mostPlusz;
        }
        return date('Y-m-d H:i:s', $horgony);
    }

    /**
     * A sorrend a LEGRÉGEBBEN esedékes munkával kezdődik.
     *
     * Eddig `attempts ASC` volt az elsődleges rendezés, és ez kiéheztetett: a futtató
     * egy körben EGY munkát indít, tehát amelyik egyszer felhalmozott néhány próbálkozást,
     * az örökre a sor végére került, és csak akkor jutott szóhoz, ha épp semmi más nem
     * volt esedékes. Ezért állt élesben a \User::deleteNonActivatedUsers() 135 napja
     * (65 próbálkozás, egyetlen siker nélkül) — a hibái mellett a rendezés is fogva
     * tartotta.
     *
     * Az attempts már csak holtverseny-döntő: azonos esedékességnél a kevesebbszer
     * bukott munka megy előbb.
     */
    public function scopeNextJobs($query, ?int $now = null) {
        $now = $now ?? time();
        return $query->where('deadline_at', '<', date('Y-m-d H:i:s', $now))
                        ->where(function($query) use ($now) {
                            $query->where('attempts', '<', 10)
                            ->orWhere('updated_at', '<', date('Y-m-d H:i:s', strtotime('-12 hour', $now)));
                        })
                        ->orderBy('deadline_at', 'ASC')->orderBy('attempts', 'ASC');
    }

    /**
     * A következő futtatandó munka: a legrégebben esedékes azok közül, amelyeknek most
     * nyitva van az ablaka.
     *
     * Az ablakon kívül esedékessé vált munka (pl. 04:52-es határidő egy 5-kor záró
     * ablakban, ha addig nem jutott rá kopogás) esedékes marad, és a következő ablak
     * nyitásakor a régi határidejével kerül sorra. Nem marad ki végleg.
     *
     * Eddig a futtatóban (\Html\Cron) élt. Az óra azért paraméter, hogy rögzített
     * idővel tesztelhető legyen.
     */
    public static function nextDue(?int $now = null): ?self {
        $now = $now ?? time();
        foreach (self::nextJobs($now)->get() as $job) {
            if (self::isWithinWindow($job->from, $job->until, $now)) {
                return $job;
            }
        }
        return null;
    }

    /**
     * Nyitva van-e most a munka napi ablaka? Ablak nélkül mindig.
     *
     * A futtató régi feltétele (`strtotime($from) < time() && time() < strtotime($until)`)
     * az éjfélen átnyúló ablakot (pl. 22:00–02:00) soha nem találta nyitva, az ilyen
     * munka tehát soha nem futott. A /health elakadás-számítása (eligibleSecondsBetween)
     * már eddig is kezelte; a futtató most ugyanígy érti az ablakot. Fél ablak (csak
     * `from` vagy csak `until`) ott sem számít ablaknak.
     */
    public static function isWithinWindow(?string $from, ?string $until, int $now): bool {
        if (!self::hasWindow($from, $until)) {
            return true;
        }
        $nap = date('Y-m-d', $now);
        $kezd = strtotime($nap . ' ' . $from);
        $veg = strtotime($nap . ' ' . $until);
        if ($kezd === false || $veg === false) {
            return false;
        }
        if ($kezd < $veg) {
            return $kezd < $now && $now < $veg;
        }
        // Éjfélen átnyúló ablak: este a kezdet után, vagy hajnalban a vég előtt.
        return $kezd < $now || $now < $veg;
    }

    /**
     * Sikertelen futás után a következő esedékesség a szokásos ritmus szerint jön.
     *
     * A deadline_at eddig CSAK sikerre újult meg, tehát egy bukó munka örökre
     * "esedékes" maradt: minden kopogás újrapróbálta, az attempts percenként nőtt, és
     * 10 fölött 12 órára ki is zárta magát. A fenti, esedékesség szerinti rendezés
     * mellett ráadásul minden mást maga elé engedett volna — egy tartósan hibás munka
     * megbénította volna a többit.
     */
    public function backOff(?int $now = null): void {
        $this->renewDeadline($now);
        $this->save();
    }

    public function initialize() {
       return true;
    }

    /**
     * "Most esedékes" határidő. Szándékosan egy másodperccel korábbi: a scopeNextJobs
     * szigorú `deadline_at < NOW()`-ot vár, tehát a pontosan mostani időbélyeg még egy
     * teljes másodpercig nem esedékes.
     */
    private static function dueNow(): string {
        return date('Y-m-d H:i:s', time() - 1);
    }

    /**
     * Elakadt-e a munka? A /health eddig csak az attempts oszlopot színezte, de az egy
     * bukott futás után is pirosodik — így nem tűnt fel, hogy volt olyan cron, ami
     * hónapok óta nem futott le sikeresen (\User::deleteNonActivatedUsers 2026-03-27,
     * \ExternalApi\szentsegimadasApi 2025-12-31 óta).
     *
     * Szándékosan DB-független és statikus, hogy unit-tesztelhető legyen.
     *
     * @param  string|null $lastSuccessAt  a lastsuccess_at mező nyers értéke
     * @param  string      $frequency      strtotime-kompatibilis gyakoriság ('1 day', ...)
     * @param  int|null    $now            időbélyeg (teszthez); null = most
     * @return string|null                 az elakadás oka, vagy null ha rendben van
     */
    public static function stuckReason(
        ?string $lastSuccessAt,
        string $frequency,
        ?int $now = null,
        ?string $windowFrom = null,
        ?string $windowUntil = null
    ): ?string {
        $now = $now ?? time();

        // A régi sorokban a "soha" nem NULL-ként, hanem nulla-dátumként szerepel.
        $never = $lastSuccessAt === null
            || trim($lastSuccessAt) === ''
            || str_starts_with(trim($lastSuccessAt), '0000-00-00');
        if ($never) {
            return 'soha nem futott le sikeresen';
        }

        $last = strtotime($lastSuccessAt);
        if ($last === false) {
            return 'értelmezhetetlen lastsuccess_at: ' . $lastSuccessAt;
        }

        // A gyakoriságot másodpercre váltjuk: 'now +1 day' - 'now'. Ha a frequency
        // értelmezhetetlen, nem találgatunk, inkább nem jelzünk elakadást.
        $period = strtotime('+' . $frequency, $now);
        if ($period === false || $period <= $now) {
            return null;
        }
        $periodSeconds = $period - $now;

        /*
         * Csak azt az időt számoljuk, amikor a munka egyáltalán FUTHATOTT VOLNA.
         *
         * Sok munkának napi ablaka van (`from`–`until`, tipikusan 1am–6am). Az eltelt
         * nyers idő ilyennél félrevezet: egy 15 perces, 1–6 óra közti munkánál a
         * háromszoros türelem 45 perc, az ablak viszont reggel 6-kor bezár — vagyis
         * 6:45-től másnap hajnalig GARANTÁLTAN „elakadtnak" látszott, holott pontosan
         * a beállítás szerint viselkedett. Élesben ez naponta három hamis riasztást
         * jelentett, és pont az ilyen állandó piros teszi használhatatlanná a /health-et.
         */
        $elapsed = self::eligibleSecondsBetween($last, $now, $windowFrom, $windowUntil);
        if ($elapsed <= 3 * $periodSeconds) {
            return null;
        }

        $ablakos = self::hasWindow($windowFrom, $windowUntil) ? ' (az ablakán belül számolva)' : '';

        $days = (int) floor($elapsed / 86400);
        if ($days >= 1) {
            return $days . ' napja nem futott le sikeresen' . $ablakos;
        }
        return (int) floor($elapsed / 3600) . ' órája nem futott le sikeresen' . $ablakos;
    }

    private static function hasWindow(?string $from, ?string $until): bool {
        return trim((string) $from) !== '' && trim((string) $until) !== '';
    }

    /**
     * Mennyi FUTÁSRA ALKALMAS idő telt el két időpont között?
     *
     * Ablak nélkül a teljes eltelt idő. Napi ablaknál csak az átfedő szakaszok összege.
     * Az éjfélen átnyúló ablakot (pl. 22:00–02:00) is kezeli.
     *
     * Tiszta függvény, hogy tesztelhető legyen.
     */
    public static function eligibleSecondsBetween(int $from, int $to, ?string $windowFrom, ?string $windowUntil): int {
        if ($to <= $from) {
            return 0;
        }
        if (!self::hasWindow($windowFrom, $windowUntil)) {
            return $to - $from;
        }

        $osszeg = 0;
        // Egy nappal korábbról indulunk az éjfélen átnyúló ablak miatt.
        $nap = strtotime('-1 day', strtotime(date('Y-m-d', $from)));
        // Felső korlát, hogy egy évekkel korábbi lastsuccess se pörgesse végtelenbe.
        $maxNap = 400;

        while ($nap <= $to && $maxNap-- > 0) {
            $datum = date('Y-m-d', $nap);
            $kezd = strtotime($datum . ' ' . $windowFrom);
            $veg  = strtotime($datum . ' ' . $windowUntil);

            if ($kezd !== false && $veg !== false) {
                if ($veg <= $kezd) {
                    $veg = strtotime('+1 day', $veg);   // éjfélen átnyúló ablak
                }
                $also = max($kezd, $from);
                $felso = min($veg, $to);
                if ($felso > $also) {
                    $osszeg += $felso - $also;
                }
            }

            $nap = strtotime('+1 day', $nap);
        }

        return $osszeg;
    }

    /**
     * #638: az igényelt cron-munkák listája (webapp/fajlok/crons.php). Egyetlen forrás:
     * a MySQL-seed ezek után csak fejlesztői kezdőállapot, nem definíció.
     */
    public static function registry(): array {
        $file = PATH . 'fajlok/crons.php';
        if (!file_exists($file)) {
            return [];
        }
        $registry = require $file;
        return is_array($registry) ? $registry : [];
    }

    /**
     * #638: "van-e vagy nincs, és ha nincs, vedd fel" — általános, bárhonnan hívható.
     * A MEGLÉVŐ sort szándékosan nem módosítja: a lastsuccess_at/attempts előzmény és a
     * kézzel hangolt frequency az adatbázis dolga, nem a kódé.
     *
     * @return bool true, ha most jött létre a sor
     */
    public static function ensureRegistered(
        string $class,
        string $function,
        string $frequency = '1 day',
        ?string $from = null,
        ?string $until = null
    ): bool {
        // A régebbi sorok kettőzött backslash-sel is bekerülhettek — mindkettőt elfogadjuk.
        $exists = self::whereIn('class', array_unique([$class, str_replace('\\', '\\\\', $class)]))
            ->where('function', $function)
            ->exists();
        if ($exists) {
            return false;
        }

        $cron = new self();
        $cron->class = $class;
        $cron->function = $function;
        $cron->frequency = $frequency;
        $cron->from = $from;
        $cron->until = $until;
        $cron->attempts = 0;
        $cron->lastsuccess_at = null;
        // Azonnal esedékes: az új munka ne várjon egy teljes periódust az első futásra.
        $cron->deadline_at = self::dueNow();
        $cron->save();
        return true;
    }

    /**
     * A NULL deadline_at-es sorok soha nem kerülnek sorra: a scopeNextJobs
     * `deadline_at < NOW()` feltétele NULL-ra NULL-t ad, ami SQL-ben nem igaz. Egy ilyen
     * sor csak kézzel, cron_id-vel futtatható — ezért állt évek óta az éles
     * \Crons::rollPeriodYears() (deadline_at üres, lastsuccess_at üres, 31 próbálkozás).
     *
     * Csak azt bántja, aminek NINCS deadline-ja, tehát működő ütemezést nem tol el.
     *
     * @return string[] a most esedékessé tett munkák leírása
     */
    public static function healUnschedulable(): array {
        $healed = [];
        foreach (self::whereNull('deadline_at')->get() as $cron) {
            $cron->deadline_at = self::dueNow();
            $cron->save();
            $healed[] = $cron->class . '->' . $cron->function . '()';
        }
        return $healed;
    }

    /**
     * A munkákat a sor elejére teszi, a megadott sorrendben. A próbálkozásokat is nullázza,
     * különben a 12 órás kizárás visszatartaná azt, amelyik korábban sokszor elbukott.
     *
     * @param array<array{0:string, 1:string}> $jobs [osztály, függvény] párok
     */
    public static function moveToFront(array $jobs): void {
        $deadline = strtotime('-1 day');
        foreach ($jobs as [$class, $function]) {
            self::whereIn('class', [$class, str_replace('\\', '\\\\', $class)])
                ->where('function', $function)
                ->update(['deadline_at' => date('Y-m-d H:i:s', $deadline++), 'attempts' => 0]);
        }
    }

    /**
     * #638: deploy után futtatható — a registry hiányzó sorait felveszi, semmit nem
     * módosít és nem töröl. Így új cron-függvénynél nem kell kézzel INSERT INTO-zni.
     *
     * @return string[] a most felvett munkák leírása
     */
    public static function init(): array {
        $created = [];
        foreach (self::registry() as $job) {
            if (empty($job['class']) || empty($job['function'])) {
                continue;
            }
            $isNew = self::ensureRegistered(
                $job['class'],
                $job['function'],
                $job['frequency'] ?? '1 day',
                $job['from'] ?? null,
                $job['until'] ?? null
            );
            if ($isNew) {
                $created[] = $job['class'] . '->' . $job['function'] . '()';
            }
        }
        return $created;
    }

    /**
     * #724: a registryből KIVETT munkák sorát is el kell takarítani.
     *
     * Az init() csak felvesz, sosem töröl. Ha egy függvény megszűnik (mint a
     * `\Api\NearBy::cleanOldLogs()` a nearby.log megszüntetésekor), az éles adatbázisban
     * ottmarad a sora, a futtató pedig minden esedékességnél elhasal rajta:
     * "Function \Api\NearBy->cleanOldLogs() does not exists." — naponta, örökre.
     *
     * Ez a #638 elvének a másik fele: ha a registry az EGYETLEN forrás, akkor amit onnan
     * kivettünk, annak az adatbázisban sincs helye.
     *
     * Üres vagy olvashatatlan registrynél szándékosan nem törlünk semmit: egy hiányzó
     * fájl miatt nem szabad az összes ütemezést elveszíteni.
     *
     * @return string[] a most eltávolított munkák leírása
     */
    public static function pruneRemoved(): array {
        $wanted = [];
        foreach (self::registry() as $job) {
            if (empty($job['class']) || empty($job['function'])) {
                continue;
            }
            // A régebbi sorok kettőzött backslash-sel is bekerülhettek — mindkettő számít.
            foreach (array_unique([$job['class'], str_replace('\\', '\\\\', $job['class'])]) as $class) {
                $wanted[$class . '::' . $job['function']] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $removed = [];
        foreach (self::all() as $cron) {
            if (isset($wanted[$cron->class . '::' . $cron->function])) {
                continue;
            }
            $removed[] = $cron->class . '->' . $cron->function . '()';
            $cron->delete();
        }
        return $removed;
    }


    function run() {
        $className = $this->class;
        $functionName = $this->function;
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
        $this->success();
    }

}
