<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * Bárki, bejelentkezés nélkül indíthatott cront.
 *
 * A `/index.php?q=cron&cron_id=<id>` sima GET-re lefuttatta a megadott munkát, a
 * `?q=cron` a következő esedékeset, a `?q=cron&cron_init=1` a registry-szinkront (ami
 * töröl is). A nehéz munkákat (SQLite-export, ES-újraindexelés) így bárki indíthatta,
 * akárhányszor egymás után.
 *
 * A parancssor (cron-loop.sh, a hoszt crontabja, a deploy) bejelentkezés nélkül is
 * futtat, webről csak miserend joggal lehet.
 *
 * Webről a jog sem elég: POST és CSRF-token is kell. A `token` süti a felső szintű
 * GET-navigációval idegen oldalról is elmegy, így egy link vagy átirányítás a
 * bejelentkezett admin nevében indította a munkát.
 *
 * A PHPUnit maga parancssorból fut: a webes kérést a Cron::sapi() felülírásával
 * mérjük. A 403-as státuszt a http_response_code() adja vissza: a PHPUnit 10 a
 * kimenetét fwrite()-tal írja, a fejléc tehát közben sem megy el.
 */
final class CronWebAccessTest extends TestCase {

    private const UZENET = 'miserend jogú bejelentkezés kell';
    private const CSAK_POST = 'csak POST';
    private const ROSSZ_TOKEN = 'biztonsági token';
    private const REGEN = '2000-01-01 00:00:00';

    private int $jobId;
    private ?string $metodusElotte;

    protected function setUp(): void {
        $this->metodusElotte = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        unset($_SERVER[\Csrf::HEADER]);
        \Csrf::reset();

        DB::connection()->beginTransaction();

        // Biztonsági háló, mint a CronOverlapTestben: ha az őr egyszer rossz helyre
        // kerülne, se induljon el semmilyen valódi, esedékes munka.
        DB::table('crons')->update(['deadline_at' => date('Y-m-d H:i:s', strtotime('+1 day'))]);

        // A mérőmunka: a \Message::clean() gyors, és csak a tranzakción belül töröl.
        $this->jobId = (int) DB::table('crons')
            ->where('class', '\Message')->where('function', 'clean')->value('id');
        $this->assertGreaterThan(0, $this->jobId, 'A \Message::clean() nincs a crons táblában.');
        DB::table('crons')->where('id', $this->jobId)
            ->update(['attempts' => 3, 'lastsuccess_at' => self::REGEN]);

        $_REQUEST = [];
        $GLOBALS['user'] = new \User();

        // Egy korábbi teszt (pl. a CsrfTest) 403-at hagyhat itt. Alaphelyzet nélkül az
        // elutasítás státusz-ellenőrzése akkor is zöld lenne, ha az őr nem állítaná be.
        http_response_code(200);
    }

