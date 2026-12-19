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
 * javaslatokat alkalmazás nélkül lezárta (`findSuggestionsForMass`).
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

    /**
     * A valódi beküldési út (`handleNewSuggestionPackage`), kilépés nélkül: a végpont hibánál
     * `exit`-tel zárna, és vele az egész PHPUnit-futás. A kérés törzsét a `php://input`
     * helyére tett adatfolyam adja.
     */
    private function bekuld(array $javaslatok): void {
        $vegpont = new class extends Suggestions {
            public $content;
            public $tid;
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException("sendJsonError($code): $message");
            }
        };
        $vegpont->tid = $this->churchId;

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
