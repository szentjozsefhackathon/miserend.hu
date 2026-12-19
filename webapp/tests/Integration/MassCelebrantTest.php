<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use Html\Ajax\Calendar\Http\ChangeRequest;

/**
 * #921: ki tartja a misét — a celebráns neve, valódi adatbázison.
 *
 * Két ígéretet mérünk. Az egyik a láthatóság: a név a templom naptárában látszik
 * (nyilvános végpont és a szerkesztő válasza), máshol sehol — se a keresőben, se a
 * generált példányokban (ES, sqlite, iCal, nyomtatvány), se a Horarios de Misa
 * forrásában. A másik a mentés: a kiürített mező tényleg törli a nevet, a nem küldött
 * kulcs pedig nem nyúl hozzá.
 *
 * A dátum szándékosan rögzített év, nem „+30 nap": decemberben az utóbbi átcsúszik a
 * következő évbe, és a generálás üres lesz (l. #951).
 *
 * A végpontokat kilépés nélküli példánnyal hívjuk (l. `mentoVegpont()`): a hibaáguk
 * `exit`-tel zárna, és vele az egész PHPUnit-futás.
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
class MassCelebrantTest extends TestCase {

    private const NAP = '2027-03-07';
    private const EV = 2027;

    private int $churchId;

    protected function setUp(): void {
        parent::setUp();

        self::assertTrue(
            DB::getSchemaBuilder()->hasColumn('cal_masses', 'celebrant'),
            'Hiányzik a cal_masses.celebrant oszlop. Futtasd: docker/mysql/migrations/921-mise-celebrans.sql'
        );

        DB::beginTransaction();

        // Vendégként indulunk; aki szerkesztőt mér, a `szerkesztokent()`-tel vált.
        $GLOBALS['user'] = new \User();
        $this->churchId = $this->templom();
    }

    /**
     * Teszt-templom egy jóváhagyott templom sorának másolatából.
     *
     * @param string $ok 'i': nyilvános, 'n': rejtett, 'f': jóváhagyásra vár
     */
    private function templom(string $ok = 'i'): int {
        $minta = (array) DB::table('templomok')->where('ok', 'i')->first();
        $minta['id'] = szabadTemplomId();
        $minta['nev'] = 'Celebráns-teszt templom';
        $minta['ok'] = $ok;
        DB::table('templomok')->insert($minta);

        return $minta['id'];
    }

    protected function tearDown(): void {
        // Teljesen vissza: egy félbeszakadt végpont belső tranzakciója se maradjon nyitva.
        if (DB::transactionLevel() > 0) {
            DB::rollBack(0);
        }
        $GLOBALS['user'] = new \User();
        parent::tearDown();
    }

    // ---- a végpontok, kilépés nélkül --------------------------------------------------

    /*
     * A végpontok hibánál `exit`-tel zárnak (`CalendarApi::sendJsonError`). Tesztben ez az
     * egész PHPUnit-futást leállítaná, 0-s kilépési kóddal és az addigi hibák kiírása
     * nélkül: a CI zöld maradna. Ezek a példányok kivételt dobnak helyette, így egy
     * regresszió rendes tesztbukás. Konstruktor nélkül, mert az a kérést dolgozná fel.
     */

    private function mentoVegpont(): \Html\Ajax\Calendar\Masses {
        return new class extends \Html\Ajax\Calendar\Masses {
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
    }

    private function javaslatVegpont(): \Html\Ajax\Calendar\Suggestions {
        return new class extends \Html\Ajax\Calendar\Suggestions {
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
    }

    private function naptarVegpont(): \Html\Ajax\Calendar\Church {
        return new class extends \Html\Ajax\Calendar\Church {
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
    }

    /**
     * A nyilvános naptár-végpont (`/calendar/church/{id}`) GET-je, a valódi úton. Ezt kéri
     * a templomoldal, a widget, és `?family=1`-gyel a plébánia közös naptára.
     *
     * @return array<string,mixed> a válasz
     */
    private function naptarValasz(int $churchId, bool $csalad = false): array {
        $elozoMetodus = $_SERVER['REQUEST_METHOD'] ?? null;
        $elozoCsalad = $_REQUEST['family'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_REQUEST['family'] = $csalad ? '1' : '';

        $vegpont = $this->naptarVegpont();
        try {
            (new ReflectionMethod(\Html\Ajax\Calendar\Church::class, 'handle'))->invoke($vegpont, [(string) $churchId]);
        } finally {
            if ($elozoMetodus === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $elozoMetodus;
            }
            if ($elozoCsalad === null) {
                unset($_REQUEST['family']);
            } else {
                $_REQUEST['family'] = $elozoCsalad;
            }
        }

        return json_decode($vegpont->content, true);
    }

    /** @param array<string,mixed> $mezok felülírandó mezők */
    private function mise(array $mezok = []): \Eloquent\CalMass {
        $mise = new \Eloquent\CalMass();
        $mise->church_id = $this->churchId;
        $mise->period_id = null;
        $mise->title = 'Szentmise';
        $mise->types = [];
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->start_date = self::NAP . 'T10:00:00';
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->rrule = ['freq' => 'daily', 'count' => 1, 'dtstart' => self::NAP . 'T10:00:00'];

        foreach ($mezok as $k => $v) {
            $mise->$k = $v;
        }
        $mise->save();

        return $mise;
    }

    private function taroltNev(int $miseId): ?string {
        return DB::table('cal_masses')->where('id', $miseId)->value('celebrant');
    }

    // ---- hol látszik --------------------------------------------------------------

    public function testANaptarKerereKiadjaANevet(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        $misek = \Eloquent\CalMass::forCalendar($this->churchId, true);

        self::assertCount(1, $misek);
        self::assertSame('Pál Ferenc', $misek[0]['celebrant']);
    }

    /** A B változat (csak szerkesztőnek) ennyi: a kérés nélkül a kulcs sincs ott. */
    public function testKeresNelkulAKulcsSincsOtt(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        $misek = \Eloquent\CalMass::forCalendar($this->churchId, false);

        self::assertArrayNotHasKey('celebrant', $misek[0]);
    }

    /** A nyilvános naptár-végpont (templom, plébánia-család, widget) — A változat. */
    public function testANyilvanosNaptarvegpontMutatja(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        $valasz = $this->naptarValasz($this->churchId);

        self::assertSame('Pál Ferenc', $valasz['masses'][0]['celebrant']);
    }

    /**
     * A rejtett vagy jóváhagyásra váró templom oldalát a látogató nem látja, a naptár-JSON-ja
     * viszont bárkinek lekérhető. Ott a név nem mehet ki neki.
     */
    public function testRejtettTemplomnalALatogatoNemKapjaMeg(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        foreach (['n', 'f'] as $allapot) {
            DB::table('templomok')->where('id', $this->churchId)->update(['ok' => $allapot]);

            $valasz = $this->naptarValasz($this->churchId);

            self::assertArrayNotHasKey('celebrant', $valasz['masses'][0], "ok = $allapot");
        }
    }

    /** A szerkesztő a rejtett templomnál is látja: ő írta be, és ő javíthatja. */
    public function testRejtettTemplomnalASzerkesztoMegkapja(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);
        DB::table('templomok')->where('id', $this->churchId)->update(['ok' => 'n']);
        $this->szerkesztokent();

        $valasz = $this->naptarValasz($this->churchId);

        self::assertSame('Pál Ferenc', $valasz['masses'][0]['celebrant']);
    }

    /** A plébánia közös naptárában a rejtett fília neve sem megy ki a látogatónak. */
    public function testACsaladiNaptarARejtettFiliaNevetNemAdjaKi(): void {
        $filiaId = $this->templom('n');
        DB::table('church_relationships')->insert([
            'parent_church_id' => $this->churchId,
            'child_church_id' => $filiaId,
        ]);
        $this->mise(['celebrant' => 'Pál Ferenc']);
        $this->mise(['church_id' => $filiaId, 'celebrant' => 'Kovács János']);

        $csalad = array_column($this->naptarValasz($this->churchId, true)['family'], null, 'id');

        self::assertSame('Pál Ferenc', $csalad[$this->churchId]['masses'][0]['celebrant']);
        self::assertArrayNotHasKey('celebrant', $csalad[$filiaId]['masses'][0]);
    }

    /**
     * A szerkesztő a mentés válaszával írja felül a saját állapotát. Ha innen hiányozna a
     * név, mentés után eltűnne a felületéről, és újratöltésig nem tudná módosítani.
     */
    public function testASzerkesztoMentesValaszaIsViszi(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        $misek = $this->mentoVegpont()->getByChurchId($this->churchId);

        self::assertSame('Pál Ferenc', $misek[0]['celebrant']);
    }

    /** Üres mezőnél a kulcs ott van, NULL értékkel — a naptár ebből tudja, hogy nincs név. */
    public function testNevNelkulNullAzErtek(): void {
        $this->mise();

        $misek = \Eloquent\CalMass::forCalendar($this->churchId, true);

        self::assertArrayHasKey('celebrant', $misek[0]);
        self::assertNull($misek[0]['celebrant']);
    }

    // ---- hol NEM látszik ------------------------------------------------------------

    /** A misekereső találati oldala (`searchresultsmasses.php`) így alakítja tömbbé. */
    public function testAKeresoTalalatiOldalaNemKapjaMeg(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        self::assertArrayNotHasKey('celebrant', \Eloquent\CalMass::find($mise->id)->toArray());
    }

    /**
     * A generált periódus-példányból épül az ES-index (és vele a mobil API), az sqlite v5,
     * az iCal és a nyomtatvány. Ha itt nincs, egyikbe sem kerülhet be.
     */
    public function testAGeneraltPeldanyNemViszi(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $peldanyok = \Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [], [self::EV]);

        self::assertNotEmpty($peldanyok);
        foreach ($peldanyok as $peldany) {
            self::assertArrayNotHasKey('celebrant', $peldany);
            self::assertStringNotContainsString('Pál Ferenc', json_encode($peldany, JSON_UNESCAPED_UNICODE));
        }
    }

    /** A Horarios de Misa adatcsere (`Api\ServiceTimes`) forrása. */
    public function testAHorariosDeMisaForrasaNemViszi(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        $idoszakok = \Eloquent\Church::find($this->churchId)->MassRRulesByPeriod;

        self::assertNotEmpty($idoszakok);
        self::assertStringNotContainsString('Pál Ferenc', json_encode($idoszakok, JSON_UNESCAPED_UNICODE));
    }

    // ---- a mentés ------------------------------------------------------------------

    /**
     * Szerkesztői jog a teszt templomához. Előre megnézzük: hiányában a végpont jogosultsági
     * hibát dobna, pedig az a fejlesztői adatbázis hiánya, nem a kódé.
     */
    private function szerkesztokent(): void {
        $adminUid = DB::table('user')->where('jogok', 'LIKE', '%miserend%')->value('uid');
        if (!$adminUid) {
            self::markTestSkipped('nincs miserend-jogú felhasználó a fejlesztői adatbázisban');
        }
        $GLOBALS['user'] = new \User($adminUid);
        if (!\Eloquent\Church::find($this->churchId)->checkWriteAccess($GLOBALS['user'])) {
            self::markTestSkipped('a teszt-felhasználónak nincs írásjoga');
        }
    }

    /** A valódi mentési út (`Masses::save`), szerkesztői joggal. */
    private function ment(array $mise): void {
        $this->szerkesztokent();

        $vegpont = $this->mentoVegpont();
        $vegpont->tid = $this->churchId;
        $vegpont->save(new ChangeRequest([$mise], []));
    }

    private function ujMise(array $mezok): array {
        return array_merge([
            'id' => -1,
            'churchId' => $this->churchId,
            'title' => 'Szentmise',
            'rite' => 'ROMAN_CATHOLIC',
            'startDate' => self::NAP . 'T10:00:00',
            'lang' => 'hu',
            'rrule' => ['dtstart' => self::NAP . 'T10:00:00', 'freq' => 'daily', 'count' => 1],
        ], $mezok);
    }

    public function testUjMiseneTisztitvaTarolja(): void {
        $this->ment($this->ujMise(['celebrant' => "  Pál   Ferenc \n"]));

        $id = (int) DB::table('cal_masses')->where('church_id', $this->churchId)->max('id');
        self::assertSame('Pál Ferenc', $this->taroltNev($id));
    }

    /**
     * A lényeg: a kiürített mezőből érkező NULL TÖRLI a nevet. A nyers UPDATE csak a kapott
     * kulcsokat írja — ha a kliens kihagyná a kulcsot, a név csendben megmaradna.
     */
    public function testAKifejezettNullTorliANevet(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $this->ment(['id' => $mise->id, 'churchId' => $this->churchId, 'celebrant' => null]);

        self::assertNull($this->taroltNev($mise->id));
    }

    public function testAzUresSzovegIsTorol(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $this->ment(['id' => $mise->id, 'churchId' => $this->churchId, 'celebrant' => '  ']);

        self::assertNull($this->taroltNev($mise->id));
    }

    /** Aki a nevet nem küldi (régi kliens, más mező módosítása), az nem nyúl hozzá. */
    public function testAHianyzoKulcsNemNyulANevhez(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $this->ment(['id' => $mise->id, 'churchId' => $this->churchId, 'title' => 'Igeliturgia']);

        self::assertSame('Pál Ferenc', $this->taroltNev($mise->id));
        self::assertSame('Igeliturgia', DB::table('cal_masses')->where('id', $mise->id)->value('title'));
    }

    public function testANevetMeglevoMisenAtirja(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $this->ment(['id' => $mise->id, 'churchId' => $this->churchId, 'celebrant' => 'Kovács János']);

        self::assertSame('Kovács János', $this->taroltNev($mise->id));
    }

    // ---- javaslat -------------------------------------------------------------------

    /**
     * Javaslat beküldése vendégként, a valódi úton (`handleNewSuggestionPackage`).
     *
     * A kérés törzse a `php://input` helyére kerül. A levelek a fekete lyukba mennek
     * (mail debug 5): a fejlesztői környezet egyébként a mailcatchernek küldené őket.
     *
     * @param  array<int,array<string,mixed>> $javaslatok a kliens `suggestions` tömbje
     * @return int az első csomag azonosítója
     */
    private function bekuld(array $javaslatok): int {
        require_once __DIR__ . '/../../classes/MockPhpInputStreamWrapper.php';

        $GLOBALS['user'] = new \User();
        $elozoDebug = $GLOBALS['config']['mail']['debug'] ?? null;
        $GLOBALS['config']['mail']['debug'] = 5;

        $vegpont = $this->javaslatVegpont();
        \MockPhpInputStreamWrapper::mockPhpInput(json_encode([
            'churchId' => $this->churchId,
            'state' => 'PENDING',
            'senderName' => 'Teszt Beküldő',
            'suggestions' => $javaslatok,
        ]));
        try {
            (new ReflectionMethod(\Html\Ajax\Calendar\Suggestions::class, 'handleNewSuggestionPackage'))
                ->invoke($vegpont);
        } finally {
            // Nem a `restorePhpInput()`: az csak leveszi a sajátját, és utána a teljes
            // php:// séma hiányzik (a php://memory és a php://temp is) a futás végéig.
            stream_wrapper_restore('php');
            $GLOBALS['config']['mail']['debug'] = $elozoDebug;
        }

        return (int) json_decode($vegpont->content, true)['id'];
    }

    /** @return array<string,mixed> a csomag első javaslatának tárolt változásai */
    private function taroltValtozasok(int $csomagId): array {
        $json = DB::table('cal_suggestions')->where('package_id', $csomagId)->value('changes');

        return json_decode((string) $json, true) ?? [];
    }

    /**
     * Javaslatból nem állítható, és így a javaslatról szóló levélbe sem kerül: a levél a
     * tárolt változásokból készül. A kulcs-változatok is kiesnek (a fill() mindet a
     * celebrant oszlopra képezné), a többi változás megmarad.
     */
    public function testABekuldottJavaslatbolKiszuriANevet(): void {
        $csomagId = $this->bekuld([[
            'massState' => 'NEW',
            'changes' => [
                'churchId' => $this->churchId,
                'title' => 'Szentmise',
                'startDate' => self::NAP . 'T10:00:00',
                'celebrant' => 'Pál Ferenc',
                'Celebrant' => 'Kovács János',
                ' celebrant' => 'Kovács János',
                'comment' => 'új alkalom',
            ],
        ]]);

        self::assertSame([
            'churchId' => $this->churchId,
            'title' => 'Szentmise',
            'startDate' => self::NAP . 'T10:00:00',
            'comment' => 'új alkalom',
        ], $this->taroltValtozasok($csomagId));
    }

    /**
     * Egy függő csomag egyetlen MODIFIED javaslattal, majd az elfogadása szerkesztőként,
     * a valódi úton (`handleModifiedPost`).
     *
     * @param  array<string,mixed> $valtozasok a javaslat tárolt `changes` mezője
     * @return array<string,mixed> a végpont válasza
     */
    private function elfogad(int $miseId, array $valtozasok): array {
        $this->szerkesztokent();

        // Az elfogadás menti a templomot (`frissites`), a `Church::save()` pedig jóváhagyott
        // templomnál a közös Elasticsearch-indexbe írna — azt a rollback nem vonja vissza.
        // Nem jóváhagyott templomnál csak egy üres törlés megy ki.
        DB::table('templomok')->where('id', $this->churchId)->update(['ok' => 'n']);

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

        $vegpont = $this->javaslatVegpont();
        (new ReflectionMethod(\Html\Ajax\Calendar\Suggestions::class, 'handleModifiedPost'))
            ->invoke($vegpont, 'accept', $csomagId, ['state' => 'ACCEPTED']);

        return json_decode($vegpont->content, true);
    }

    /**
     * Egy korábban, még szűrés nélkül tárolt függő javaslatot az elfogadás szűr ki.
     * A többi változás átmegy.
     */
    public function testAJavaslatElfogadasaNemIrjaAtANevet(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $this->elfogad($mise->id, ['celebrant' => 'Hamis Név', 'comment' => 'elfogadva']);

        self::assertSame('Pál Ferenc', $this->taroltNev($mise->id));
        self::assertSame('elfogadva', DB::table('cal_masses')->where('id', $mise->id)->value('comment'));
    }

    /**
     * Kézzel összerakott kérés: a „Celebrant" kulcsot a szerkesztő a felületen nem látja,
     * a fill() viszont a celebrant oszlopba írná. Az elfogadás ezt is kiszűri.
     */
    public function testAzElfogadasAKulcsValtozatotIsKiszuri(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $this->elfogad($mise->id, ['Celebrant' => 'Hamis Név', 'celebrant ' => 'Hamis Név', 'comment' => 'elfogadva']);

        self::assertSame('Pál Ferenc', $this->taroltNev($mise->id));
        self::assertSame('elfogadva', DB::table('cal_masses')->where('id', $mise->id)->value('comment'));
    }

    /**
     * A javaslatkezelő felület ebből a válaszból építi újra a naptárait. Ha innen hiányozna
     * a név, elfogadás után újratöltésig eltűnne.
     */
    public function testAJavaslatElfogadasValaszaIsViszi(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);

        $valasz = $this->elfogad($mise->id, ['comment' => 'elfogadva']);

        self::assertSame('Pál Ferenc', $valasz['calendarMasses'][0]['celebrant']);
    }
}
