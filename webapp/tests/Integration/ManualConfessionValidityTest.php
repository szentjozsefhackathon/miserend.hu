<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #285: a kézi kapcsolás a saját `until`-jáig él, nem a toleranciáig.
 *
 * Az érzékelő 10 percenként újra jelez, ezért nála a „még tart?" kérdésre a tolerancia
 * (Church::CONFESSION_TOLERANCE, #884 óta két óra) a jó válasz. A telefon nem jelez újra:
 * ha a toleranciát kapná, a 60 perces bekapcsolás két óráig hirdetné a gyóntatást, a négy
 * órás pedig két óra után kialudna. A sor ezért hordozza a saját végét.
 *
 * Minden időpont egy rögzített „most"-hoz képest, és a számítás is ezt a „most"-ot kapja
 * (#968), nem a valódi órát: így az eredmény nem függ attól, mikor fut a teszt. Az időfüggő
 * esetek egy átlagos napon és az óraátállítások körül is lefutnak. Tranzakcióban fut,
 * tearDown-ban rollback.
 */
final class ManualConfessionValidityTest extends TestCase {

    private const PERC = 60;
    private const ORA = 3600;

    private int $churchId;

    /** A rögzített „most": minden sor és minden számítás ehhez képest. */
    private int $most;

    protected function setUp(): void {
        DB::beginTransaction();

        $this->churchId = szabadTemplomId();
        DB::table('templomok')->insert([
            'id' => $this->churchId, 'nev' => 'Kézi gyóntatás teszt', 'ok' => 'i',
            'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();
    }

    /**
     * Egy átlagos nap, és az óraátállítások körüli pillanatok (l. ConfessionDisplayLengthTest).
     *
     * Az őszi átállítás előtti 01:30 kimarad: onnan a kért vég a kétszer előforduló
     * 02:00–03:00 órába esne, ahol a helyi időként tárolt időpont kétértelmű. Ez a tárolás
     * ismert korlátja (#968), nem ennek a tesztnek a tárgya.
     */
    public static function orak(): array {
        return [
            'átlagos nap'                        => ['2026-08-20 12:00:00 +02:00'],
            'tavaszi átállítás előtt fél órával' => ['2026-03-29 01:30:00 +01:00'],
            'tavaszi átállítás után'             => ['2026-03-29 03:30:00 +02:00'],
            'őszi átállítás előtti reggel'       => ['2026-10-24 06:05:00 +02:00'],
            'őszi átállítás után'                => ['2026-10-25 12:00:00 +01:00'],
        ];
    }

    private function ora(string $most): void {
        $this->most = strtotime($most);
    }

    private function ido(int $eltolas): string {
        return date('Y-m-d H:i:s', $this->most + $eltolas);
    }

    /** Kézi sor a telefonról; az időpontok másodpercben, a rögzített pillanathoz képest. */
    private function kezi(string $status, int $mikor, ?int $meddig = null): void {
        DB::table('confessions')->insert([
            'deduplicationId' => bin2hex(random_bytes(8)) . '-' . bin2hex(random_bytes(4)),
            'church_id' => $this->churchId,
            'local_id' => \Api\Confession::MOBIL_LOCAL_ID,
            'status' => $status,
            'timestamp' => $this->ido($mikor),
            'until' => $meddig === null ? null : $this->ido($meddig),
            'user_id' => 1,
            'fulldata' => '{}',
        ]);
    }

    /** Érzékelő-sor: nincs `until`. */
    private function erzekelo(string $status, int $mikor): void {
        DB::table('confessions')->insert([
            'deduplicationId' => bin2hex(random_bytes(8)) . '-' . bin2hex(random_bytes(4)),
            'church_id' => $this->churchId,
            'local_id' => 1,
            'status' => $status,
            'timestamp' => $this->ido($mikor),
            'fulldata' => '{}',
        ]);
    }

    private function statusz() {
        return \Eloquent\Church::find($this->churchId)->confessionStatusAt($this->most);
    }

    private function szakaszok(): array {
        return \Eloquent\Church::find($this->churchId)->getConfessions(
            '-40 days', \Eloquent\Church::CONFESSION_TOLERANCE, \Eloquent\Church::CONFESSION_MAX_DISPLAY, $this->most);
    }

    /* ---- élő állapot ---- */

    /**
     * A toleranciánál hosszabb, kifejezetten kért gyóntatás nem alszik ki idő előtt.
     *
     * @dataProvider orak
     */
    public function testAManualOnLastsBeyondTheTolerance(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -3 * self::ORA, +1 * self::ORA);

        self::assertSame('ON', $this->statusz());
    }

    /**
     * A lejárt kézi bekapcsolás nem hirdet gyóntatást, akkor sem, ha a tolerancián belül van.
     *
     * @dataProvider orak
     */
    public function testAnExpiredManualOnIsOff(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -90 * self::PERC, -30 * self::PERC);

        self::assertSame('OFF', $this->statusz());
    }

    /**
     * Ugyanilyen korú sor `until` nélkül: a tolerancia dönt — az érzékelő nem változik.
     *
     * @dataProvider orak
     */
    public function testWithoutUntilTheToleranceStillDecides(string $most): void {
        $this->ora($most);
        $this->erzekelo('ON', -90 * self::PERC);

        self::assertSame('ON', $this->statusz());
    }

    /**
     * Ugyanabban a másodpercben BE, majd KI: a később beírt sor dönt.
     *
     * @dataProvider orak
     */
    public function testOnAndOffInTheSameSecondIsOff(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -1 * self::PERC, +59 * self::PERC);
        $this->kezi('OFF', -1 * self::PERC);

        self::assertSame('OFF', $this->statusz());
    }

    /**
     * A hosszabbítás felülírja a régi véget, akkor is, ha a hosszabbító ON már régebbi a
     * toleranciánál: az élő állapot a sor `until`-ját nézi, nem a korát.
     *
     * @dataProvider orak
     */
    public function testARepeatedOnExtendsIt(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -4 * self::ORA, -2 * self::ORA);
        $this->kezi('ON', -150 * self::PERC, +10 * self::PERC);

        self::assertSame('ON', $this->statusz());
    }

    /**
     * Az újabb ON akkor is felülírja a véget, ha rövidít. Minden telefon ugyanaz a kapcsoló:
     * ha a pap hat órára kapcsolt be, a tablet `until` nélküli (60 perces) ON-ja levágja.
     *
     * @dataProvider orak
     */
    public function testALaterOnWithAnEarlierUntilShortensIt(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -75 * self::PERC, +285 * self::PERC);
        $this->kezi('ON', -65 * self::PERC, -5 * self::PERC);

        self::assertSame('OFF', $this->statusz());

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-75 * self::PERC), $szakaszok[0]['start']);
        self::assertSame($this->ido(-5 * self::PERC), $szakaszok[0]['end']);
    }

    /* ---- szakaszok (templomoldal, naptár) ---- */

    /**
     * A lejárt kézi szakasz az `until`-nál ér véget, nem a tolerancia végén.
     *
     * @dataProvider orak
     */
    public function testAnExpiredManualPeriodEndsAtItsUntil(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -90 * self::PERC, -30 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-30 * self::PERC), $szakaszok[0]['end']);
        self::assertSame(self::ORA, $szakaszok[0]['duration']);
    }

    /**
     * A még érvényes kézi szakasz nyitva marad („még tart"), amíg a megjelenítési korláton
     * (CONFESSION_MAX_DISPLAY) belül van.
     *
     * @dataProvider orak
     */
    public function testAValidManualPeriodStaysOpen(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -100 * self::PERC, +20 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertArrayNotHasKey('end', $szakaszok[0], 'még tart');
    }

    /**
     * A két óránál régebben indult, még érvényes kézi szakasz a naptárban két óránál
     * lezárul, a jelző közben ON marad.
     *
     * Ez a #884-es megjelenítési korlát (CONFESSION_MAX_DISPLAY) ismert mellékhatása, nem
     * cél: ha a korlát változik, ez a teszt szándékosan változzon vele.
     *
     * @dataProvider orak
     */
    public function testAValidManualPeriodIsCappedAtTheDisplayLimit(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -150 * self::PERC, +20 * self::PERC);

        self::assertSame('ON', $this->statusz(), 'a jelző az until-ig ON');

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame(2 * self::ORA, $szakaszok[0]['duration']);
        self::assertSame($this->ido(-30 * self::PERC), $szakaszok[0]['end'], 'kezdet + két óra');
    }

    /**
     * A hosszabbítás nem nyit új szakaszt: a kezdet marad, a vég tolódik.
     *
     * @dataProvider orak
     */
    public function testAnExtensionKeepsTheStart(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -100 * self::PERC, -40 * self::PERC);
        $this->kezi('ON', -50 * self::PERC, -10 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-100 * self::PERC), $szakaszok[0]['start']);
        self::assertSame($this->ido(-10 * self::PERC), $szakaszok[0]['end']);
    }

    /**
     * Ha a következő jelzés már a lejárat után jön, az előző szakasz a lejáratnál zárult.
     *
     * @dataProvider orak
     */
    public function testALaterRowClosesTheManualPeriodAtItsUntil(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -5 * self::ORA, -4 * self::ORA);
        $this->kezi('ON', -30 * self::PERC, +30 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(2, $szakaszok);
        self::assertSame($this->ido(-4 * self::ORA), $szakaszok[0]['end']);
        self::assertArrayNotHasKey('end', $szakaszok[1]);
    }

    /**
     * A kikapcsolás az `until` előtt is lezárja.
     *
     * @dataProvider orak
     */
    public function testAnOffBeforeUntilClosesIt(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -60 * self::PERC, +1 * self::ORA);
        $this->kezi('OFF', -20 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame(40 * self::PERC, $szakaszok[0]['duration']);
        self::assertSame('OFF', $this->statusz());
    }

    /* ---- több eszköz ---- */

    /**
     * A futó szakaszba lépő második eszköz nem tolja el a kezdetet: az érzékelő kapcsolt be
     * előbb, a telefon később.
     *
     * @dataProvider orak
     */
    public function testASecondDeviceDoesNotMoveTheStart(string $most): void {
        $this->ora($most);
        $this->erzekelo('ON', -60 * self::PERC);
        $this->kezi('ON', -30 * self::PERC, +30 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-60 * self::PERC), $szakaszok[0]['start']);
        self::assertArrayNotHasKey('end', $szakaszok[0], 'még tart');
    }

    /**
     * Fordítva is: a telefon kapcsolt be előbb, az érzékelő később.
     *
     * @dataProvider orak
     */
    public function testASensorJoiningAManualSessionDoesNotMoveTheStart(string $most): void {
        $this->ora($most);
        $this->kezi('ON', -50 * self::PERC, +10 * self::PERC);
        $this->erzekelo('ON', -30 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-50 * self::PERC), $szakaszok[0]['start']);
    }

    /* ---- a migráció előtt ---- */

    /**
     * Az új oszlopok nélkül az olvasó oldal nem száll el, az érzékelő úgy működik, mint eddig.
     *
     * A naptár minden templomnál lekéri a szakaszokat, sor nélkül is. Ha a lekérdezés
     * felsorolná a még hiányzó `until`-t, a migráció előtt kitelepített kód minden templom
     * naptárát elvinné. A migráció előtti táblát egy azonos nevű ideiglenes tábla adja: ez
     * csak erre a kapcsolatra szól, és eltakarja a valódit.
     */
    public function testTheReadSideWorksWithoutTheNewColumns(): void {
        $this->ora('2026-08-20 12:00:00 +02:00');
        DB::statement("CREATE TEMPORARY TABLE confessions (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            deduplicationId CHAR(36) NOT NULL,
            church_id INT NOT NULL,
            local_id INT NOT NULL,
            `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            fulldata LONGTEXT NOT NULL,
            status ENUM('ON','OFF') NOT NULL
        )");
        try {
            $this->erzekelo('ON', -30 * self::PERC);

            self::assertSame('ON', $this->statusz());

            $szakaszok = $this->szakaszok();

            self::assertCount(1, $szakaszok);
            self::assertSame($this->ido(-30 * self::PERC), $szakaszok[0]['start']);
            self::assertArrayNotHasKey('end', $szakaszok[0], 'még tart');
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS confessions');
        }
    }
}
