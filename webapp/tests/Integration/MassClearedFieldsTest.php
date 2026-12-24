<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use Html\Ajax\Calendar\Http\ChangeRequest;

/**
 * A szerkesztőben kiürített mező mentése: az utolsó kivett alkalom, a saját helyszín, a
 * hossz (2 óráról vissza az alapértelmezett 1-re) és az utolsó kézi kizárt időszak.
 *
 * A mentés (`Masses::save`) és a javaslat elfogadása (`handleModifiedPost`) csak a kapott
 * kulcsokat írja: a kifejezett null töröl, a hiányzó kulcs nem nyúl a mezőhöz. A naptár
 * eddig a kiürített mezőt kihagyta a kérésből, ezért a régi érték maradt. A `keres()` a
 * szerkesztő valódi kérése (l. `cleared-fields-save.spec.ts`).
 *
 * A dátum rögzített év, nem „+30 nap": decemberben az átcsúszna (l. #951).
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
class MassClearedFieldsTest extends TestCase {

    private const KEZDES = '2027-01-01T10:00:00';
    private const KIVETT_ALKALOM = '2027-03-14T10:00:00';
    private const IDOSZAK = 10;        // Egész évben
    private const KIZART_IDOSZAK = 13; // Nyári szünet

    private int $churchId;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();

        $GLOBALS['user'] = new \User();

        // Nem jóváhagyott templom: az elfogadás menti a templomot (`frissites`), és
        // jóváhagyott templomnál a közös Elasticsearch-indexbe írna, amit a rollback
        // nem von vissza.
        $minta = (array) DB::table('templomok')->where('ok', 'i')->first();
        $minta['id'] = szabadTemplomId();
        $minta['nev'] = 'Kiürített mezők teszt';
        $minta['ok'] = 'n';
        DB::table('templomok')->insert($minta);
        $this->churchId = $minta['id'];
    }

    protected function tearDown(): void {
        if (DB::transactionLevel() > 0) {
            DB::rollBack(0);
        }
        $GLOBALS['user'] = new \User();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string[], 1: string[]}> a kérés kulcsai és az oszlopok
     */
    public static function kiuritettMezok(): array {
        return [
            'utolsó kivett alkalom' => [['exdate'], ['exdate']],
            'saját helyszín' => [
                ['locationLat', 'locationLon', 'locationName'],
                ['location_lat', 'location_lon', 'location_name'],
            ],
            'hossz vissza 1 órára' => [['duration'], ['duration']],
            'utolsó kézi kizárt időszak' => [['manualExperiod'], ['manual_experiod']],
        ];
    }

    // ---- a mentés ------------------------------------------------------------------

    /**
     * A régi kliens kérése: a kiürített mező kulcsa hiányzik. A szerver nem nyúl hozzá,
     * így a régi érték marad — ez a hiba szerveroldali fele, és egyben a szabály.
     *
     * @dataProvider kiuritettMezok
     */
    public function testAHianyzoKulcsMegtartjaARegiErteket(array $kulcsok, array $oszlopok): void {
        $id = $this->mise();
        $elotte = $this->taroltak($id, $oszlopok);
        $keres = $this->keres($id);
        foreach ($kulcsok as $kulcs) {
            unset($keres[$kulcs]);
        }

        $this->ment($keres);

        self::assertSame($elotte, $this->taroltak($id, $oszlopok));
    }

    /**
     * A javított kliens kérése: a kiürített mező kifejezett null. Ez törli.
     *
     * @dataProvider kiuritettMezok
     */
    public function testAKifejezettNullTorol(array $kulcsok, array $oszlopok): void {
        $id = $this->mise();
        $keres = $this->keres($id);
        foreach ($kulcsok as $kulcs) {
            $keres[$kulcs] = null;
        }

        $this->ment($keres);

        foreach ($oszlopok as $oszlop) {
            self::assertNull($this->tarolt($id, $oszlop), $oszlop);
        }
        // A többi mező a helyén marad.
        self::assertSame('Szentmise', $this->tarolt($id, 'title'));
    }

    // ---- javaslat ------------------------------------------------------------------

    /**
     * A javaslat a változásokat tárolja: a kliens diffje a kiürített mezőt null-lal hozza.
     *
     * @dataProvider kiuritettMezok
     */
    public function testAJavaslatElfogadasaIsTorol(array $kulcsok, array $oszlopok): void {
        $id = $this->mise();

        $this->elfogad($id, array_fill_keys($kulcsok, null));

        foreach ($oszlopok as $oszlop) {
            self::assertNull($this->tarolt($id, $oszlop), $oszlop);
        }
    }

    /** @dataProvider kiuritettMezok */
    public function testAJavaslatHianyzoKulcsaNemNyulAMezohoz(array $kulcsok, array $oszlopok): void {
        $id = $this->mise();
        $elotte = $this->taroltak($id, $oszlopok);

        $this->elfogad($id, ['comment' => 'elfogadva']);

        self::assertSame($elotte, $this->taroltak($id, $oszlopok));
        self::assertSame('elfogadva', $this->tarolt($id, 'comment'));
    }

    // ---- segédek -------------------------------------------------------------------

    /** Ismétlődő mise, mind a négy kiüríthető mező kitöltve. */
    private function mise(): int {
        $mise = new \Eloquent\CalMass();
        $mise->church_id = $this->churchId;
        $mise->period_id = self::IDOSZAK;
        $mise->title = 'Szentmise';
        $mise->types = [];
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->start_date = self::KEZDES;
        $mise->duration = ['hours' => 2];
        $mise->rrule = ['dtstart' => self::KEZDES, 'until' => '2027-12-31', 'freq' => 'weekly', 'byweekday' => ['SU']];
        $mise->exdate = [self::KIVETT_ALKALOM];
        $mise->manual_experiod = [self::KIZART_IDOSZAK];
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->location_lat = 46.18;
        $mise->location_lon = 20.03;
        $mise->location_name = 'Röszkei puszta';
        $mise->save();

        return (int) $mise->id;
    }

    /** A szerkesztő kérése erre a misére, ha semmit nem ürítettek ki. */
    private function keres(int $id): array {
        return [
            'id' => $id,
            'churchId' => $this->churchId,
            'periodId' => self::IDOSZAK,
            'title' => 'Szentmise',
            'types' => [],
            'rite' => 'ROMAN_CATHOLIC',
            'startDate' => self::KEZDES,
            'duration' => ['hours' => 2],
            'rrule' => ['dtstart' => self::KEZDES, 'until' => '2027-12-31', 'freq' => 'weekly', 'byweekday' => ['SU']],
            'exdate' => [self::KIVETT_ALKALOM],
            'manualExperiod' => [self::KIZART_IDOSZAK],
            'lang' => 'hu',
            'comment' => '',
            'locationLat' => 46.18,
            'locationLon' => 20.03,
            'locationName' => 'Röszkei puszta',
        ];
    }

    private function tarolt(int $id, string $oszlop) {
        return DB::table('cal_masses')->where('id', $id)->value($oszlop);
    }

    /** @return array<string,mixed> a nyers tárolt értékek, oszloponként */
    private function taroltak(int $id, array $oszlopok): array {
        $ertekek = (array) DB::table('cal_masses')->where('id', $id)->first($oszlopok);
        self::assertNotContains(null, $ertekek, 'a teszt-mise minden kiüríthető mezője ki van töltve');

        return $ertekek;
    }

    /**
     * Szerkesztői jog a teszt templomához. Hiányában a végpont jogosultsági hibát dobna,
     * pedig az a fejlesztői adatbázis hiánya, nem a kódé.
     */
    private function szerkesztokent(): void {
        $adminUid = DB::table('user')->where('jogok', 'LIKE', '%miserend%')->value('uid');
        if (!$adminUid) {
            self::markTestSkipped('nincs miserend-jogú felhasználó a fejlesztői adatbázisban');
        }
        $GLOBALS['user'] = new \User($adminUid);
    }

    /**
     * A valódi mentési út (`Masses::save`), kilépés nélkül: a végpont hibánál `exit`-tel
     * zárna, és vele az egész PHPUnit-futás. Konstruktor nélkül, mert az a kérést dolgozná fel.
     */
    private function ment(array $mise): void {
        $this->szerkesztokent();

        $vegpont = new class extends \Html\Ajax\Calendar\Masses {
            public $tid;
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
        $vegpont->tid = $this->churchId;
        $vegpont->save(new ChangeRequest([$mise], []));
    }

    /**
     * Egy függő csomag egyetlen MODIFIED javaslattal, majd az elfogadása szerkesztőként,
     * a valódi úton (`handleModifiedPost`).
     *
     * @param array<string,mixed> $valtozasok a javaslat tárolt `changes` mezője
     */
    private function elfogad(int $miseId, array $valtozasok): void {
        $this->szerkesztokent();

        $most = date('Y-m-d H:i:s');
        $csomagId = (int) DB::table('cal_suggestion_packages')->insertGetId([
            'church_id' => $this->churchId,
            'sender_name' => 'Teszt Beküldő',
            'sender_email' => null,
            'state' => 'PENDING',
            'created_at' => $most,
            'updated_at' => $most,
        ]);
        DB::table('cal_suggestions')->insert([
            'package_id' => $csomagId,
            'mass_id' => $miseId,
            'mass_state' => 'MODIFIED',
            'changes' => json_encode($valtozasok),
            'created_at' => $most,
            'updated_at' => $most,
        ]);

        $vegpont = new class extends \Html\Ajax\Calendar\Suggestions {
            public $content;
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
        (new ReflectionMethod(\Html\Ajax\Calendar\Suggestions::class, 'handleModifiedPost'))
            ->invoke($vegpont, 'accept', $csomagId, ['state' => 'ACCEPTED']);
    }
}
