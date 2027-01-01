<?php

use PHPUnit\Framework\TestCase;

/**
 * #374: A NapilelkibatyuApi::extractDateInfo tiszta transzformációjának lefedése.
 *
 * Egy nap liturgikus JSON-jából {date, name, level, isSunday}-t készít. Két rögzített
 * viselkedés van benne, amit teszt véd:
 *  - level = az ELSŐ celebration szintje (celebration[0]->level),
 *  - name  = az UTOLSÓ celebration neve (end()) — ez egy korábbi fix ("ne az elsőt,
 *    hanem az utolsót vegyük"), amit regresszió könnyen visszatörne,
 *  - isSunday = date('N') == 7.
 *
 * A metódus privát; Reflectionnel hívjuk. A konstruktor üres, a jsonData public,
 * így nincs szükség hálózatra/DB-re.
 */
class NapilelkibatyuExtractTest extends TestCase
{
    private function extract($jsonData, string $date): array
    {
        $api = new \ExternalApi\NapilelkibatyuApi();
        $api->jsonData = $jsonData;
        $m = new \ReflectionMethod(\ExternalApi\NapilelkibatyuApi::class, 'extractDateInfo');
        $m->setAccessible(true);
        return $m->invoke($api, $date);
    }

    /** {date: {celebration: [ {level,name}, ... ]}} JSON-szerű objektum. */
    private function jsonFor(string $date, array $celebrations): object
    {
        return json_decode(json_encode([$date => ['celebration' => $celebrations]]));
    }

    public function testSundayWithTwoCelebrationsUsesFirstLevelAndLastName(): void
    {
        $date = '2026-07-19'; // vasárnap
        $info = $this->extract(
            $this->jsonFor($date, [
                ['level' => 13, 'name' => 'A'],
                ['level' => 6, 'name' => 'B'],
            ]),
            $date
        );

        $this->assertSame($date, $info['date']);
        $this->assertSame(13, $info['level'], 'a level az ELSŐ celebration-é');
        $this->assertSame('B', $info['name'], 'a name az UTOLSÓ celebration-é (regressziós-őr)');
        $this->assertTrue($info['isSunday']);
    }

    public function testWeekdaySingleCelebration(): void
    {
        $date = '2026-07-20'; // hétfő
        $info = $this->extract(
            $this->jsonFor($date, [['level' => 4, 'name' => 'X']]),
            $date
        );

        $this->assertSame(4, $info['level']);
        $this->assertSame('X', $info['name']);
        $this->assertFalse($info['isSunday']);
    }

    public function testMissingNameOnLastCelebrationYieldsEmptyString(): void
    {
        $date = '2026-07-20';
        // Az utolsó celebration-nek nincs neve -> name üres.
        $info = $this->extract(
            $this->jsonFor($date, [['level' => 4, 'name' => 'X'], ['level' => 2]]),
            $date
        );

        $this->assertSame('', $info['name']);
        $this->assertSame(4, $info['level']);
    }

    /** A valódi run()-t követi: csak akkor épít címet, ha még nincs. */
    private function api(): \ExternalApi\NapilelkibatyuApi
    {
        return new class extends \ExternalApi\NapilelkibatyuApi {
            public array $asked = [];
            function run() {
                if (!isset($this->rawQuery)) $this->buildQuery();
                $this->asked[] = $this->rawQuery;
                $this->jsonData = new \stdClass();
                foreach (['01-01', '01-02', '12-30', '12-31'] as $day) {
                    $this->jsonData->{substr($this->rawQuery, 0, 4) . '-' . $day} =
                        (object) ['celebration' => [(object) ['level' => 4, 'name' => $this->rawQuery . ' ' . $day]]];
                }
            }
        };
    }

    public function testAWeekAcrossNewYearHasTheDaysOfBothYears(): void
    {
        $api = $this->api();
        $days = $api->getLiturgicalDaysInRange('2026-12-30T00:00:00', '2027-01-02T23:59:00');

        $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], array_keys($days));
        $this->assertSame('2027.json 01-01', $days['2027-01-01']['name']);
        $this->assertSame(['2026.json', '2027.json'], $api->asked);
    }

    public function testAVeryLongRangeAsksOnlyForOneYear(): void
    {
        $api = $this->api();
        $api->getLiturgicalDaysInRange('1900-01-01T00:00:00', '9999-12-31T23:59:00');

        $this->assertSame(['1900.json', '1901.json'], $api->asked);
    }
}
