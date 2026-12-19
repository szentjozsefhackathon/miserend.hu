<?php

use PHPUnit\Framework\TestCase;

/**
 * A cron és az OSM-szinkron webes indítása POST + CSRF-token (Html\Cron, Html\Josm).
 *
 * A GET-et a szerver 403-mal utasítja el, mert a `token` süti a felső szintű
 * GET-navigációval idegen oldalról is elmegy. A lapokon ezért tokenes űrlap kell, nem
 * link. A /health levélváltozatába viszont nem kerülhet token: az az admin sütijéből
 * számolódik, a levél pedig egy postafiókban marad.
 */
final class FuttatoGombTest extends TestCase {

    protected function setUp(): void {
        \Csrf::reset();
    }

    protected function tearDown(): void {
        \Csrf::reset();
    }

    public function testTheCronButtonSubmitsTheTokenFormWithTheJobId(): void {
        $dom = $this->dom("{{ f.cronUrlap('cf') }}{{ f.cronGomb('OSM::checkBoundaries()', 42, 'cf') }}");

        $urlap = $this->urlap($dom, 'cf');
        $this->assertSame('/index.php?q=cron', $urlap->getAttribute('action'));
        $this->assertSame(\Csrf::token(), $this->mezo($urlap, \Csrf::FIELD));

        $gomb = $this->gomb($dom);
        $this->assertSame('cf', $gomb->getAttribute('form'));
        $this->assertSame('cron_id', $gomb->getAttribute('name'));
        $this->assertSame('42', $gomb->getAttribute('value'));
        $this->assertSame('OSM::checkBoundaries()', trim($gomb->textContent));
    }

    /** Az „egyben itt” gomb nem küld cron_id-t: az esedékes munka fut. */
    public function testTheDueJobButtonSendsNoJobId(): void {
        $gomb = $this->gomb($this->dom("{{ f.cronGomb('egyben itt', null, 'cf') }}"));

        $this->assertFalse($gomb->hasAttribute('name'));
    }

    public function testTheJosmFormPostsAnUpdateWithTheToken(): void {
        $dom = $this->dom("{{ f.josmUrlap('jf', true) }}{{ f.josmGomb('itt is.', 'jf') }}");

        $urlap = $this->urlap($dom, 'jf');
        $this->assertSame('/josm', $urlap->getAttribute('action'));
        $this->assertSame('_blank', $urlap->getAttribute('target'));
        $this->assertSame('1', $this->mezo($urlap, 'update'));
        $this->assertSame(\Csrf::token(), $this->mezo($urlap, \Csrf::FIELD));
        $this->assertSame('jf', $this->gomb($dom)->getAttribute('form'));
    }

    /**
     * A /health adminnak tokenes űrlapot ad, a levélváltozat nem: abban se űrlap, se token.
     */
    public function testTheHealthPageHasRunButtonsButTheHealthMailHasNoToken(): void {
        $admin = new \User();
        $admin->isadmin = true;
        $adatok = [
            'user' => $admin,
            'cronjobs' => [['id' => 7, 'class' => '\OSM', 'function' => 'checkBoundaries',
                'frequency' => '1 day', 'deadline_at' => '2000-01-01 00:00:00', 'attempts' => 0,
                'lastsuccess_at' => '2000-01-01 00:00:00', 'stuck_reason' => null]],
            'stuckCronjobs' => [['id' => 7, 'name' => 'OSM::checkBoundaries()',
                'reason' => 'soha', 'attempts' => 3]],
        ];

        $lap = $this->renderHealth($adatok + ['foremail' => false]);
        $level = $this->renderHealth($adatok + ['foremail' => true]);

        $token = \Csrf::token();
        $this->assertStringContainsString('value="' . $token . '"', $lap);
        $this->assertSame(3, substr_count($lap, 'form="cron-futtato"'), 'Az „egyben itt”, a sáv és a táblázat gombja.');
        // Horgony a sorhoz: a lap más részei ide linkelhetnek (#cron-<id>), GET-tel futtatni nem lehet.
        $this->assertStringContainsString('<tr id="cron-7">', $lap);
        $this->assertStringNotContainsString($token, $level);
        $this->assertStringNotContainsString('<form', $level);
        $this->assertStringContainsString('OSM::checkBoundaries()', $level);
    }

    /** Miserend jog nélkül nincs gomb (403 jönne), csak a név. */
    public function testWithoutTheMiserendRoleTheHealthPageShowsNamesOnly(): void {
        $lap = $this->renderHealth([
            'user' => new \User(),
            'foremail' => false,
            'cronjobs' => [['id' => 7, 'class' => '\OSM', 'function' => 'checkBoundaries']],
            'stuckCronjobs' => [],
        ]);

        $this->assertStringNotContainsString('cron-futtato', $lap);
        $this->assertStringContainsString('\OSM::checkBoundaries()', $lap);
    }

    /**
     * Egy sablon se indítson futást GET-linkkel: azt a szerver 403-mal utasítja el, és
     * pont a link volt idegen oldalról kiváltható.
     */
    public function testNoTemplateStartsARunWithAGetLink(): void {
        $talalatok = [];
        $bejaro = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PATH . 'templates'));
        foreach ($bejaro as $fajl) {
            if (!$fajl->isFile() || $fajl->getExtension() !== 'twig') {
                continue;
            }
            $forras = file_get_contents($fajl->getPathname());
            // Az idézőjelen belül Twig-kifejezés is állhat ({{ base_url }}), szóközzel.
            if (preg_match_all('#href\s*=\s*(["\'])(?:(?!\1).)*?(?:[?&]q=cron\b|josm\?update|[?&]update=)#is', $forras, $m)) {
                foreach ($m[0] as $talalat) {
                    $talalatok[] = substr($fajl->getPathname(), strlen(PATH)) . ': ' . $talalat;
                }
            }
        }

        $this->assertSame([], $talalatok);
    }

    private function renderHealth(array $adatok): string {
        $twig = buildTwigEnvironment();
        // A /health csak a cron-részhez kell, a layoutok helyett egy üres keret.
        $twig->setLoader(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader([
                'layout.twig' => '{% block content %}{% endblock %}',
                'layout_simpliest.twig' => '{% block content %}{% endblock %}',
            ]),
            $twig->getLoader(),
        ]));
        return $twig->render('health.twig', $adatok);
    }

    private function dom(string $sablon): \DOMDocument {
        $html = $GLOBALS['twig']
            ->createTemplate("{% import 'macros/futtatas.twig' as f %}" . $sablon)
            ->render([]);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
        return $dom;
    }

    private function urlap(\DOMDocument $dom, string $id): \DOMElement {
        $urlap = $dom->getElementById($id);
        $this->assertNotNull($urlap, "Nincs #$id űrlap.");
        $this->assertSame('form', $urlap->nodeName);
        $this->assertSame('post', strtolower($urlap->getAttribute('method')));
        return $urlap;
    }

    private function mezo(\DOMElement $urlap, string $nev): ?string {
        foreach ($urlap->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('name') === $nev) {
                return $input->getAttribute('value');
            }
        }
        return null;
    }

    private function gomb(\DOMDocument $dom): \DOMElement {
        $gombok = $dom->getElementsByTagName('button');
        $this->assertSame(1, $gombok->length);
        $gomb = $gombok->item(0);
        $this->assertSame('submit', $gomb->getAttribute('type'));
        return $gomb;
    }
}
