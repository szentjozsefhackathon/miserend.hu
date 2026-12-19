<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * A /josm?update=1 bárkinek lefuttatta az OSM-szinkront.
 *
 * A frissítés a cron \OSM::syncUrlMiserendFromOSM() munkáját indítja: eldobja az Overpass-
 * cache-t, globális lekérdezést küld, és ötezer templom OSM-adatát írja át, időablak és
 * zár nélkül. A cron-oldal őre ezt nem fogta, mert a /josm nem azon megy át. Webről csak
 * miserend joggal indulhat (ugyanaz a Cron::mayRun(), mint a cron-oldalon; az admin
 * oldalát a CronWebAccessTest mátrixa méri).
 *
 * Webről a jog sem elég: POST és CSRF-token is kell, mint a cron-oldalon. A frissítés
 * a cron `miserend_cron` zárját veszi fel, így nem fut egyszerre az éjszakai szinkronnal.
 *
 * Őr nélkül a teszt elérné a szinkront. Ezért a külső hívások ki vannak kapcsolva, és
 * minden egy tranzakcióban fut: se az Overpass, se a fejlesztői adatbázis ne kapjon semmit.
 * Az adminnak lefutó frissítést a tesztosztály frissites()-e váltja ki.
 */
final class JosmUpdateAccessTest extends TestCase {

    private const UZENET = 'miserend jogú bejelentkezés kell';
    private const ZAR = 'miserend_cron';

    /** @var string|false */
    private $offlineElotte;
    private object $munka;
    private ?string $metodusElotte;

    protected function setUp(): void {
        $this->offlineElotte = getenv('EXTERNAL_APIS_OFFLINE');
        putenv('EXTERNAL_APIS_OFFLINE=1');
        $this->metodusElotte = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        unset($_SERVER[\Csrf::HEADER]);
        \Csrf::reset();
        DB::connection()->beginTransaction();

        $munka = DB::table('crons')
            ->where('class', '\OSM')->where('function', 'syncUrlMiserendFromOSM')->first();
        $this->assertNotNull($munka, 'Az \OSM::syncUrlMiserendFromOSM() nincs a crons táblában.');
        $this->munka = $munka;

        $_REQUEST = ['update' => '1'];
        $GLOBALS['user'] = new \User();
        // Egy korábbi teszt 403-at hagyhat itt; a státusz-ellenőrzés így nem csal.
        http_response_code(200);
    }

    protected function tearDown(): void {
        // Ha egy bukó teszt a zárat nálunk hagyta, a következő ne fusson bele.
        DB::selectOne('SELECT RELEASE_LOCK(?)', [self::ZAR]);
        DB::connection()->rollBack();
        putenv($this->offlineElotte === false
            ? 'EXTERNAL_APIS_OFFLINE'
            : 'EXTERNAL_APIS_OFFLINE=' . $this->offlineElotte);
        $_REQUEST = [];
        $_POST = [];
        \Csrf::reset();
        if ($this->metodusElotte === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->metodusElotte;
        }
        $GLOBALS['user'] = new \User();
        http_response_code(200);
    }

