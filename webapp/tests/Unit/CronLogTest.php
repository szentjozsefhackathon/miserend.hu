<?php

use PHPUnit\Framework\TestCase;

/**
 * A /health-ről indított kézi cron-futásból eddig csak a „completed in N minutes” sor
 * látszott: a futtató nem adott naplót a `$logger`-t váró munkáknak (updateMasses,
 * reindexMissingMasses, reindexChurchesWithoutLocation), így a néma alapértelmezés
 * minden sorukat elnyelte. Egy félórás mise-újraindexelés közben semmi nem jelezte,
 * hogy halad-e.
 */
class CronLogTest extends TestCase {

    private float $most = 1000.0;
    /** @var string[] */
    private array $kimenet = [];
    /** @var string[] */
    private array $szerverNaplo = [];
    private string $futtatasKimenete = '';
    /** Ide megy a valódi error_log(), vagyis a szerver-napló. */
    private string $errorLog;
    private string $eredetiErrorLog;
    private int $eredetiUserAbort;

    protected function setUp(): void {
        parent::setUp();
        CronLogTestMunka::$kapott = [];
        CronLogTestMunka::$userAbortFutasKozben = null;
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'cronlog-test');
        $this->eredetiErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->errorLog);
        $this->eredetiUserAbort = ignore_user_abort();
    }

    protected function tearDown(): void {
        ignore_user_abort((bool) $this->eredetiUserAbort);
        ini_set('error_log', $this->eredetiErrorLog);
        @unlink($this->errorLog);
        parent::tearDown();
    }

    private function naplo(bool $web = true): \CronLog {
        return new \CronLog(
            '\Valami->munka()',
            $web,
            fn(): float => $this->most,
            function (string $html): void { $this->kimenet[] = $html; },
            function (string $sor): void { $this->szerverNaplo[] = $sor; }
        );
    }

    public function testAzElsoSorAzonnalKimegyAKimenetreEsASzerverNaploba(): void {
        $log = $this->naplo();
        $log('#306: teljes újragenerálás indul');

        $this->assertSame(["#306: teljes újragenerálás indul<br>\n"], $this->kimenet);
        $this->assertSame(
            ['[miserend] cron \Valami->munka(): #306: teljes újragenerálás indul'],
            $this->szerverNaplo
        );
    }

    /** A cron-loop a stderr-t is a kimenetébe fűzi: ott minden sor kétszer jelenne meg. */
    public function testParancssorbanNemIrASzerverNaploba(): void {
        $log = $this->naplo(false);
        $log('egy sor');
        $log->finish();

        $this->assertSame(["egy sor<br>\n"], $this->kimenet);
        $this->assertSame([], $this->szerverNaplo);
    }

    public function testPercenBelulRitkitEsJelziAKimaradtSorokat(): void {
        $log = $this->naplo();
        $log('első');
        $this->most += 10;
        $log('második');
        $this->most += 10;
        $log('harmadik');
        $this->most += 40; // 60 másodperc az első óta
        $log('negyedik');

        $this->assertSame([
            "első<br>\n",
            "negyedik (előtte 2 naplósor kimaradt)<br>\n",
        ], $this->kimenet);
    }

    /** Az utolsó sor jellemzően az összegzés — azt a ritkítás nem nyelheti el. */
    public function testAVisszatartottUtolsoSorAVegenKimegy(): void {
        $log = $this->naplo();
        $log('indul');
        $this->most += 5;
        $log('köztes');
        $this->most += 5;
        $log('Elkészült a frissítés 10 másodperc alatt');
        $log->finish();

        $this->assertSame([
            "indul<br>\n",
            "Elkészült a frissítés 10 másodperc alatt (előtte 1 naplósor kimaradt)<br>\n",
        ], $this->kimenet);
        $this->assertSame(
            '[miserend] cron \Valami->munka(): Elkészült a frissítés 10 másodperc alatt (előtte 1 naplósor kimaradt)',
            end($this->szerverNaplo)
        );
    }

    public function testAFinishNemIsmetliAMarKiirtSort(): void {
        $log = $this->naplo();
        $log('egyetlen sor');
        $log->finish();

        $this->assertCount(1, $this->kimenet);
        $this->assertCount(1, $this->szerverNaplo);
    }

    public function testABongeszobeEscapelveMegyASzerverNaplobaNyersen(): void {
        $log = $this->naplo();
        $log('Hibás cím: <script>');

        $this->assertSame(["Hibás cím: &lt;script&gt;<br>\n"], $this->kimenet);
        $this->assertSame(['[miserend] cron \Valami->munka(): Hibás cím: <script>'], $this->szerverNaplo);
    }

    /** Az updateMasses a kihagyott templomokat egy többsoros üzenetben összegzi. */
    public function testATobbsorosOsszegzesABongeszobenIsTobbsoros(): void {
        $log = $this->naplo();
        $log("2 templomot kihagytam hiba miatt:\ntemplom #12: timeout\ntemplom #34: mapping");

        $this->assertSame(
            ["2 templomot kihagytam hiba miatt:<br>\ntemplom #12: timeout<br>\ntemplom #34: mapping<br>\n"],
            $this->kimenet
        );
    }

    /**
     * A teljes újraindexelés 100-as darabonként öt sort ír, hibás darabnál templomonként
     * ötöt; élesben 30+ perc. Ritkítás nélkül ez futásonként több száz sor a cron-loop
     * kimenetében.
     */
    public function testFelorasFutasbolLegfeljebbPercenkentEgySorLesz(): void {
        $log = $this->naplo();
        for ($i = 0; $i < 500; $i++) {
            $log("sor $i");
            $this->most += 1800 / 500;
        }
        $log->finish();

        $this->assertLessThanOrEqual(32, count($this->kimenet));
        $this->assertSame("sor 0<br>\n", $this->kimenet[0]);
        $this->assertStringStartsWith('sor 499', end($this->kimenet));
    }

    /** A többi callable paraméter mást jelent: azt nem szabad naplónak venni. */
    public function testCsakALoggerParameterSzamitNaplonak(): void {
        $es = \ExternalApi\ElasticsearchApi::class;
        $this->assertTrue(\CronLog::acceptsLogger($es, 'updateMasses'));
        $this->assertTrue(\CronLog::acceptsLogger($es, 'reindexMissingMasses'));
        $this->assertTrue(\CronLog::acceptsLogger($es, 'reindexChurchesWithoutLocation'));

        $this->assertFalse(\CronLog::acceptsLogger($es, 'updateChurches'));
        $this->assertFalse(\CronLog::acceptsLogger(\ExternalCalendarImporter::class, 'importAllExternalCalendars'));
        $this->assertFalse(\CronLog::acceptsLogger(\Distance::class, 'updateSome'));
        $this->assertFalse(\CronLog::acceptsLogger(CronLogTestMunka::class, 'kotelezoParameterrel'));
        $this->assertFalse(\CronLog::acceptsLogger(CronLogTestMunka::class, 'nincsIlyen'));
    }

    public function testAFuttatoANaplotVaroMunkanakAtadjaANaplot(): void {
        $kimenet = $this->futtat('naplozo');

        $this->assertInstanceOf(\CronLog::class, CronLogTestMunka::$kapott[0] ?? null);
        $this->assertStringContainsString('indul', $kimenet);
        // A második sor a ritkítás miatt visszamarad: a futtató finish()-e hozza ki.
        $this->assertStringContainsString('kész', $kimenet);
    }

    public function testANemNaplozoMunkaArgumentumNelkulFut(): void {
        $this->futtat('nemNaplozo');

        $this->assertSame(['argumentum nélkül'], CronLogTestMunka::$kapott);
    }

    /** Hibánál is látszódjon, meddig jutott a munka. */
    public function testHibanalIsKimegyAVisszatartottSor(): void {
        try {
            $this->futtat('elhasal');
            $this->fail('A munka kivételét a futtatónak tovább kell adnia.');
        } catch (\RuntimeException $e) {
            $this->assertSame('ES timeout', $e->getMessage());
        }

        $this->assertStringContainsString('3. darab', $this->futtatasKimenete);
    }

    /**
     * Egy félórás futást a böngésző ritkán vár ki, ezért böngészős futásnál a sor a
     * szerver-naplóba is kimegy. Parancssorban nem: a cron-loop a stderr-t is a
     * kimenetébe fűzi, ott minden sor kétszer jelenne meg.
     *
     * @dataProvider futtatoKornyezetek
     */
    public function testAForJobAFuttatoKornyezetSzerintIrASzerverNaploba(string $sapi, bool $szerverNaploba): void {
        $log = \CronLog::forJob('\Valami->munka()', $sapi);
        ob_start();
        $log('Pótindexelés 500 templomra.');
        $kimenet = (string) ob_get_clean();

        $this->assertSame("Pótindexelés 500 templomra.<br>\n", $kimenet);
        $sor = '[miserend] cron \Valami->munka(): Pótindexelés 500 templomra.';
        if ($szerverNaploba) {
            $this->assertStringContainsString($sor, (string) file_get_contents($this->errorLog));
        } else {
            $this->assertSame('', (string) file_get_contents($this->errorLog));
        }
    }

    public static function futtatoKornyezetek(): array {
        return [
            'Apache'                 => ['apache2handler', true],
            'PHP-FPM'                => ['fpm-fcgi', true],
            'PHP beépített szervere' => ['cli-server', true],
            'parancssor'             => ['cli', false],
        ];
    }

    /** A cron-loop és a hoszt crontabja parancssorból hív: ott a futtató nem ír a szerver-naplóba. */
    public function testParancssoriFutasbanAFuttatoNemIrASzerverNaploba(): void {
        $this->futtat('naplozo');

        $this->assertStringContainsString('indul', $this->futtatasKimenete);
        $this->assertSame('', (string) file_get_contents($this->errorLog));
    }

    /**
     * A napló menet közben ír a kimenetre. Ha közben bezárják a böngészőt, a PHP a
     * következő kiírásnál leállítaná a munkát, a félbehagyott mise-újraindexelés pedig
     * lyukat hagy az indexben.
     */
    public function testANaplosMunkaABongeszoBezarasaUtanIsVegigfut(): void {
        ignore_user_abort(false);

        $this->futtat('naplozo');

        $this->assertSame(1, CronLogTestMunka::$userAbortFutasKozben);
    }

    private function futtat(string $fuggveny): string {
        // A konstruktor a teljes cron-kört futtatná (zár, esedékes munkák); itt csak a
        // munka meghívását nézzük.
        $futtato = (new \ReflectionClass(\Html\Cron::class))->newInstanceWithoutConstructor();
        ob_start();
        try {
            $futtato->runJob((object) ['class' => '\CronLogTestMunka', 'function' => $fuggveny]);
        } finally {
            $this->futtatasKimenete = (string) ob_get_clean();
        }
        return $this->futtatasKimenete;
    }
}

class CronLogTestMunka {

    /** @var array<int, mixed> */
    public static array $kapott = [];
    /** Az ignore_user_abort() értéke a munka futása közben. */
    public static ?int $userAbortFutasKozben = null;

    public static function naplozo(array $tids = [], ?callable $logger = null): void {
        self::$kapott[] = $logger;
        self::$userAbortFutasKozben = ignore_user_abort();
        if ($logger) {
            $logger('indul');
            $logger('kész');
        }
    }

    public static function nemNaplozo(): void {
        self::$kapott[] = func_num_args() === 0 ? 'argumentum nélkül' : 'argumentummal';
    }

    public static function elhasal(?callable $logger = null): void {
        $logger('1. darab');
        $logger('2. darab');
        $logger('3. darab');
        throw new \RuntimeException('ES timeout');
    }

    public static function kotelezoParameterrel(int $limit, ?callable $logger = null): void {
    }
}
