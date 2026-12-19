<?php
namespace Html\Ajax\Calendar;

use ExternalApi\ElasticsearchApi;
use Eloquent\CalMass;
use RRule\RRule;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

class Church extends \Html\Ajax\Calendar\CalendarApi {

    /**
     * #832: a naptár időzónája — EGY helyen.
     *
     * A válasz `timeZone` mezője és az időpontok formázása ugyanabból az értékből
     * dolgozik. Ha kettéválna, a kliens olyan zónát kapna, amiben az időpontok nem is
     * értendők — és ez a fajta hiba némán csúszik el egy órával.
     */
    const TIMEZONE = 'Europe/Budapest';

    protected $elastic;
    public $tid;
    public $church;

    public function __construct($path) {
        // #392: minden váratlan kivétel tiszta JSON hibaválasz legyen (ne az index.php
        // globális HTML-handlere, amin a JSON-t váró naptár-kliens elhasal).
        try {
            $this->handle($path);
        } catch (\Throwable $e) {
            error_log('[calendar] ' . static::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->sendJsonError('Váratlan hiba a naptár-műveletben.', 500);
        }
    }

    private function handle($path) {

        if (empty($path[0])) {
            $this->sendJsonError('Hiányzó templom azonosító.', 400);
            exit;
        }

        $this->tid = $path[0];

        $this->church = \Eloquent\Church::find($this->tid);
        if (!$this->church) {
            $this->sendJsonError('Nincs ilyen templom.', 404);
            exit;
        }

        $this->elastic = new ElasticsearchApi();

        switch ($_SERVER['REQUEST_METHOD']) {
            case 'OPTIONS':
                http_response_code(200);
                exit();
            case 'GET':
                // Append external calendar info
                $this->church->append(['hasExternalCalendar']);
                // #884: a tolerancia a modell konstansából, nem beégetve (eddig három
                // helyen állt külön ugyanaz a „20 hours").
                $confessions = $this->church->getConfessions('-40 days', \Eloquent\Church::CONFESSION_TOLERANCE);
                $c = 1;
                /*
                 * #832: az időzóna KIMONDVA, nem a szerver beállításából.
                 *
                 * A régi `date()` a PHP alapértelmezett zónáját használta. Az ma
                 * `Europe/Budapest` (a `load.php` állítja be), tehát az érték helyes
                 * volt — de csak véletlenül: ha a szerver zónája valaha megváltozik,
                 * a gyóntatás-időpontok NÉMÁN elcsúsznak, és a válaszban továbbra is
                 * `timeZone: Europe/Budapest` állna mellettük. Épp ezért volt itt a
                 * „TODO timezone kérdések".
                 *
                 * Ugyanazt a zónát használjuk, amit a válasz is hirdet — a kettő nem
                 * mondhat mást.
                 */
                $zona = new \DateTimeZone(self::TIMEZONE);
                foreach ($confessions as &$confession) {
                    $confession['startDate'] = (new \DateTime('@' . strtotime($confession['start'])))
                        ->setTimezone($zona)->format('Y-m-d\TH:i:s');
                    unset($confession['start']);
                    unset($confession['end']);
                    $confession['churchId'] = $this->church->id;
                    $confession['periodId'] = null;
                    $confession['title'] = 'Gyóntatás';
                    $confession['types'] = [];
                    $confession['rite'] = null;
                    $confession['id'] = 'confession_' . $c;
                    $c++;   
                }
                
                if( isset($this->church->location->country['name']) and $this->church->location->country['name'] == 'Magyarország')                    
                    $country = 'HU';
                else
                    $country = false;

                $response = [
                    'id' => $this->tid,
                    'name' => $this->church->nev,
                    'rite' => strtoupper($this->church->denomination),
                    'country' => $country,
                    'timeZone' => self::TIMEZONE,
                    // #816: a térképes helyszínválasztó kiindulópontja. A szabadtéri
                    // alkalom jellemzően a templom közelében van.
                    'lat' => (float) $this->church->lat,
                    'lon' => (float) $this->church->lon,
                    'hasExternalCalendar' => $this->church->hasExternalCalendar,
                    'eventsFromSensor' => $confessions,
                    'sensorEvents' => $confessions,
                    'masses' => $this->getEventsByChurchId($this->tid, self::celebrantVisible($this->church))
                    
                ];

                /*
                 * #506: a plébánia és fíliái egy naptárban.
                 *
                 * OPCIONÁLIS (`?family=1`), hogy a mai válasz bitre ugyanaz maradjon —
                 * a szerkesztő csak akkor kéri, ha tényleg családban dolgozik.
                 *
                 * Minden családtag bekerül, mert a miserend nyilvános adat, és a
                 * plébánia rendjét együtt látni akkor is hasznos, ha nem mindegyikhez
                 * van jogod. Hogy melyikbe LEHET írni, azt a `writable` mondja meg —
                 * és a mentés úgyis templomonként ellenőrzi.
                 */
                if (\Request::Integer('family')) {
                    $response['family'] = $this->familyOf($this->church);
                }

                // A templomoldal naptára egy kéréssel kapja meg a miséket és az első hetek időpontjait.
                if (\Request::Integer('dates')) {
                    try {
                        $response['occurrences'] = Occurrences::firstWeeks($this->church);
                    } catch (\Throwable $e) {
                        // Egy hibás szabály miatt ne vesszen el a naptár: ilyenkor a böngésző számol.
                        error_log('[calendar] időpontok (templom ' . $this->tid . '): ' . $e->getMessage());
                    }
                }

                $this->content = json_encode($response);
                break;
            default:
                $this->sendJsonError('Method not allowed', 405);
        }
    }

    /**
     * #921: a templom miséi a naptár-válaszba.
     *
     * @param bool $withCelebrant kimehet-e a celebráns neve (l. `celebrantVisible()`)
     */
    public function getEventsByChurchId(int $churchId, bool $withCelebrant): array {
        return CalMass::forCalendar($churchId, $withCelebrant);
    }

    /**
     * #921: látszhat-e a celebráns neve ennek a templomnak a naptár-válaszában.
     *
     * Nyilvános templomnál igen, ha a szerkesztő kitöltötte (A változat): a templom
     * naptárában, a plébánia közös naptárában és a widgetben is. A kitöltés maga a
     * hozzájárulás jele. A rejtett vagy jóváhagyásra váró templom oldalát a látogató nem
     * látja, a naptár-JSON-ja viszont bárkinek lekérhető: ott a név csak annak jár, aki a
     * templomot szerkesztheti. Ez a `checkReadAccess()` szabálya, de nyilvános templomnál
     * nem kérdezi le a jogosultságot.
     *
     * Ha csak a szerkesztők láthatnák (B változat), az `ok`-feltétel kimarad.
     *
     * @param bool|null $writeAccess ha a hívó már kiszámolta (családtagok), ne kérdezzük újra
     */
    public static function celebrantVisible(\Eloquent\Church $church, ?bool $writeAccess = null): bool {
        if ($church->ok === 'i') {
            return true;
        }

        return $writeAccess ?? (bool) $church->writeAccess;
    }

    /**
     * #506: a templom „családja" — az ősök, a leszármazottak, és maga a templom.
     *
     * A `fullNetwork` a teljes hálózatot adja (plébánia → fíliák), a hierarchia-oldal is
     * ezt használja. A saját templom is benne marad, hogy a szerkesztő egyetlen listából
     * tudja felkínálni, melyikhez tartozzon egy esemény.
     *
     * @return array<int, array{id:int, name:string, writable:bool, isCurrent:bool, masses:array}>
     */
    private function familyOf(\Eloquent\Church $church): array {
        $family = [];

        foreach ($church->fullNetwork as $tag) {
            $tagChurch = $tag['church'] ?? null;
            if (!$tagChurch) {
                continue;
            }
            $tagChurch->append(['writeAccess']);
            // #921: egyszer kérdezzük le; a `writable` és a celebráns láthatósága is ebből megy.
            $irhato = (bool) $tagChurch->writeAccess;

            $family[] = [
                'id'        => (int) $tagChurch->id,
                'name'      => (string) $tagChurch->nev,
                // #496/#497/#498: a település az OSM-határokból, NEM a `templomok.varos`
                // oszlopból — azt a #805 eldobja, és a névképzés némán kiürülne.
                'city'      => $tagChurch->locationCityName(),
                // A rítus templomonként más lehet (görögkatolikus fília római
                // plébánia alatt), és az új esemény alapértelmezését ez adja.
                'rite'      => strtoupper((string) $tagChurch->denomination),
                'writable'  => $irhato,
                'isCurrent' => (int) $tagChurch->id === (int) $church->id,
                'masses'    => $this->getEventsByChurchId((int) $tagChurch->id, self::celebrantVisible($tagChurch, $irhato)),
            ];
        }

        return $family;
    }

    

}
