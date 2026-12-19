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
 * Minden időpont EGY rögzített pillanathoz képest, hogy a másodpercváltás ne billentse a
 * teszteket. Tranzakcióban fut, tearDown-ban rollback.
 */
final class ManualConfessionValidityTest extends TestCase {

    private const PERC = 60;
    private const ORA = 3600;

    private int $churchId;
    private int $most;

    protected function setUp(): void {
        DB::beginTransaction();

        $this->most = time();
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
        return \Eloquent\Church::find($this->churchId)->confessionStatus;
    }

    private function szakaszok(): array {
        return \Eloquent\Church::find($this->churchId)
            ->getConfessions('-40 days', \Eloquent\Church::CONFESSION_TOLERANCE);
    }

    /* ---- élő állapot ---- */

    /** A toleranciánál hosszabb, kifejezetten kért gyóntatás nem alszik ki idő előtt. */
    public function testAManualOnLastsBeyondTheTolerance(): void {
        $this->kezi('ON', -3 * self::ORA, +1 * self::ORA);

        self::assertSame('ON', $this->statusz());
    }

    /** A lejárt kézi bekapcsolás nem hirdet gyóntatást, akkor sem, ha a tolerancián belül van. */
    public function testAnExpiredManualOnIsOff(): void {
        $this->kezi('ON', -90 * self::PERC, -30 * self::PERC);

        self::assertSame('OFF', $this->statusz());
    }

    /** Ugyanilyen korú sor `until` nélkül: a tolerancia dönt — az érzékelő nem változik. */
    public function testWithoutUntilTheToleranceStillDecides(): void {
        $this->erzekelo('ON', -90 * self::PERC);

        self::assertSame('ON', $this->statusz());
    }

    /** Ugyanabban a másodpercben BE, majd KI: a később beírt sor dönt. */
    public function testOnAndOffInTheSameSecondIsOff(): void {
        $this->kezi('ON', -1 * self::PERC, +59 * self::PERC);
        $this->kezi('OFF', -1 * self::PERC);

        self::assertSame('OFF', $this->statusz());
    }

    /** A hosszabbítás felülírja a régi véget. */
    public function testARepeatedOnExtendsIt(): void {
        $this->kezi('ON', -100 * self::PERC, -40 * self::PERC);
        $this->kezi('ON', -50 * self::PERC, +10 * self::PERC);

        self::assertSame('ON', $this->statusz());
    }

    /* ---- szakaszok (templomoldal, naptár) ---- */

    /** A lejárt kézi szakasz az `until`-nál ér véget, nem a tolerancia végén. */
    public function testAnExpiredManualPeriodEndsAtItsUntil(): void {
        $this->kezi('ON', -90 * self::PERC, -30 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-30 * self::PERC), $szakaszok[0]['end']);
        self::assertSame(self::ORA, $szakaszok[0]['duration']);
    }

    /** A még érvényes kézi szakasz nyitva marad („még tart"), a tolerancián túl is. */
    public function testAValidManualPeriodStaysOpen(): void {
        $this->kezi('ON', -100 * self::PERC, +20 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertArrayNotHasKey('end', $szakaszok[0], 'még tart');
    }

    /** A hosszabbítás nem nyit új szakaszt: a kezdet marad, a vég tolódik. */
    public function testAnExtensionKeepsTheStart(): void {
        $this->kezi('ON', -100 * self::PERC, -40 * self::PERC);
        $this->kezi('ON', -50 * self::PERC, -10 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame($this->ido(-100 * self::PERC), $szakaszok[0]['start']);
        self::assertSame($this->ido(-10 * self::PERC), $szakaszok[0]['end']);
    }

    /** Ha a következő jelzés már a lejárat után jön, az előző szakasz a lejáratnál zárult. */
    public function testALaterRowClosesTheManualPeriodAtItsUntil(): void {
        $this->kezi('ON', -5 * self::ORA, -4 * self::ORA);
        $this->kezi('ON', -30 * self::PERC, +30 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(2, $szakaszok);
        self::assertSame($this->ido(-4 * self::ORA), $szakaszok[0]['end']);
        self::assertArrayNotHasKey('end', $szakaszok[1]);
    }

    /** A kikapcsolás az `until` előtt is lezárja. */
    public function testAnOffBeforeUntilClosesIt(): void {
        $this->kezi('ON', -60 * self::PERC, +1 * self::ORA);
        $this->kezi('OFF', -20 * self::PERC);

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame(40 * self::PERC, $szakaszok[0]['duration']);
        self::assertSame('OFF', $this->statusz());
    }
}