    public function testAnAnonymousUpdateRunsNothing(): void {
        $hiba = $this->elutasitas();

        $this->assertStringContainsString(self::UZENET, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** A `?update=true` alak (a /josm saját linkje) ugyanígy. */
    public function testTheTrueFormIsGuardedToo(): void {
        $_REQUEST = ['update' => 'true'];

        $hiba = $this->elutasitas();

        $this->assertStringContainsString(self::UZENET, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** Bejelentkezés önmagában nem elég, miserend jog kell. */
    public function testALoggedInUserWithoutTheMiserendRoleIsRejected(): void {
        $GLOBALS['user'] = $this->felhasznalo('user');

        $hiba = $this->elutasitas();

        $this->assertStringContainsString(self::UZENET, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** Az admin GET-je (link, átirányítás idegen oldalról) nem indítja a szinkront. */
    public function testAnAdminGetRunsNothing(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');

        $hiba = $this->elutasitas();

        $this->assertStringContainsString('csak POST', $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** POST token nélkül: ezt egy idegen oldal rejtett űrlapja is elküldheti. */
    public function testAnAdminPostWithoutATokenRunsNothing(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $hiba = $this->elutasitas();

        $this->assertStringContainsString('biztonsági token', $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** POST, token, miserend jog: a frissítés lefut, és közben a cron zárját tartja. */
    public function testAnAdminPostWithATokenRunsTheUpdateUnderTheCronLock(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $this->post();

        $josm = $this->adminFrissites();

        $this->assertTrue($josm->futott, 'A frissítés nem indult el.');
        $this->assertTrue($josm->zarAlatt, 'A frissítés a miserend_cron zár nélkül futott.');
        $szabad = DB::selectOne('SELECT IS_FREE_LOCK(?) AS szabad', [self::ZAR]);
        $this->assertSame(1, (int) $szabad->szabad, 'A frissítés után a zár foglalt maradt.');
    }

    /**
     * Amíg egy cron-munka (például az éjszakai OSM-szinkron) tartja a zárat, a frissítés
     * nem indul el, és az admin üzenetet kap. Eddig a kettő egymásra futhatott.
     */
    public function testWhileTheCronLockIsHeldTheUpdateIsRefused(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $this->post();
        $masik = self::masikKapcsolat();
        $fogott = $masik->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::ZAR]);
        $this->assertSame(1, (int) $fogott->acquired, 'A tesztzárat nem sikerült megszerezni.');

        try {
            $josm = $this->adminFrissites();

            $this->assertFalse($josm->futott, 'A frissítés a foglalt zár mellett is elindult.');
            $this->assertNemFutott();
            $this->assertTrue(
                DB::table('messages')->where('text', 'like', '%frissítés nem indult el%')->exists(),
                'Az admin nem kapott üzenetet az elmaradt frissítésről.'
            );
            $zar = $masik->selectOne('SELECT IS_USED_LOCK(?) AS tulaj, CONNECTION_ID() AS en', [self::ZAR]);
            $this->assertSame((int) $zar->en, (int) $zar->tulaj, 'A zárat elvette a frissítés.');
        } finally {
            $masik->selectOne('SELECT RELEASE_LOCK(?)', [self::ZAR]);
            $masik->disconnect();
        }
    }

    /**
     * Az adminnak futó frissítés jelentése nyers OSM url:miserend értéket ír ki, amit bárki
     * beállíthat az OSM-ben. A /josm HTML-oldal, oda csak escapelve kerülhet.
     */
    public function testTheUpdateReportIsEscapedOnTheHtmlPage(): void {
        $this->assertSame(
            "node/1 → &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;<br>\nkész",
            \Html\Josm::escapeltKimenet("node/1 → <script>alert(\"x\")</script>\nkész")
        );
    }

    /** Webes /josm-kérés, aminek el kell utasítódnia: kivétel és 403. */
    private function elutasitas(): \Throwable {
        ob_start();
        try {
            new class([]) extends \Html\Josm {
                protected static function sapi(): string {
                    return 'apache2handler';
                }
            };
        } catch (\Throwable $e) {
            $this->assertSame(403, http_response_code(), 'A visszautasított webes kérés státusza nem 403.');
            return $e;
        } finally {
            ob_end_clean();
        }
        $this->fail('A /josm?update jogosultság nélkül is lefutott.');
    }

    /** POST-kérés a böngésző sütijéből számolt tokennel. */
    private function post(): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [\Csrf::FIELD => \Csrf::token()];
    }

    /**
     * Webes /josm-kérés, aminek át kell mennie az őrökön. A tényleges frissítés helyett
     * azt jegyzi fel, hogy lefutott-e, és hogy közben ez a kapcsolat tartotta-e a zárat.
     */
    private function adminFrissites(): \Html\Josm {
        ob_start();
        try {
            return new class([]) extends \Html\Josm {
                public bool $futott = false;
                public bool $zarAlatt = false;

                protected static function sapi(): string {
                    return 'apache2handler';
                }

                protected function frissites(): void {
                    $this->futott = true;
                    $sor = DB::selectOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS enyem', ['miserend_cron']);
                    $this->zarAlatt = (int) ($sor->enyem ?? 0) === 1;
                }
            };
        } finally {
            ob_end_clean();
        }
    }

    /** Külön kapcsolat, hogy a zárat tényleg MÁSIK futásként tartsuk (l. CronOverlapTest). */
    private static function masikKapcsolat(): \Illuminate\Database\Connection {
        global $config;
        $c = $config['connection'];
        $capsule = new \Illuminate\Database\Capsule\Manager();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $c['host'],
            'database' => $c['database'],
            'username' => $c['user'],
            'password' => $c['password'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ], 'josmzar');

        return $capsule->getConnection('josmzar');
    }

    /** A szinkron sora érintetlen: se futás, se siker, se új határidő. */
    private function assertNemFutott(): void {
        $most = DB::table('crons')->where('id', $this->munka->id)->first();
        $this->assertEquals((array) $this->munka, (array) $most, 'Az OSM-szinkron elindult.');
    }

    /** Bejelentkezett felhasználó a megadott jogokkal, a tranzakción belül. */
    private function felhasznalo(string $jogok): \User {
        $uid = (int) DB::table('user')->max('uid') + 1;
        DB::table('user')->insert([
            'uid'       => $uid,
            'login'     => 'josmtest' . $uid,
            'jelszo'    => 'x',
            'jogok'     => $jogok,
            'regdatum'  => date('Y-m-d H:i:s'),
            'lastlogin' => date('Y-m-d H:i:s'),
            'email'     => 'josmtest' . $uid . '@example.invalid',
            'becenev'   => 'Josm',
            'nev'       => 'Josm Teszt',
        ]);
        $user = new \User($uid);
        $user->loggedin = true;
        return $user;
    }
}
