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

        $minta = (array) DB::table('templomok')->where('ok', 'i')->first();
        $this->churchId = szabadTemplomId();
        $minta['id'] = $this->churchId;
        $minta['nev'] = 'Celebráns-teszt templom';
        $minta['ok'] = 'i';
        DB::table('templomok')->insert($minta);
    }

    protected function tearDown(): void {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $GLOBALS['user'] = new \User();
        parent::tearDown();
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

        $vegpont = (new ReflectionClass(\Html\Ajax\Calendar\Church::class))->newInstanceWithoutConstructor();
        $misek = $vegpont->getEventsByChurchId($this->churchId);

        self::assertSame('Pál Ferenc', $misek[0]['celebrant']);
    }

    /**
     * A szerkesztő a mentés válaszával írja felül a saját állapotát. Ha innen hiányozna a
     * név, mentés után eltűnne a felületéről, és újratöltésig nem tudná módosítani.
     */
    public function testASzerkesztoMentesValaszaIsViszi(): void {
        $this->mise(['celebrant' => 'Pál Ferenc']);

        $vegpont = (new ReflectionClass(\Html\Ajax\Calendar\Masses::class))->newInstanceWithoutConstructor();
        $misek = $vegpont->getByChurchId($this->churchId);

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
     * Szerkesztői jog a teszt templomához. Előre megnézzük: hiányában a végpontok
     * `exit`-tel zárnának (`sendJsonError`), és vele a teljes tesztfutás.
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

        $vegpont = (new ReflectionClass(\Html\Ajax\Calendar\Masses::class))->newInstanceWithoutConstructor();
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
     * Javaslatból nem állítható. A beküldéskor a szerver kiszűri; egy korábban, még szűrés
     * nélkül tárolt függő javaslatot pedig az elfogadás szűr ki. A többi változás átmegy.
     */
    public function testAJavaslatElfogadasaNemIrjaAtANevet(): void {
        $mise = $this->mise(['celebrant' => 'Pál Ferenc']);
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
            'mass_id' => $mise->id,
            'mass_state' => 'MODIFIED',
            'changes' => json_encode(['celebrant' => 'Hamis Név', 'comment' => 'elfogadva']),
            'created_at' => $most,
            'updated_at' => $most,
        ]);

        $vegpont = (new ReflectionClass(\Html\Ajax\Calendar\Suggestions::class))->newInstanceWithoutConstructor();
        (new ReflectionMethod($vegpont, 'handleModifiedPost'))->invoke($vegpont, 'accept', $csomagId, ['state' => 'ACCEPTED']);

        self::assertSame('Pál Ferenc', $this->taroltNev($mise->id));
        self::assertSame('elfogadva', DB::table('cal_masses')->where('id', $mise->id)->value('comment'));
    }
}
