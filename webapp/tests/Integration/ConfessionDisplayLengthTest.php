<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #884: két óra a leghosszabb megjelenített gyóntatás.
 *
 * A `getConfessions()` a le nem zárt szakaszt a toleranciával zárta le — 20 órával.
 * Élő státusznak („most van gyóntatás") ez elmegy, megjelenített eseménynek viszont
 * nem: a naptárban 20 órás gyóntatás-blokk keletkezett belőle. Mérve, valódi adaton:
 *
 *   GET /ajax/calendar/church/1252
 *     { id: "confession_1", title: "Gyóntatás", duration: 72000 }   <- 20 óra
 *
 * Ez az az eset, amikor a pap bekapcsolta és kikapcsolni elfelejtette. borazslo
 * döntése: legyen két óra.
 *
 * Óraátállítás: a teszt rögzített órával fut, nem a valódival. Eddig a „most" a futás
 * pillanata volt, a kód pedig az időtartamokat a faliórához adta, így a teszt az
 * átállítás előtti órákban elbukott — a CI-ban 2026-10-24 reggel 72000 helyett 75600
 * jött ki. Minden időfüggő eset lefut egy átlagos napon és mindkét átállítás mindkét
 * oldalán.
 */
final class ConfessionDisplayLengthTest extends TestCase {

    private int $churchId;

    /** A rögzített „most": minden jelzés és minden számítás ehhez képest. */
    private int $most;

    protected function setUp(): void {
        DB::beginTransaction();

        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'Gyóntatás teszt', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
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
     * Egy átlagos nap, és mindkét óraátállítás mindkét oldala.
     *
     * Az eltolás ki van írva, hogy ne a teszt időzónáján múljon, melyik pillanatról van
     * szó. Az „előtt" órákból a régi számítás „2 hours"-a vagy „20 hours"-a átnyúlt az
     * átállításon; az „után" órákból a jelzések visszafelé nyúlnak át rajta.
     */
    public static function orak(): array {
        return [
            'átlagos nap'                        => ['2026-08-20 12:00:00 +02:00'],
            'tavaszi átállítás előtt fél órával' => ['2026-03-29 01:30:00 +01:00'],
            'tavaszi átállítás után'             => ['2026-03-29 03:30:00 +02:00'],
            'őszi átállítás előtti reggel (CI)'  => ['2026-10-24 06:05:00 +02:00'],
            'őszi átállítás előtt másfél órával' => ['2026-10-25 01:30:00 +02:00'],
            'őszi átállítás után'                => ['2026-10-25 12:00:00 +01:00'],
        ];
    }

    private function ora(string $most): void {
        $this->most = strtotime($most);
    }

    /**
     * Egy jelzés az érzékelőtől. `$mikor` a rögzített „most"-hoz képest, strtotime-alakban,
     * de abszolút időben: a „-30 hours" pontosan 30 óra, átállítás ide vagy oda.
     */
    private function jelzes(string $status, string $mikor, int $localId = 1): void {
        $pillanat = (new \DateTimeImmutable('@' . $this->most))->modify($mikor)->getTimestamp();

        DB::table('confessions')->insert([
            'deduplicationId' => bin2hex(random_bytes(8)) . '-' . bin2hex(random_bytes(4)),
            'church_id' => $this->churchId,
            'local_id' => $localId,
            'status' => $status,
            'timestamp' => date('Y-m-d H:i:s', $pillanat),
            'fulldata' => '{}',
        ]);
    }

    private function szakaszok($max = \Eloquent\Church::CONFESSION_MAX_DISPLAY): array {
        return \Eloquent\Church::find($this->churchId)->getConfessions('-40 days', '20 hours', $max, $this->most);
    }

    private function allapot() {
        return \Eloquent\Church::find($this->churchId)->confessionStatusAt($this->most);
    }

    /**
     * A LÉNYEG: a le nem zárt szakasz két óra, nem húsz.
     *
     * @dataProvider orak
     */
    public function testAnUnclosedSessionIsCappedAtTwoHours(string $most): void {
        $this->ora($most);
        $this->jelzes('ON', '-30 hours');

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame(7200, $szakaszok[0]['duration'], 'ket ora, nem husz');
    }

    /** A korlát tényleg a beállított érték, nem véletlen szám. */
    public function testTheCapIsTheDeclaredConstant(): void {
        self::assertSame('2 hours', \Eloquent\Church::CONFESSION_MAX_DISPLAY);
    }

    /**
     * A rövid, valóban lezárt szakaszhoz nem nyúlunk.
     *
     * @dataProvider orak
     */
    public function testAShortClosedSessionIsUntouched(string $most): void {
        $this->ora($most);
        $this->jelzes('ON',  '-3 hours');
        $this->jelzes('OFF', '-3 hours +45 minutes');

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame(45 * 60, $szakaszok[0]['duration']);
    }

    /**
     * A hosszú, lezárt szakasz is visszavágódik — a vég a kezdethez igazodik.
     *
     * @dataProvider orak
     */
    public function testALongClosedSessionIsCappedAndTheEndMovesBack(string $most): void {
        $this->ora($most);
        $this->jelzes('ON',  '-10 hours');
        $this->jelzes('OFF', '-5 hours');

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertSame(7200, $szakaszok[0]['duration']);
        self::assertSame(
            strtotime($szakaszok[0]['start']) + 7200,
            strtotime($szakaszok[0]['end']),
            'a vegnek a kezdet + ket ora-nak kell lennie'
        );
    }

    /**
     * A tényleg folyamatban lévő szakasz marad „még tart".
     *
     * A panel abból tudja, hogy nincs `end` kulcsa. Ha ezt is lezárnánk, a látogató
     * azt látná, hogy vége, holott épp most gyóntatnak.
     *
     * @dataProvider orak
     */
    public function testAGenuinelyOngoingSessionStaysOpen(string $most): void {
        $this->ora($most);
        $this->jelzes('ON', '-20 minutes');

        $szakaszok = $this->szakaszok();

        self::assertCount(1, $szakaszok);
        self::assertArrayNotHasKey('end', $szakaszok[0], 'meg tart — nincs vege');
        self::assertSame(20 * 60, $szakaszok[0]['duration']);
    }

    /**
     * Korlát nélkül a nyers, toleranciával lezárt érték jön — a kiskapu megmarad.
     *
     * Ez bukott a CI-ban 2026-10-24 reggel: a „20 hours" az őszi átállításon átnyúlva
     * 21 óra lett.
     *
     * @dataProvider orak
     */
    public function testWithoutACapTheRawToleranceValueComesBack(string $most): void {
        $this->ora($most);
        $this->jelzes('ON', '-30 hours');

        $szakaszok = $this->szakaszok(null);

        self::assertCount(1, $szakaszok);
        self::assertSame(20 * 3600, $szakaszok[0]['duration'], 'korlat nelkul a 20 oras tolerancia');
    }

    /* ---- Az ÉLŐ állapot (a templomoldal jelzője) ---- */

    /**
     * A LÉNYEG: az elfelejtett kikapcsolás nem hirdet gyóntatást másnap délig.
     *
     * Eddig 20 óra volt a „még tart?" ablak, tehát egy reggel bekapcsolt és kikapcsolni
     * elfelejtett jelzés estig-másnapig azt írta ki, hogy „Most van gyóntatás a
     * helyszínen!". Ez a látogatót odaviszi hiába — ennél rosszabbat nem is tehetünk.
     *
     * @dataProvider orak
     */
    public function testAForgottenSwitchDoesNotAdvertiseConfession(string $most): void {
        $this->ora($most);
        $this->jelzes('ON', '-5 hours');

        self::assertSame('OFF', $this->allapot());
    }

    /**
     * A valóban futó gyóntatás továbbra is látszik.
     *
     * @dataProvider orak
     */
    public function testAnOngoingConfessionIsStillOn(string $most): void {
        $this->ora($most);
        $this->jelzes('ON', '-20 minutes');

        self::assertSame('ON', $this->allapot());
    }

    /**
     * A határ pontosan a konstans: két órán belül igen, azon túl nem.
     *
     * @dataProvider orak
     */
    public function testTheLiveWindowIsExactlyTwoHours(string $most): void {
        $this->ora($most);
        $this->jelzes('ON', '-119 minutes');
        self::assertSame('ON', $this->allapot());

        DB::table('confessions')->where('church_id', $this->churchId)->delete();

        $this->jelzes('ON', '-121 minutes');
        self::assertSame('OFF', $this->allapot());
    }

    /**
     * Kikapcsolt jelzés: nem gyóntatnak.
     *
     * @dataProvider orak
     */
    public function testAnOffSignalMeansNoConfession(string $most): void {
        $this->ora($most);
        $this->jelzes('ON',  '-40 minutes');
        $this->jelzes('OFF', '-10 minutes');

        self::assertSame('OFF', $this->allapot());
    }

    /**
     * Adat nélkül `false` — ez NEM ugyanaz, mint az 'OFF'.
     *
     * A `false` azt jelenti, hogy ebben a templomban nincs érzékelő; a felület ilyenkor
     * mást ír ki („Nincs jelzőkapcsoló"), mint amikor van, de épp nem gyóntatnak.
     */
    public function testWithoutAnySignalTheStatusIsFalse(): void {
        self::assertFalse(\Eloquent\Church::find($this->churchId)->confessionStatus);
    }

    /** Az élő ablak konstansból jön, és két óra. */
    public function testTheLiveToleranceIsTheDeclaredConstant(): void {
        self::assertSame('2 hours', \Eloquent\Church::CONFESSION_TOLERANCE);
    }

    /**
     * A „20 hours" nem maradhat beégetve sehol.
     *
     * A #884-ben pont az volt a baj, hogy ugyanaz az érték három helyen állt külön
     * (`church.php` kétszer, `ajax/calendar/church.php` egyszer). Ha valaki
     * visszacsempészi, itt derül ki, nem élesben.
     */
    public function testTheToleranceIsNotHardcodedAnywhere(): void {
        foreach (['classes/eloquent/church.php', 'classes/html/ajax/calendar/church.php'] as $fajl) {
            self::assertStringNotContainsString("'20 hours'", file_get_contents(PATH . $fajl),
                "beégetett tolerancia: $fajl");
        }
    }

    /**
     * Időtartamot nem mérünk a faliórához.
     *
     * A rögzített órás esetek ezt nem fogják meg: a `time()` nem injektálható, így a régi
     * `strtotime($tartam) - time()` alak egy átlagos napon zöld, és csak az óraátállítás
     * előtti órákban bukik, ahogy a CI-ban 2026-10-24 reggel. Ezért a forrást nézem,
     * kommentek nélkül: a `church.php` docblockja idézi a régi alakot.
     */
    public function testNoDurationIsMeasuredAgainstTheWallClock(): void {
        foreach (['classes/eloquent/church.php', 'classes/html/ajax/calendar/church.php'] as $fajl) {
            $kod = '';
            foreach (token_get_all(file_get_contents(PATH . $fajl)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $kod .= is_array($token) ? $token[1] : $token;
            }
            preg_match_all('/strtotime\([^;]*?\)\s*-\s*time\(\)/', $kod, $talalatok);
            self::assertSame([], $talalatok[0], "faliórához mért időtartam: $fajl");
        }
    }

    /**
     * Több szakasz esetén mindegyikre külön érvényes a korlát.
     *
     * @dataProvider orak
     */
    public function testEveryPeriodIsCappedSeparately(string $most): void {
        $this->ora($most);
        $this->jelzes('ON',  '-3 days');
        $this->jelzes('OFF', '-3 days +30 minutes');
        $this->jelzes('ON',  '-2 days');
        $this->jelzes('OFF', '-2 days +9 hours');

        $szakaszok = $this->szakaszok();

        self::assertCount(2, $szakaszok);
        self::assertSame(30 * 60, $szakaszok[0]['duration'], 'a rovid marad');
        self::assertSame(7200, $szakaszok[1]['duration'], 'a hosszu visszavagodik');
    }
}
