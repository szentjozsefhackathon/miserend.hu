<?php

use PHPUnit\Framework\TestCase;

/**
 * #921: ki tartja a misét — a celebráns neve.
 *
 * Személyes adat, ezért két szabály őrzi. A modell alapból nem adja ki
 * (`$hidden`): csak a templom naptára kéri ki, név szerint. Javaslatból pedig nem
 * állítható: a kitöltés a szerkesztő vállalása, hogy az érintett hozzájárult.
 */
class CalMassCelebrantTest extends TestCase {

    // ---- a név tisztítása --------------------------------------------------------

    public function testASzokozoketLevagjaEsOsszevonja(): void {
        self::assertSame('Pál Ferenc', \Eloquent\CalMass::normalizeCelebrant("  Pál \t  Ferenc \n"));
    }

    /**
     * A kliens (`MassUtil.normalizeCelebrant`) ugyanígy bánik velük. Ha a kettő eltérne,
     * a kliens a tárolt nevet „megváltozottnak" látná: fantom-javaslat (#352).
     */
    public function testANemTorhetoSzokoztEsALathatatlanJeletIsSzokoznekVeszi(): void {
        self::assertSame('Pál Ferenc', \Eloquent\CalMass::normalizeCelebrant("Pál\u{00A0}Ferenc"));
        self::assertSame('Pál Ferenc', \Eloquent\CalMass::normalizeCelebrant("Pál\u{200B}Ferenc"));
    }

    public function testACimkeketEltavolitja(): void {
        self::assertSame('Pál Ferenc', \Eloquent\CalMass::normalizeCelebrant('<b>Pál Ferenc</b>'));
    }

    /** A kiürített mező NULL, nem üres szöveg: így a mentés tényleg törli a nevet. */
    public function testAzUresErtekNull(): void {
        self::assertNull(\Eloquent\CalMass::normalizeCelebrant(''));
        self::assertNull(\Eloquent\CalMass::normalizeCelebrant("   \n "));
        self::assertNull(\Eloquent\CalMass::normalizeCelebrant(null));
    }

    public function testNemSzovegesErtekNemKerulAzOszlopba(): void {
        self::assertNull(\Eloquent\CalMass::normalizeCelebrant(['Pál Ferenc']));
        self::assertNull(\Eloquent\CalMass::normalizeCelebrant(true));
    }

    /** Az oszlop 100 karakteres; a vágás karakterre megy, nem bájtra (ékezetek). */
    public function testSzazKarakternelLevagja(): void {
        $nev = \Eloquent\CalMass::normalizeCelebrant(str_repeat('é', 150));

        self::assertSame(\Eloquent\CalMass::CELEBRANT_MAX_LENGTH, mb_strlen($nev));
        self::assertSame(str_repeat('é', 100), $nev);
    }

    /** A BMP-n kívüli jelet sem vágja félbe (a kliens is karakterre vág). */
    public function testABmpnKivuliJeletSemVagjaFelbe(): void {
        $nev = \Eloquent\CalMass::normalizeCelebrant(str_repeat("\u{1F54A}", 150));

        self::assertSame(str_repeat("\u{1F54A}", 100), $nev);
    }

    // ---- a modell alapból nem adja ki --------------------------------------------

    /**
     * A kereső találati oldala és a Horarios de Misa a `toArray()`-ből dolgozik. Ha a név
     * ott megjelenne, egy országos, név szerint kereshető kivezetés lenne belőle.
     */
    public function testAToArrayAlapbolNemAdjaKi(): void {
        $mise = new \Eloquent\CalMass(['celebrant' => 'Pál Ferenc', 'title' => 'Szentmise']);

        self::assertArrayNotHasKey('celebrant', $mise->toArray());
        self::assertSame('Szentmise', $mise->toArray()['title']);
    }

    public function testKifejezettKeresreKiadja(): void {
        $mise = new \Eloquent\CalMass(['celebrant' => 'Pál Ferenc']);

        self::assertSame('Pál Ferenc', $mise->makeVisible('celebrant')->toArray()['celebrant']);
    }

    // ---- javaslatból nem állítható ------------------------------------------------

    public function testAJavaslatbolKiszuriANevet(): void {
        $szurt = \Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields(
            ['title' => 'Szentmise', 'celebrant' => 'Pál Ferenc', 'comment' => 'x']
        );

        self::assertSame(['title' => 'Szentmise', 'comment' => 'x'], $szurt);
    }

    /** A kiürítés szándéka sem mehet át javaslatból: a NULL is a szerkesztőé. */
    public function testAJavaslatbolATorlestIsKiszuri(): void {
        $szurt = \Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields(['celebrant' => null]);

        self::assertSame([], $szurt);
    }

    /**
     * A `CalModel::fill()` a kulcsot `Str::snake()`-kel képezi oszlopra: a „Celebrant", a
     * „ celebrant" és a „celebrant " is a celebrant oszlopba írna. Egyik sem juthat át.
     */
    public function testAJavaslatbolAKulcsValtozatokatIsKiszuri(): void {
        foreach (['Celebrant', ' celebrant', 'celebrant ', "celebrant\t", "Celebrant\n"] as $kulcs) {
            $szurt = \Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields([$kulcs => 'Pál Ferenc', 'comment' => 'x']);

            self::assertSame(['comment' => 'x'], $szurt, json_encode($kulcs));
        }
    }

    /**
     * A lényeg a fill() felől nézve: szűrés után semmilyen kulcsból nem kerülhet név az
     * oszlopba. A csupa nagybetűs alakot a fill() más, nem létező oszlopra képezi.
     */
    public function testSzuresUtanAFillSemmilyenKulcsbolNemIrNevet(): void {
        foreach (['celebrant', 'Celebrant', ' celebrant', 'celebrant ', "celebrant\t", 'CELEBRANT', 'celebranT'] as $kulcs) {
            $mise = new \Eloquent\CalMass();
            $mise->fill(\Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields([$kulcs => 'Pál Ferenc', 'comment' => 'x']));

            self::assertNull($mise->celebrant, json_encode($kulcs));
            self::assertSame('x', $mise->comment);
        }
    }

    /** A többi kulcs eredeti alakjában marad: a kliens camelCase kulcsokat küld. */
    public function testAzEgyebKulcsokEredetiAlakbanMaradnak(): void {
        $valtozasok = ['startDate' => '2027-03-07T10:00:00', 'periodId' => 3, 'Comment' => 'x', 0 => 'y'];

        self::assertSame($valtozasok, \Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields($valtozasok));
    }

    /** A tárolt javaslat JSON-szövegként is jöhet. */
    public function testAJsonSzovegetIsSzuri(): void {
        $szurt = \Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields('{"celebrant":"Pál Ferenc","lang":"hu"}');

        self::assertSame(['lang' => 'hu'], $szurt);
    }

    public function testHianyzoValtozasNullMarad(): void {
        self::assertNull(\Html\Ajax\Calendar\Suggestions::withoutEditorOnlyFields(null));
    }
}
