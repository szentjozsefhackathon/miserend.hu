<?php

namespace Html\Ajax\Calendar;

use Eloquent\CalMass;
use Eloquent\CalModel;
use Eloquent\CalSuggestion;
use Eloquent\CalSuggestionPackage;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Log;


// A ?? azért kell, mert CLI-ből (teszt, cron) nincs REQUEST_METHOD, és a fájl
// betöltése önmagában figyelmeztetést dobott.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: POST, GET, OPTIONS, PUT, DELETE");
    header("Access-Control-Allow-Headers: Content-Type");
    http_response_code(200);
    exit();
}

header("Access-Control-Allow-Origin: *");

class Suggestions extends \Html\Ajax\Calendar\CalendarApi
{
    private bool $modify;

    public function __construct($path)
    {
        // #392: váratlan kivétel -> tiszta JSON hiba (nem HTML).
        try {
            $this->handle($path);
        } catch (\Throwable $e) {
            error_log('[calendar] ' . static::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->sendJsonError('Váratlan hiba a naptár-műveletben.', 500);
        }
    }

    private function handle($path)
    {
        if (empty($path[0])) {
            $this->sendJsonError('Nem megfelelő URL!', 400);
        }

        //ekkor konkrét javaslat elfogadás/elutasítás érkezik
        $this->modify = in_array($path[0], ['accept', 'reject']);

        if (empty($path[1])) {
            $this->sendJsonError('Hiányzó templom azonosító.', 400);
        }

        if (!$this->modify) {
            $this->tid = $path[1];

            $this->church = \Eloquent\Church::find($this->tid);
            if (!$this->church) {
                $this->sendJsonError('Nincs ilyen templom.', 404);
            }
        }

        switch ($_SERVER['REQUEST_METHOD']) {
            case 'GET':
                if ($this->modify) {
                    $this->sendJsonError('Method not allowed', 405);
                }
                // #592: a külső naptár léte önmagában nem tilthatja le a javaslatokat sem —
                // a templom kézzel felvitt miséihez továbbra is lehet javaslatot tenni.
                // Csak a konkrétan importált misékre vonatkozó műveleteket zárjuk ki (lásd lentebb).
                $this->church->append(['writeAccess']);

                if (!$this->church->writeAccess) {
                    $this->sendJsonError('Hiányzó jogosultság!', 403);
                }

                $churchId = $this->tid;

                $query = CalSuggestionPackage::where('church_id', $churchId);

                $filtered = $query->with('suggestions')->get()
                    ->map(fn($mass) => $mass->toArray())
                    ->values();

                $this->content = json_encode($filtered);
                break;
                
            case 'POST':

                if ($this->modify) {
                    //$path[0]: accept/reject, $path[1]: suggestion package ID
                    $input = json_decode(file_get_contents('php://input'), true);
                    $this->handleModifiedPost($path[0], $path[1], $input);
                } else {
                    $this->handleNewSuggestionPackage();
                }
                break;
                
            default:
                $this->sendJsonError('Method not allowed', 405);
        }
    }

    private function handleModifiedPost($operation, $id, $input): void {

        $package = CalSuggestionPackage::with('suggestions')->findOrFail($id);
        $churchId = $package->church_id;
        
        
        // Check if church has external calendar - $path[1] is package ID, get church ID from package
        $modifyChurch = \Eloquent\Church::find($churchId);
        if(!$modifyChurch) {
            $this->sendJsonError('Nincs ilyen templom: '.$churchId, 404);
        }

        // Az elfogadás/elutasítás ágán EDDIG SEMMILYEN jogosultság-ellenőrzés nem volt:
        // a `handle()` csak a GET-nél nézte a writeAccess-t. Bárki, bejelentkezés nélkül,
        // egyetlen POST-tal elfogadhatta vagy elutasíthatta bármelyik templom bármelyik
        // javaslatát — kipróbálva: sima curl, süti nélkül, HTTP 200, az állapot átállt.
        //
        // Ez egyben a megfigyelt tünetet is magyarázza: a kezelő „vendégként" jelent meg,
        // mert tényleg vendégként ment át a művelet.
        $modifyChurch->append(['writeAccess']);
        if (!$modifyChurch->writeAccess) {
            $this->sendJsonError('Hiányzó jogosultság!', 403);
        }

        // #592: nem a külső naptár léte a tiltó ok, hanem az, ha a javaslat épp egy
        // importált misét módosítana — azt a következő szinkron úgyis felülírná.
        $importedTargets = \Eloquent\CalMass::importedIdsAmong(
            $package->suggestions->pluck('mass_id')->filter()->all()
        );
        if ($importedTargets !== []) {
            $this->sendJsonError(
                'Ez a javaslat a külső naptárból importált liturgiát érint, amit itt nem lehet módosítani.',
                403
            );
        }

        // #958: az elfogadás ellenőrzés nélkül írja ki a javaslatot, tehát ide is kell
        // ugyanaz a határ, mint a naptár mentésénél. Az állapot átállítása ELŐTT, hogy
        // hibánál a csomag függőben maradjon.
        if (($input['state'] ?? null) === 'ACCEPTED') {
            $hiba = self::invalidDateTimeIn($package->suggestions->map(fn($sug) => [
                'changes' => $sug->changes,
            ])->all());
            if ($hiba !== null) {
                $this->sendJsonError($hiba, 400);
            }
        }


        // Ki döntött róla, és mikor. Eddig CSAK az állapot tárolódott, a kezelő nem —
        // az adminfelületen ezért nem lehetett látni a nevét. A munkamenetből vesszük,
        // nem a kliens szavából.
        global $user;
        $kezelo = !empty($user->uid) ? (int) $user->uid : null;
        $kezelesIdeje = date('Y-m-d H:i:s');

        $package->state = $input['state'];
        $package->handled_by_user_id = $kezelo;
        $package->handled_at = $kezelesIdeje;
        $package->save();


        //Azonos paraméterű javaslatok kezelése
        $identicalIds = $this->findIdenticalSuggestions($package);
        
        CalSuggestionPackage::whereIn('id', $identicalIds)
            ->update([
                'state' => $input['state'],
                'handled_by_user_id' => $kezelo,
                'handled_at' => $kezelesIdeje,
            ]);

        if ($input['state'] === 'ACCEPTED') {
            //Ugyanarra a misére vonatkozó javaslatok kezelése
            $massIds = $this->findSuggestionsForMass($package);
            
            CalSuggestionPackage::whereIn('id', $massIds)
                ->update([
                    'state' => 'ACCEPTED',
                    'handled_by_user_id' => $kezelo,
                    'handled_at' => $kezelesIdeje,
                ]);

            Capsule::connection()->beginTransaction();

            try {
                foreach ($package->suggestions as $sug) {
                    $massId = $sug->mass_id;
                    // #921: a beküldéskor már kiszűrtük; a régi, függő javaslatok miatt itt is.
                    $changes = self::withoutEditorOnlyFields($sug->changes) ?? [];

                    if ($sug->mass_state === 'NEW') {
                        CalMass::create(CalMass::withoutPeriodIfOneOff($changes));
                    } elseif ($sug->mass_state === 'MODIFIED') {
                        $mass = CalMass::findOrFail($massId);
                        $mass->update(CalMass::withoutPeriodIfOneOff($changes, $mass));
                    } elseif ($sug->mass_state === 'DELETED') {
                        CalMass::where('id', $massId)->delete();
                    }
                }

                // Update church frissites field when suggestion is accepted
                $modifyChurch->update(['frissites' => date('Y-m-d')]);

                Capsule::connection()->commit();
            } catch (\Throwable $e) {
                Capsule::connection()->rollBack();                
                $this->sendJsonError('Hiba történt a javaslatok alkalmazása során: ' . $e->getMessage(), 500);
            }
        }

        // #543: a beküldő értesítése (ha adott meg emailt). Elfogadáskor automatikus
        // köszönő-levél; elutasításkor csak ha a kezelő kéri (notify_sender flag — ezt
        // az Angular felület küldheti; default: nem küldünk, mert néha látszik, hogy
        // valaki véletlen többet küldött be). Ide csak a state-save + a sikeres ACCEPTED-
        // apply UTÁN jutunk el (az apply hibája fentebb sendJsonError-rel kilép). Az
        // email-hiba NE buktassa a már elmentett javaslat-státuszt.
        if (!empty($package->sender_email)) {
            try {
                if ($input['state'] === 'ACCEPTED') {
                    $package->sendMail('accepted_sender', $package->sender_email);
                } elseif ($input['state'] === 'REJECTED' && !empty($input['notify_sender'])) {
                    $package->sendMail('rejected_sender', $package->sender_email);
                }
            } catch (\Throwable $e) {
                // csendben elnyeljük — a státusz már mentve, az email másodlagos
            }
        }

        $query = CalSuggestionPackage::where('church_id', $churchId);

        $filtered = $query->with('suggestions')->get()
            ->map(fn($mass) => $mass->toArray())
            ->values();

        $this->content = json_encode([
            'suggestionPackages' => $filtered,
            // #921: ide csak írásjoggal jut el a kérés, és a szerkesztő ebből építi újra
            // a naptárát — a celebráns neve tehát kell bele.
            'calendarMasses' => CalMass::forCalendar((int) $churchId, true),
        ]);

    }

    /**
     * #921: azok a mezők, amelyeket csak a templom szerkesztője állíthat, javaslatból nem.
     *
     * A celebráns neve személyes adat: a kitöltése a szerkesztő vállalása, hogy az érintett
     * hozzájárult. Vendég vagy más felhasználó javaslata ezért nem viheti be — és így a
     * javaslatról szóló levélbe sem kerül bele.
     */
    public const EDITOR_ONLY_FIELDS = ['celebrant'];

    /**
     * #921: a javaslat változásai a csak-szerkesztői mezők nélkül. Tiszta függvény.
     *
     * A kulcsot úgy vetjük össze, ahogy a `CalModel::fill()` oszlopra képezi le
     * (`Str::snake()`). A pontos egyezés nem elég: a „Celebrant" vagy a „ celebrant "
     * átjutna, az elfogadáskor pedig a fill() a celebrant oszlopba írná. A többi kulcs
     * eredeti alakjában marad, a kliens camelCase kulcsokkal dolgozik.
     *
     * @param  mixed $changes a javaslat `changes` mezője (tömb, JSON-szöveg vagy null)
     * @return array|null     a szűrt változások; null, ha nem volt mit szűrni
     */
    public static function withoutEditorOnlyFields($changes): ?array {
        if (is_string($changes)) {
            $changes = json_decode($changes, true);
        }
        if (!is_array($changes)) {
            return null;
        }

        foreach (array_keys($changes) as $kulcs) {
            if (in_array(\Illuminate\Support\Str::snake((string) $kulcs), self::EDITOR_ONLY_FIELDS, true)) {
                unset($changes[$kulcs]);
            }
        }

        return $changes;
    }

    private function findIdenticalSuggestions($package)
    {
        $suggestions = $package->suggestions;

        if ($suggestions->isEmpty()) {
            return collect();
        }

        // For each suggestion, find candidate packages with matching suggestions
        $allowedPackageIds = null;

        foreach ($suggestions as $index => $suggestion) {
            $baseNormalizedChanges = $this->normalizeChanges($suggestion->changes);

            $query = CalSuggestion::where('id', '!=', $suggestion->id)
                ->where('mass_state', $suggestion->mass_state)
                ->where('mass_id', $suggestion->mass_id)
                ->whereHas('package', function ($q) use ($package) {
                    $q->where('church_id', $package->church_id)
                        ->where('state', 'PENDING');
                });

            if ($index === 0) {
                $query->where('package_id', '!=', $suggestion->package_id);
            } else {
                if ($allowedPackageIds && $allowedPackageIds->isNotEmpty()) {
                    $query->whereIn('package_id', $allowedPackageIds);
                } else {
                    // No packages matched the previous suggestion, so no candidates remain
                    return collect();
                }
            }
            $candidates = $query->get();

            $found = $candidates->filter(function ($cand) use ($baseNormalizedChanges) {
                return $this->normalizeChanges($cand->changes) === $baseNormalizedChanges;
            });

            // Only keep packages that matched this suggestion
            $allowedPackageIds = $found->pluck('package_id')->unique();
        }

        // Return only package IDs that matched ALL suggestions
        return $allowedPackageIds ?? collect();
    }

    private function normalizeChanges($changes): string
    {
        if (is_string($changes)) {
            $decoded = json_decode($changes, true);
        } else {
            $decoded = $changes;
        }

        if (!is_array($decoded)) {
            return '';
        }

        ksort($decoded);
        return json_encode($decoded);
    }


    private function findSuggestionsForMass($package)
    {
        // #1027: az üres módosítás semmit nem ír át, tehát a misére függő javaslatot sem
        // válthatja ki. A régi naptár beküldött ilyeneket, ezek még függőben lehetnek.
        $originalSuggestions = $package->suggestions->reject(
            fn($s) => $s->mass_state === 'MODIFIED' && empty($s->changes)
        );

        if ($originalSuggestions->isEmpty() || $originalSuggestions->pluck('mass_id')->filter()->isEmpty()) {
            return collect();
        }

        // Az új misének nincs azonosítója. A null ne számítson közös misének: különben egy új
        // misét is tartalmazó csomag elfogadása minden, csak új misét javasló függő csomagot
        // alkalmazás nélkül zárna le.
        $originalMassIds = $originalSuggestions->pluck('mass_id')->filter()->unique();
        $originalChurchId = $package->church_id;
        $originalPackageId = $package->id;

        $candidatePackages = CalSuggestionPackage::with('suggestions')
            ->where('id', '!=', $originalPackageId)
            ->where('church_id', $originalChurchId)
            ->where('state', 'PENDING')
            ->get();

        $validPackageIds = collect();

        foreach ($candidatePackages as $candidate) {
            $suggestions = $candidate->suggestions;

            if ($suggestions->isEmpty()) {
                continue;
            }

            $allValid = $suggestions->every(function ($suggestion) use ($originalMassIds, $originalPackageId) {
                return $originalMassIds->contains($suggestion->mass_id) &&
                    $suggestion->package_id !== $originalPackageId;
            });

            if ($allValid) {
                $validPackageIds->push($candidate->id);
            }
        }

        return $validPackageIds->unique();
    }

    /**
     * #781: melyik templomhoz tartozik egy javaslat?
     *
     * A #506 óta a szerkesztő a plébánia és a fíliái miséit egy naptárban mutatja, tehát
     * EGY beküldés több templomot is érinthet. A csomag viszont templomonként egy (a
     * `cal_suggestion_packages` táblában `church_id` van, és a jóváhagyó felület is így
     * gondolkodik) — a szerver ezért bontja szét.
     *
     * A meglévő mise templomát az ADATBÁZISBÓL nézzük meg, nem a kliens szavából: a
     * javaslat egy konkrét misére vonatkozik, és hogy az melyik templomé, azt nem a
     * beküldő dönti el. Új misénél nincs mihez nyúlni, ott a beküldött `churchId` számít,
     * végső soron pedig az útvonalé.
     */
    private function churchIdOfSuggestion(array $suggestion, int $alapertelmezett): int
    {
        $massId = $suggestion['massId'] ?? null;
        if ($massId) {
            $mass = \Eloquent\CalMass::find($massId);
            if ($mass) {
                return (int) $mass->church_id;
            }
        }

        $changes = $suggestion['changes'] ?? [];
        foreach (['churchId', 'church_id'] as $kulcs) {
            if (!empty($changes[$kulcs])) {
                return (int) $changes[$kulcs];
            }
        }

        return $alapertelmezett;
    }

    /**
     * #781: a javaslatok templomonként csoportosítva, a beküldött sorrend megtartásával.
     *
     * @return array<int, array<int, array>> templom-azonosító => javaslatok
     */
    public static function groupSuggestionsByChurch(array $suggestions, int $alapertelmezett, ?callable $churchIdResolver = null): array
    {
        $resolver = $churchIdResolver ?? static fn(array $s, int $a): int => (int) ($s['churchId'] ?? $a);

        $csoportok = [];
        foreach ($suggestions as $suggestion) {
            $csoportok[$resolver($suggestion, $alapertelmezett)][] = $suggestion;
        }
        return $csoportok;
    }

    /**
     * #958: az első hibás időpont oka a javaslatok `changes` mezőiben, vagy null.
     *
     * A javaslat a naptár mentését kerüli meg: elfogadáskor szó szerint íródik ki. Ha
     * itt nem nézzük, egy 24:00-ás (vagy NaN-os) kezdés ezen az úton bejut. A `changes`
     * camelCase (a szerkesztő küldi), a MODIFIED csak a változott mezőket tartalmazza;
     * a hiányzó mezőt a `CalMass::invalidDateTimeReason()` nem kifogásolja.
     *
     * @param array $suggestions a beküldött javaslatok (`changes` kulccsal)
     */
    public static function invalidDateTimeIn(array $suggestions): ?string {
        foreach ($suggestions as $suggestion) {
            $changes = is_array($suggestion) ? ($suggestion['changes'] ?? null) : null;
            if (!is_array($changes) || $changes === []) {
                continue;
            }

            $adat = CalModel::arrayKeysToSnakeCase($changes);
            $ok = CalMass::invalidDateTimeReason($adat);
            if ($ok !== null) {
                $cim = trim((string) ($adat['title'] ?? ''));
                return 'Hiányzó vagy értelmezhetetlen időpont'
                    . ($cim !== '' ? ' ennél: „' . $cim . '”' : '')
                    . '. ' . $ok;
            }
        }

        return null;
    }

    private function handleNewSuggestionPackage(): void {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || !isset($input['churchId']) || !isset($input['suggestions']) || !isset($input['state'])) {
            $this->sendJsonError("Érvénytelen adat", 400);
        }

        // #592: importált misére ne lehessen javaslatot tenni — a szinkron felülírná.
        $targetMassIds = array_filter(array_column($input['suggestions'] ?? [], 'massId'));
        if (\Eloquent\CalMass::importedIdsAmong($targetMassIds) !== []) {
            $this->sendJsonError(
                'A külső naptárból importált liturgiákat itt nem lehet módosítani, azokat a napi szinkron kezeli.',
                403
            );
        }

        // #958: ugyanaz a határ, mint a naptár mentésénél (NaN, 24:00).
        $hiba = self::invalidDateTimeIn(is_array($input['suggestions'] ?? null) ? $input['suggestions'] : []);
        if ($hiba !== null) {
            $this->sendJsonError($hiba, 400);
        }

        // A beküldő kilétét a MUNKAMENETBŐL vesszük, nem a kliens szavából. A naptár-
        // alkalmazás a `senderUserId`-t sosem küldte el (a FormControl deklarálva volt,
        // de soha nem kapott értéket), a `senderName`-be pedig a `*vendeg*` belső jelölő
        // is bekerülhetett — így a felület nem tudta a beküldőt felhasználóhoz kötni.
        // Bejelentkezett felhasználónál a szerver tudja a választ; a kliens értéke csak
        // a valódi vendégeknél számít.
        global $user;
        $bejelentkezett = !empty($user->uid);

        /*
         * #1027: az üres módosításból is csomag és értesítő levél lett, az elfogadása pedig
         * az ugyanarra a misére függő valódi javaslatokat alkalmazás nélkül lezárta
         * (`findSuggestionsForMass`). A régi naptár a változatlan mentésből küldött ilyet.
         * Eldobom; ha csak ilyen jött, nincs mit beküldeni.
         */
        $bekuldott = is_array($input['suggestions'] ?? null) ? $input['suggestions'] : [];
        $javaslatok = self::withoutEmptyModifications($bekuldott);
        if ($bekuldott !== [] && $javaslatok === []) {
            $this->sendJsonError('Üres javaslatot nem lehet beküldeni.', 400);
        }

        $alapertelmezettTemplom = (int) ($input['churchId'] ?? $this->tid);
        $csoportok = self::groupSuggestionsByChurch(
            $javaslatok,
            $alapertelmezettTemplom,
            fn(array $suggestion, int $alap): int => $this->churchIdOfSuggestion($suggestion, $alap)
        );

        if ($csoportok === []) {
            // Üres beküldésnél is keletkezett eddig egy üres csomag; maradjon így, hogy
            // a hívó szerződése ne változzon.
            $csoportok = [$alapertelmezettTemplom => []];
        }

        /*
         * #781: templomonként EGY csomag, de EGY tranzakcióban.
         *
         * A #506 óta egy beküldés több templomot is érinthet, a `cal_suggestion_packages`
         * viszont templomonként egy sor — és a jóváhagyó felület is így gondolkodik.
         * A szétbontás ezért a szerveren történik: a beküldő egyetlen műveletet él meg,
         * a jóváhagyó pedig a saját templomának csomagját látja.
         *
         * Egy tranzakcióban, mert a részleges beküldés a legrosszabb kimenet: a
         * felhasználó azt hinné, mindent elküldött, közben a fele elveszett.
         */
        Capsule::connection()->transaction(function () use ($input, $user, $bejelentkezett, $csoportok) {
            $letrejott = [];

            foreach ($csoportok as $churchId => $sajatJavaslatok) {
                $package = CalSuggestionPackage::create([
                    'church_id' => $churchId,
                    'sender_name' => $bejelentkezett
                        ? self::displayName($user)
                        : self::cleanSenderName($input['senderName'] ?? null),
                    'sender_email' => $bejelentkezett ? ($user->email ?? null) : ($input['senderEmail'] ?? null),
                    'sender_user_id' => $bejelentkezett ? (int) $user->uid : null,
                    'sender_message' => $input['senderMessage'] ?? null,
                    'state' => $input['state'] ?? 'PENDING',
                    'created_at' => $input['created_at'] ?? null,
                ]);

                foreach ($sajatJavaslatok as $suggestion) {
                    $package->suggestions()->create([
                        'period_id' => $suggestion['periodId'] ?? null,
                        'mass_id' => $suggestion['massId'] ?? null,
                        'mass_state' => $suggestion['massState'],
                        // #921: a celebráns nevét javaslatból nem fogadjuk el.
                        'changes' => self::withoutEditorOnlyFields($suggestion['changes'] ?? null),
                    ]);
                }

                // #307: értesítjük az adminokat / egyházmegyei felelőst / templom-gazdákat.
                // A küldés a tranzakción belül van, de a try/catch elnyeli az SMTP- vagy
                // template-hibákat (csak a naplóba kerül) — a tranzakció EZÉRT NEM
                // görgetődik vissza. A javaslat akkor is legitim, ha az értesítő email
                // valamiért nem ment ki; a felhasználói flow nem akadhat el SMTP-fennakadáson.
                // A címzettenkénti hibát már az emails() naplózza, és megy tovább.
                //
                // #781: csomagonként külön értesítés megy, tehát a fília gondnoka a saját
                // templomáról kap levelet, nem a plébánia egészéről.
                try {
                    $package->emails();
                } catch (\Throwable $emailError) {
                    logThrowable('Javaslat-értesítő (csomag #' . $package->id . ')', $emailError);
                }

                $letrejott[] = ['churchId' => (int) $churchId, 'id' => $package->id];
            }

            /*
             * A válasz `id` mezője a régi szerződés: az ELSŐ csomag azonosítója. A
             * `packages` az új, teljes lista — így a meglévő kliens változatlanul működik.
             */
            $this->content = json_encode([
                'success'  => true,
                'id'       => $letrejott[0]['id'] ?? null,
                'packages' => $letrejott,
            ]);
        });
    }

