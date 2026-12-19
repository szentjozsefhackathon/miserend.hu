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
 * Webről a jog sem elég: POST és CSRF-token is kell, mint a cron-oldalon.
 *
 * Őr nélkül a teszt elérné a szinkront. Ezért a külső hívások ki vannak kapcsolva, és
 * minden egy tranzakcióban fut: se az Overpass, se a fejlesztői adatbázis ne kapjon semmit.
 */
final class JosmUpdateAccessTest extends TestCase {

    private const UZENET = 'miserend jogú bejelentkezés kell';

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
