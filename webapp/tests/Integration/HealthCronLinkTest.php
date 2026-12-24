<?php

use PHPUnit\Framework\TestCase;

/**
 * A /health a cronokra NÉV szerint hivatkozik, nem beégetett azonosítóval.
 *
 * Az azonosító környezetenként más: a szöveg a fejlesztői adatbázis 42-esét írta a
 * határ-szinkronra, élesben viszont a 42 a naptár-import.
 */
final class HealthCronLinkTest extends TestCase {

    public function testALinkAzAdatbazisbeliAzonositoraMutat(): void {
        $id = \Eloquent\Cron::whereIn('class', ['\\OSM', 'OSM'])->where('function', 'checkBoundaries')->value('id');
        if (!$id) {
            self::markTestSkipped('Ebben az adatbázisban nincs határ-szinkron cron.');
        }

        $link = \Html\Health::cronLink('\\OSM', 'checkBoundaries');

        self::assertStringContainsString('href="#cron-' . (int) $id . '"', $link);
        self::assertStringContainsString('OSM::checkBoundaries()', $link);
    }

    public function testIsmeretlenCronnalCsakANevMarad(): void {
        self::assertSame('Nincs::ilyen()', \Html\Health::cronLink('\\Nincs', 'ilyen'));
    }
}