    protected function tearDown(): void {
        DB::connection()->rollBack();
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

    /** A parancssor nem küld se POST-ot, se tokent: a CSRF-őr nem vonatkozik rá. */
    public function testTheCommandLineRunsAJobWithoutLogin(): void {
        $kimenet = $this->futtat(['cron_id' => (string) $this->jobId], false);

        $this->assertStringContainsString('completed', $kimenet);
        $this->assertLefutott();
    }

    public function testAnAnonymousWebRequestRunsNothing(): void {
        $hiba = $this->elutasitas(['cron_id' => (string) $this->jobId]);

        $this->assertStringContainsString(self::UZENET, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /**
     * A csupasz `?q=cron` (így hívnak az ütemezők) is az őr mögött van: az esedékes munka
     * sem indul el.
     */
    public function testAnAnonymousBareCronRequestRunsNoDueJob(): void {
        DB::table('crons')->where('id', $this->jobId)->update(['deadline_at' => self::REGEN]);

        $hiba = $this->elutasitas([]);

        $this->assertStringContainsString(self::UZENET, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /**
     * A registry-szinkron is az őr mögött van: az töröl is (pruneRemoved). Nem csak a
     * `cron_init=1` szinkronizál, a csupasz `?q=cron` is.
     *
     * @dataProvider szinkronizaloKeresek
     */
    public function testAnAnonymousWebRequestDoesNotTouchTheRegistry(array $keres): void {
        DB::table('crons')->where('id', $this->jobId)->delete();

        $this->elutasitas($keres);

        $this->assertSame(0, DB::table('crons')
            ->where('class', '\Message')->where('function', 'clean')->count());
    }

    public static function szinkronizaloKeresek(): array {
        return [
            'cron_init=1'     => [['cron_init' => '1']],
            'csupasz ?q=cron' => [[]],
        ];
    }

    /** Bejelentkezés önmagában nem elég, miserend jog kell. */
    public function testALoggedInUserWithoutTheMiserendRoleIsRejected(): void {
        $GLOBALS['user'] = $this->felhasznalo('user');

        $hiba = $this->elutasitas(['cron_id' => (string) $this->jobId]);

        $this->assertStringContainsString(self::UZENET, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** A /health „Időzített feladatok” gombja: POST, tokennel, miserend joggal. */
    public function testAnAdminPostWithAValidTokenRunsTheJob(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $this->post(true);

        $kimenet = $this->futtat(['cron_id' => (string) $this->jobId], true);

        $this->assertStringContainsString('completed', $kimenet);
        $this->assertLefutott();
    }

    /** Az „egyben itt” gomb: cron_id nélkül az esedékes munka fut. */
    public function testAnAdminPostWithAValidTokenRunsTheDueJob(): void {
        DB::table('crons')->where('id', $this->jobId)->update(['deadline_at' => self::REGEN]);
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $this->post(true);

        $kimenet = $this->futtat([], true);

        $this->assertStringContainsString('completed', $kimenet);
        $this->assertLefutott();
    }

    /**
     * Az admin GET-je (link, átirányítás, régi könyvjelző) nem indít semmit, érvényes
     * tokennel sem: ezt egy idegen oldal is kiválthatja.
     */
    public function testAnAdminGetRunsNothing(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $_SERVER[\Csrf::HEADER] = \Csrf::token();

        $hiba = $this->elutasitas(['cron_id' => (string) $this->jobId]);

        $this->assertStringContainsString(self::CSAK_POST, $hiba->getMessage());
        $this->assertNemFutott();
    }

    /** Az admin GET-je a registry-szinkront sem indítja el: az őr előtte áll. */
    public function testAnAdminGetDoesNotTouchTheRegistry(): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        DB::table('crons')->where('id', $this->jobId)->delete();

        $this->elutasitas(['cron_init' => '1']);

        $this->assertSame(0, DB::table('crons')
            ->where('class', '\Message')->where('function', 'clean')->count());
    }

    /**
     * Az idegen oldal POST-ot is küldhet (rejtett űrlap), de a tokent nem ismeri.
     *
     * @dataProvider hibasTokenek
     */
    public function testAnAdminPostWithoutAValidTokenRunsNothing(?string $token): void {
        $GLOBALS['user'] = $this->felhasznalo('miserend-user');
        $this->post(false);
        if ($token !== null) {
            $_POST[\Csrf::FIELD] = $token;
        }

        $hiba = $this->elutasitas(['cron_id' => (string) $this->jobId]);

        $this->assertStringContainsString(self::ROSSZ_TOKEN, $hiba->getMessage());
        $this->assertNemFutott();
    }

    public static function hibasTokenek(): array {
        return [
            'token nélkül' => [null],
            'rossz token'  => [str_repeat('a', 64)],
        ];
    }

    /** A PHP beépített webszervere (`cli-server`) HTTP-t szolgál ki, nem parancssor. */
    public function testOnlyTheCommandLineIsTrustedWithoutLogin(): void {
        $vendeg = new \User();
        $admin = new \User();
        $admin->jogok = 'miserend';

        $this->assertTrue(\Html\Cron::mayRun('cli', $vendeg));
        $this->assertTrue(\Html\Cron::mayRun('cli', null));
        $this->assertFalse(\Html\Cron::mayRun('cli-server', $vendeg));
        $this->assertFalse(\Html\Cron::mayRun('apache2handler', $vendeg));
        $this->assertFalse(\Html\Cron::mayRun('fpm-fcgi', $vendeg));
        $this->assertFalse(\Html\Cron::mayRun('apache2handler', null));
        $this->assertTrue(\Html\Cron::mayRun('apache2handler', $admin));
        $this->assertTrue(\Html\Cron::mayRun('cli-server', $admin));
    }

    /** Lefuttatja a cron-oldalt parancssori vagy webes kérésként; a kimenetét adja. */
    private function futtat(array $keres, bool $webrol): string {
        $_REQUEST = $keres;
        ob_start();
        try {
            if ($webrol) {
                new class extends \Html\Cron {
                    protected static function sapi(): string {
                        return 'apache2handler';
                    }
                };
            } else {
                new \Html\Cron();
            }
        } finally {
            $kimenet = (string) ob_get_clean();
        }
        return $kimenet;
    }

    /** POST-kérés, a böngésző sütijéből számolt tokennel vagy anélkül. */
    private function post(bool $tokennel): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $tokennel ? [\Csrf::FIELD => \Csrf::token()] : [];
    }

    /** Webes kérés, aminek el kell utasítódnia: kivétel és 403. */
    private function elutasitas(array $keres): \Throwable {
        try {
            $this->futtat($keres, true);
        } catch (\Throwable $e) {
            $this->assertSame(403, http_response_code(), 'A visszautasított webes kérés státusza nem 403.');
            return $e;
        }
        $this->fail('A webes kérés jogosultság nélkül is lefutott.');
    }

    private function allapot(): object {
        return DB::table('crons')->where('id', $this->jobId)->first();
    }

    private function assertLefutott(): void {
        $sor = $this->allapot();
        $this->assertSame(0, (int) $sor->attempts, 'A munka nem futott le (foglalt a miserend_cron zár?).');
        $this->assertNotSame(self::REGEN, (string) $sor->lastsuccess_at);
    }

    private function assertNemFutott(): void {
        $sor = $this->allapot();
        $this->assertSame(3, (int) $sor->attempts, 'A munka elindult (az attempts nőtt vagy nullázódott).');
        $this->assertSame(self::REGEN, (string) $sor->lastsuccess_at);
    }

    /** Bejelentkezett felhasználó a megadott jogokkal, a tranzakción belül. */
    private function felhasznalo(string $jogok): \User {
        $uid = (int) DB::table('user')->max('uid') + 1;
        DB::table('user')->insert([
            'uid'       => $uid,
            'login'     => 'crontest' . $uid,
            'jelszo'    => 'x',
            'jogok'     => $jogok,
            'regdatum'  => date('Y-m-d H:i:s'),
            'lastlogin' => date('Y-m-d H:i:s'),
            'email'     => 'crontest' . $uid . '@example.invalid',
            'becenev'   => 'Cron',
            'nev'       => 'Cron Teszt',
        ]);
        $user = new \User($uid);
        $user->loggedin = true;
        return $user;
    }
}