    /**
     * Emberi név a megjelenítéshez. A `username` a bejelentkezési azonosító, és
     * vendégnél a `*vendeg*` belső jelölő — egyik sem való adatmezőbe.
     */
    public static function displayName($user): ?string {
        foreach ([$user->name ?? null, $user->nickname ?? null, $user->username ?? null] as $jelolt) {
            $jelolt = self::cleanSenderName($jelolt);
            if ($jelolt !== null) {
                return $jelolt;
            }
        }
        return null;
    }

    /**
     * A `*vendeg*` / `*vendég*` belső jelölő SOHA nem kerülhet a beküldő nevébe: az nem
     * név, hanem a "nincs bejelentkezve" állapot jelölése. Eddig így lett a felületen
     * minden ilyen beküldésből „vendég".
     */
    public static function cleanSenderName($nev): ?string {
        $nev = trim((string) $nev);
        if ($nev === '' || preg_match('/^\*vend[eé]g\*$/u', $nev)) {
            return null;
        }
        return $nev;
    }

    /**
     * #1027: a javaslatok az üres módosítások nélkül, a beküldött sorrendben.
     *
     * Üres módosítás: `MODIFIED`, és a `changes` hiányzik, null vagy üres. Az elfogadása
     * semmit nem ír át (`$mass->update([])`), tehát az eldobása sem veszít semmit. A törlés
     * `changes`-e mindig üres, az marad.
     */
    public static function withoutEmptyModifications(array $suggestions): array
    {
        return array_values(array_filter(
            $suggestions,
            static fn($s): bool => !(is_array($s) && ($s['massState'] ?? null) === 'MODIFIED' && empty($s['changes']))
        ));
    }

}