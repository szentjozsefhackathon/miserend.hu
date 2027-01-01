<?php

use PHPUnit\Framework\TestCase;

/**
 * A templomoldal szerveroldali miserendje (`_miserend-lista.twig`) és a naptár
 * késleltetett betöltése (`angularjs.twig`). Adatbázis nem kell hozzá.
 */
class ChurchScheduleListTemplateTest extends TestCase {

    private function lista(array $lista): string {
        return $GLOBALS['twig']->render('church/_miserend-lista.twig', ['miserendLista' => $lista]);
    }

    private function nap(string $felirat, array $alkalmak): array {
        return ['datum' => '2026-12-21', 'felirat' => $felirat, 'alkalmak' => $alkalmak];
    }

    public function testAzIdopontTimeElembenAllSimaHtmlben(): void {
        $html = $this->lista(['ures' => false, 'alkalmiak' => [], 'napok' => [
            $this->nap('Ma, hétfő (december 21.)', [[
                'ido' => '6:00', 'kezdet' => '2026-12-21T06:00:00', 'cim' => 'Szentmise',
                'nyelv' => '', 'ritus' => '', 'megjegyzes' => '<b>rorate</b>', 'hely' => null,
            ]]),
            $this->nap('Holnap, kedd (december 22.)', []),
        ]]);

        self::assertStringContainsString('data-miserend-lista', $html);
        self::assertStringContainsString('<time datetime="2026-12-21T06:00:00">6:00</time>', $html);
        self::assertStringContainsString('Nincs szentmise', $html);
        self::assertStringContainsString('&lt;b&gt;rorate&lt;/b&gt;', $html, 'a megjegyzés nem mehet ki nyersen');
        self::assertStringNotContainsString('Ünnepek és alkalmi misék', $html);
    }

    public function testAMagyarSzentmisenelCsakAzIdopontLatszik(): void {
        $alkalom = [
            'ido' => '7:00', 'kezdet' => '2026-12-25T07:00:00', 'cim' => 'Szentmise',
            'nyelv' => '', 'ritus' => '', 'megjegyzes' => '', 'hely' => null,
        ];
        $html = $this->lista(['ures' => false, 'alkalmiak' => [], 'napok' => [
            $this->nap('Péntek (december 25.)', [$alkalom]),
        ]]);

        // A képernyőolvasó ettől még hallja, hogy szentmise.
        self::assertStringContainsString('<span class="csak-olvaso">Szentmise</span>', $html);
        self::assertStringNotContainsString('class="reszlet"', $html);
    }

    public function testMasCimEsMegjegyzesASajatIdopontjaUtanLatszik(): void {
        $html = $this->lista(['ures' => false, 'alkalmiak' => [], 'napok' => [
            $this->nap('Csütörtök (december 31.)', [[
                'ido' => '23:00', 'kezdet' => '2026-12-31T23:00:00', 'cim' => 'Szentségimádás',
                'nyelv' => '', 'ritus' => '', 'megjegyzes' => 'hálaadás', 'hely' => null,
            ]]),
        ]]);

        self::assertMatchesRegularExpression(
            '#23:00</time>\s*<span class="reszlet">\s*<span>Szentségimádás</span>\s*<span>hálaadás</span>#u', $html);
        self::assertStringNotContainsString('class="csak-olvaso"', $html);
    }

    public function testUresHetHelyettEgySorAKovetkezoAlkalomrol(): void {
        $html = $this->lista(['ures' => false, 'alkalmiak' => [], 'napok' => [$this->nap('Ma, hétfő', [])],
            'kovetkezo' => ['datum' => '2027-01-03', 'felirat' => 'vasárnap (január 3.)', 'alkalom' => [
                'ido' => '10:00', 'ismeretlen' => false, 'kezdet' => '2027-01-03T10:00:00',
            ]],
        ]);

        self::assertMatchesRegularExpression('#A következő hét napban nincs ismert alkalom\. Következő: vasárnap \(január 3\.\),\s*<time datetime="2027-01-03T10:00:00">10:00</time>#u', $html);
        self::assertStringNotContainsString('Nincs szentmise', $html);
    }

    public function testIsmeretlenIdopontnalNincsTimeElem(): void {
        $html = $this->lista(['ures' => false, 'alkalmiak' => [], 'napok' => [
            $this->nap('Ma, hétfő', [[
                'ido' => 'időpont ismeretlen', 'ismeretlen' => true, 'kezdet' => '2026-12-21T00:00:00',
                'cim' => 'Szentmise', 'nyelv' => '', 'ritus' => '', 'megjegyzes' => 'délután', 'hely' => null,
            ]]),
        ]]);

        self::assertStringContainsString('<span>időpont ismeretlen</span>', $html);
        self::assertStringContainsString('<span>délután</span>', $html);
        self::assertStringNotContainsString('<time', $html);
    }

    /** A régebbi Safari a flexnél nem ismeri a `gap`-et: az időpontok összeérnének. */
    public function testAzIdopontokatMargoValasztjaEl(): void {
        $html = $this->lista(['ures' => true, 'alkalmiak' => [], 'napok' => []]);

        self::assertDoesNotMatchRegularExpression('#(?<![-\w])gap:#', $html);
        self::assertStringContainsString('margin: 0 18px 4px 0', $html);
    }

    public function testMiserendNelkulEgySorAll(): void {
        $html = $this->lista(['ures' => true, 'alkalmiak' => [], 'napok' => [$this->nap('Ma, hétfő', [])]]);

        self::assertStringContainsString('Ehhez a templomhoz nincs ismert miserend.', $html);
        self::assertStringNotContainsString('Nincs szentmise', $html);
        self::assertStringNotContainsString('<time', $html);
    }

    public function testATemplomoldalonANaptarGombbolVagySzelesKepernyonToltodik(): void {
        $html = $GLOBALS['twig']->render('angularjs.twig', ['naptarGombbal' => true]);

        self::assertStringContainsString('Naptár megnyitása', $html);
        self::assertStringContainsString("matchMedia('(min-width: 768px)')", $html);
        self::assertStringNotContainsString('<script src="/js/mcal/', $html);
    }

    /** Amíg a program jön, a gomb a helyén marad; hiba után újra megnyomható. */
    public function testAGombBetoltesKozbenEsHibaUtanIsLatszik(): void {
        $html = $GLOBALS['twig']->render('angularjs.twig', ['naptarGombbal' => true]);

        self::assertStringContainsString('Naptár betöltése...', $html);
        self::assertStringContainsString('gomb.disabled = true', $html);
        self::assertStringContainsString("addEventListener('load'", $html);
        self::assertStringContainsString("addEventListener('error'", $html);
    }

    /** A beágyazott naptár (widget) és a szerkesztő ugyanúgy tölt, mint eddig. */
    public function testMashovaBeagyazvaANaptarAzonnalToltodik(): void {
        $html = $GLOBALS['twig']->render('angularjs.twig');

        self::assertStringContainsString('<script src="/js/mcal/polyfills.js', $html);
        self::assertStringContainsString('<script src="/js/mcal/main.js', $html);
        self::assertStringNotContainsString('Naptár megnyitása', $html);
    }
}
