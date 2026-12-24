<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use Html\Ajax\Calendar\Suggestions;

/**
 * #1027: az üres módosításból (MODIFIED, üres `changes`) nem lesz javaslat.
 *
 * A régi naptár a változatlanul mentett miséből ilyet küldött:
 * `{"periodId":10,"massId":42,"massState":"MODIFIED","changes":{}}`. A szerver eltárolta,
 * értesítő levelet küldött róla, az elfogadása pedig az ugyanarra a misére függő valódi
 * javaslatokat alkalmazás nélkül lezárta (`findSuggestionsForMass`). A már tárolt ilyen
 * javaslat elfogadása ezt többé nem teszi.
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
class EmptyModificationSuggestionTest extends TestCase {

    private int $churchId;
    private $levelezes;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();

        $GLOBALS['user'] = new \User();
        // A beküldés értesítő levelei fekete lyukba mennek, ahogy a `testing` környezetben.
        $this->levelezes = $GLOBALS['config']['mail']['debug'];
        $GLOBALS['config']['mail']['debug'] = 5;

        // Saját, nem jóváhagyott templom, mint a MassClearedFieldsTest-ben.
        $minta = (array) DB::table('templomok')->where('ok', 'i')->first();
        $minta['id'] = szabadTemplomId();
        $minta['nev'] = 'Üres javaslat teszt';
        $minta['ok'] = 'n';
        DB::table('templomok')->insert($minta);
        $this->churchId = $minta['id'];
    }

    protected function tearDown(): void {
        if (DB::transactionLevel() > 0) {
            DB::rollBack(0);
        }
        $GLOBALS['config']['mail']['debug'] = $this->levelezes;
        $GLOBALS['user'] = new \User();
        parent::tearDown();
    }

    // ---- a szűrő -------------------------------------------------------------------

    /** Üres, null vagy hiányzó változáslista: az elfogadása semmit nem írna át. */
    public function testAzUresModositastEldobom(): void {
        $javaslatok = [
            ['massId' => 1, 'massState' => 'MODIFIED', 'changes' => []],
            ['massId' => 2, 'massState' => 'MODIFIED', 'changes' => null],
            ['massId' => 3, 'massState' => 'MODIFIED'],
        ];

        self::assertSame([], Suggestions::withoutEmptyModifications($javaslatok));
    }

    /** A kiürített mező kifejezett null (#1022): ez valódi változás. */
    public function testAKifejezettNullValtozasMarad(): void {
        $javaslat = ['massId' => 1, 'massState' => 'MODIFIED', 'changes' => ['exdate' => null]];

        self::assertSame([$javaslat], Suggestions::withoutEmptyModifications([$javaslat]));
    }

    /** A törlés változáslistája mindig üres; az új misénél maga a mise a változás. */
    public function testATorlesEsAzUjMiseMarad(): void {
        $javaslatok = [
            ['massId' => 1, 'massState' => 'DELETED', 'changes' => []],
            ['massState' => 'NEW', 'changes' => ['title' => 'Szentmise']],
        ];

        self::assertSame($javaslatok, Suggestions::withoutEmptyModifications($javaslatok));
    }

    public function testASorrendMegmarad(): void {
        $a = ['massId' => 1, 'massState' => 'MODIFIED', 'changes' => ['title' => 'A']];
        $b = ['massId' => 2, 'massState' => 'MODIFIED', 'changes' => []];
        $c = ['massId' => 3, 'massState' => 'DELETED', 'changes' => []];

        self::assertSame([$a, $c], Suggestions::withoutEmptyModifications([$a, $b, $c]));
    }

    // ---- a beküldés ----------------------------------------------------------------

    /** Csak üres módosítás jött: nincs mit beküldeni, csomag és levél sem lesz. */
    public function testCsakUresModositasbolNemLeszCsomag(): void {
        $mise = $this->mise();

        $hiba = null;
        try {
            $this->bekuld([$this->uresModositas($mise)]);
        } catch (\RuntimeException $e) {
            $hiba = $e->getMessage();
        }

        self::assertSame('sendJsonError(400): Üres javaslatot nem lehet beküldeni.', $hiba);
        self::assertSame(0, DB::table('cal_suggestion_packages')->where('church_id', $this->churchId)->count());
    }

    /** Vegyes beküldés (régi kliens): a valódi javaslat bekerül, az üres nem. */
    public function testVegyesBekuldesbolCsakAValodiJavaslatMarad(): void {
        $uresMise = $this->mise();
        $valodiMise = $this->mise();

        $this->bekuld([
            $this->uresModositas($uresMise),
            ['massId' => $valodiMise, 'massState' => 'MODIFIED', 'changes' => ['title' => 'Hajnali mise']],
        ]);

        $csomagok = DB::table('cal_suggestion_packages')->where('church_id', $this->churchId)->pluck('id')->all();
        self::assertCount(1, $csomagok);
        $javaslatok = DB::table('cal_suggestions')->where('package_id', $csomagok[0])->get()->all();
        self::assertCount(1, $javaslatok);
        self::assertSame($valodiMise, (int) $javaslatok[0]->mass_id);
        self::assertSame(['title' => 'Hajnali mise'], json_decode($javaslatok[0]->changes, true));
    }

    // ---- az elfogadás --------------------------------------------------------------

    /**
     * A már beküldött üres módosítás elfogadása semmit nem ír át, tehát az ugyanarra a misére
     * függő valódi javaslatot sem zárhatja le alkalmazás nélkül.
     */
    public function testAzUresJavaslatElfogadasaNemZarjaLeAValodit(): void {
        $mise = $this->mise();
        $ures = $this->fuggoCsomag($mise, []);
        $valodi = $this->fuggoCsomag($mise, ['title' => 'Hajnali mise']);

        $this->elfogad($ures);

        self::assertSame('ACCEPTED', $this->allapot($ures));
        self::assertSame('PENDING', $this->allapot($valodi));
        self::assertSame('Szentmise', DB::table('cal_masses')->where('id', $mise)->value('title'));
    }

    /** A valódi javaslat elfogadása továbbra is lezárja az ugyanarra a misére függőket. */
    public function testAValodiJavaslatElfogadasaLezarjaAzUreset(): void {
        $mise = $this->mise();
        $ures = $this->fuggoCsomag($mise, []);
        $valodi = $this->fuggoCsomag($mise, ['title' => 'Hajnali mise']);

        $this->elfogad($valodi);

        self::assertSame('ACCEPTED', $this->allapot($valodi));
        self::assertSame('ACCEPTED', $this->allapot($ures));
        self::assertSame('Hajnali mise', DB::table('cal_masses')->where('id', $mise)->value('title'));
    }

    /**
     * Az „egy alkalom szerkesztése" új misét és módosítást küld egy csomagban. Az elfogadása
     * nem zárhatja le a másik, csak új misét javasló csomagot: annak a miséje elveszne.
     */
    public function testAzUjMisetJavasloCsomagFuggobenMarad(): void {
        $mise = $this->mise();
        $vegyes = $this->fuggoCsomag($mise, ['title' => 'Hajnali mise']);
        $this->ujMiseJavaslat($vegyes, 'Pótmise');
        $masik = $this->fuggoCsomag($mise, []);
        DB::table('cal_suggestions')->where('package_id', $masik)->delete();
        $this->ujMiseJavaslat($masik, 'Esti mise');

        $this->elfogad($vegyes);

        self::assertSame('ACCEPTED', $this->allapot($vegyes));
        self::assertSame('PENDING', $this->allapot($masik));
    }

    // ---- segédek -------------------------------------------------------------------

    private function mise(): int {
        return (int) DB::table('cal_masses')->insertGetId([
            'church_id' => $this->churchId,
            'title' => 'Szentmise',
            'rite' => 'ROMAN_CATHOLIC',
            'lang' => 'hu',
            'start_date' => '2027-01-01T10:00:00',
            'created_at' => date('Y-m-d'),
            'updated_at' => date('Y-m-d'),
        ]);
    }

    /** Ahogy a régi naptár a változatlan mentésből küldte. */
    private function uresModositas(int $miseId): array {
        return ['periodId' => 10, 'massId' => $miseId, 'massState' => 'MODIFIED', 'changes' => new \stdClass()];
    }

    /** Függő csomag egyetlen MODIFIED javaslattal, ahogy a szerver eltárolta. */
    private function fuggoCsomag(int $miseId, array $valtozasok): int {
        $most = date('Y-m-d H:i:s');
        $csomagId = (int) DB::table('cal_suggestion_packages')->insertGetId([
            'church_id' => $this->churchId,
            'sender_name' => 'Teszt Beküldő',
            'sender_email' => null,
            'state' => 'PENDING',
            'created_at' => $most,
            'updated_at' => $most,
        ]);
        DB::table('cal_suggestions')->insert([
            'package_id' => $csomagId,
            'mass_id' => $miseId,
            'mass_state' => 'MODIFIED',
            'changes' => json_encode($valtozasok),
            'created_at' => $most,
            'updated_at' => $most,
        ]);
        return $csomagId;
    }

    private function ujMiseJavaslat(int $csomagId, string $cim): void {
        $most = date('Y-m-d H:i:s');
        DB::table('cal_suggestions')->insert([
            'package_id' => $csomagId,
            'mass_id' => null,
            'mass_state' => 'NEW',
            'changes' => json_encode([
                'church_id' => $this->churchId, 'title' => $cim, 'rite' => 'ROMAN_CATHOLIC', 'lang' => 'hu',
                'start_date' => '2027-01-01T18:00:00',
            ]),
            'created_at' => $most,
            'updated_at' => $most,
        ]);
    }

    private function allapot(int $csomagId): string {
        return (string) DB::table('cal_suggestion_packages')->where('id', $csomagId)->value('state');
    }

    /**
     * A végpont kilépés nélkül: hibánál `exit`-tel zárna, és vele az egész PHPUnit-futás.
     * Konstruktor nélkül, mert az a kérést dolgozná fel.
     */
    private function vegpont(): Suggestions {
        $vegpont = new class extends Suggestions {
            public $content;
            public $tid;
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
        $vegpont->tid = $this->churchId;
        return $vegpont;
    }

    /** Elfogadás szerkesztőként, a valódi úton (`handleModifiedPost`), mint a MassClearedFieldsTest-ben. */
    private function elfogad(int $csomagId): void {
        $adminUid = DB::table('user')->where('jogok', 'LIKE', '%miserend%')->value('uid');
        if (!$adminUid) {
            self::markTestSkipped('nincs miserend-jogú felhasználó a fejlesztői adatbázisban');
        }
        $GLOBALS['user'] = new \User($adminUid);

        (new ReflectionMethod(Suggestions::class, 'handleModifiedPost'))
            ->invoke($this->vegpont(), 'accept', $csomagId, ['state' => 'ACCEPTED']);
    }

    /**
     * A valódi beküldési út (`handleNewSuggestionPackage`). A kérés törzsét a `php://input`
     * helyére tett adatfolyam adja.
     */
    private function bekuld(array $javaslatok): void {
        $vegpont = $this->vegpont();

        \MockPhpInputStreamWrapper::mockPhpInput(json_encode([
            'churchId' => $this->churchId,
            'senderName' => 'Teszt Beküldő',
            'senderEmail' => null,
            'senderMessage' => null,
            'suggestions' => $javaslatok,
            'state' => 'PENDING',
        ]));
        try {
            (new ReflectionMethod(Suggestions::class, 'handleNewSuggestionPackage'))->invoke($vegpont);
        } finally {
            stream_wrapper_unregister('php');
            stream_wrapper_restore('php');
        }
    }
}
