<?php

use Eloquent\CalSuggestionPackage;
use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * A javaslat-értesítő levele nem fért az `emails.body`-ba.
 *
 * Az új mise mezőnként egy sort kap a levélben: kézzel felvitt misénél ~1,5 KB, egy
 * időszak átmásolásánál (a szerkesztő a teljes mise-objektumot küldi) ~3 KB. Az
 * `emails.body` TEXT (65 535 bájt), a MariaDB szigorú módban fut, tehát 22-39 új misétől
 * a `send()` első mentése „Data too long for column 'body'" kivételt dobott. A címzett-
 * ciklus megállt: a sorban utána jövők se levelet, se összefoglaló-tételt nem kaptak,
 * a beküldő pedig sikert látott.
 *
 * Tranzakcióban fut, tearDown-ban rollback. A levelek a debug 5-ös módban (fekete lyuk)
 * mennek, SMTP nélkül, de az `emails` sor ugyanúgy létrejön.
 */
final class SuggestionMailSizeTest extends TestCase {

    private array $eredetiConfig;
    private string $eredetiLog;
    private string $logFajl;
    private int $churchId;
    private int $egyhazmegyeId;

    protected function setUp(): void {
        global $config;
        $this->eredetiConfig = $config;
        $config['mail']['debug'] = 5;

        $this->eredetiLog = (string) ini_get('error_log');
        $this->logFajl = (string) tempnam(sys_get_temp_dir(), 'javaslat-level-');
        ini_set('error_log', $this->logFajl);

        DB::beginTransaction();

        $this->egyhazmegyeId = (int) DB::table('egyhazmegye')->insertGetId(['nev' => 'Javaslat-levél teszt egyházmegye']);

        $this->churchId = szabadTemplomId();
        DB::table('templomok')->insert([
            'id' => $this->churchId, 'nev' => 'Javaslat-levél teszt templom', 'ok' => 'i',
            'lat' => 47.0, 'lon' => 19.0, 'egyhazmegye' => $this->egyhazmegyeId,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();

        global $config;
        $config = $this->eredetiConfig;

        ini_set('error_log', $this->eredetiLog);
        @unlink($this->logFajl);
    }

    /** @return array{0:int,1:string} uid és email */
    private function felhasznalo(string $gyakorisag, string $jogok = ''): array {
        $login = 'jl' . bin2hex(random_bytes(4));
        $email = $login . '@example.invalid';
        $uid = (int) DB::table('user')->insertGetId([
            'login' => $login, 'nev' => 'Teszt ' . $login, 'email' => $email, 'jelszo' => 'x',
            'jogok' => $jogok, 'notifications' => 1, 'notification_frequency' => $gyakorisag,
        ]);
        return [$uid, $email];
    }

    private function admin(string $gyakorisag): string {
        return $this->felhasznalo($gyakorisag, 'miserend')[1];
    }

    private function egyhazmegyeiFelelos(string $gyakorisag): string {
        [$uid, $email] = $this->felhasznalo($gyakorisag);
        DB::table('egyhazmegye')->where('id', $this->egyhazmegyeId)
            ->update(['felelos' => DB::table('user')->where('uid', $uid)->value('login')]);
        return $email;
    }

    private function gondnok(string $gyakorisag): string {
        [$uid, $email] = $this->felhasznalo($gyakorisag);
        DB::table('church_holders')->insert(['user_id' => $uid, 'church_id' => $this->churchId, 'status' => 'allowed']);
        return $email;
    }

    /**
     * Új mise, ahogy az időszak-másolás küldi: a teljes mise-objektum, üres mezőkkel együtt.
     * A levélben ~3 KB.
     */
    private function ujMise(int $i): array {
        $kezdes = sprintf('2026-11-29T%02d:00:00', 6 + $i % 12);
        return [
            'periodId' => 15,
            'massState' => 'NEW',
            'changes' => [
                'churchId' => $this->churchId, 'externalCalendarId' => null, 'periodId' => 15,
                'title' => 'Szentmise', 'types' => [], 'rite' => 'ROMAN_CATHOLIC', 'startDate' => $kezdes,
                'duration' => null,
                'rrule' => ['freq' => 'weekly', 'until' => '2026-12-24T23:59:59', 'dtstart' => $kezdes,
                    'byweekday' => ['MO', 'TU', 'WE', 'TH', 'FR', 'SA']],
                'experiod' => [22, 25, 42, 1, 41, 38, 2, 40], 'manualExperiod' => null, 'exdate' => null,
                'lang' => 'hu', 'comment' => 'rorate', 'locationLat' => null, 'locationLon' => null,
                'locationName' => null, 'imported' => false,
            ],
        ];
    }

    private function csomag(array $javaslatok, string $osztaly = CalSuggestionPackage::class): CalSuggestionPackage {
        $csomag = CalSuggestionPackage::create([
            'church_id' => $this->churchId,
            'sender_name' => 'Kovács Péter',
            'sender_email' => 'kovacs.peter@example.invalid',
            'sender_message' => 'Felvittem a teljes miserendet.',
            'state' => 'PENDING',
        ]);
        foreach ($javaslatok as $javaslat) {
            $csomag->suggestions()->create([
                'period_id' => $javaslat['periodId'] ?? null,
                'mass_id' => $javaslat['massId'] ?? null,
                'mass_state' => $javaslat['massState'],
                'changes' => $javaslat['changes'] ?? null,
            ]);
        }

        return $osztaly::findOrFail($csomag->id);
    }

    private function level(string $cim): ?stdClass {
        return DB::table('emails')->where('to', $cim)->orderByDesc('id')->first();
    }

    private function osszefoglaloTetel(string $cim): bool {
        return DB::table('notification_digest_items')->where('email', $cim)->whereNull('sent_at')->exists();
    }

    /**
     * A LÉNYEG: a 60 misés csomag levele mindhárom címzett-csoportnál elfér, és a többit
     * egy „…és még N" sor foglalja össze, a csomag jóváhagyó oldalára mutató linkkel.
     * Javítás nélkül ez a levél ~180 KB, és már az első címzettnél elszáll.
     */
    public function testAnOversizedPackageMailFitsAndSummarizesTheRest(): void {
        $cimek = [
            'suggestion_admin' => $this->admin('instant'),
            'suggestion_diocese' => $this->egyhazmegyeiFelelos('instant'),
            'suggestion_responsible' => $this->gondnok('instant'),
        ];
        $csomag = $this->csomag(array_map(fn($i) => $this->ujMise($i), range(0, 59)));

        self::assertTrue($csomag->emails(), 'egyik címzettnél sem lehet hiba');

        foreach ($cimek as $tipus => $cim) {
            $level = $this->level($cim);
            self::assertNotNull($level, $tipus . ': a levélnek el kell készülnie');
            self::assertSame($tipus, $level->type);
            self::assertLessThanOrEqual(CalSuggestionPackage::MAX_TORZS_BAJT, strlen($level->body), $tipus);

            $felsorolt = substr_count($level->body, 'ÚJ mise');
            self::assertGreaterThan(0, $felsorolt, $tipus . ': legalább egy misét fel kell sorolni');
            self::assertLessThanOrEqual(CalSuggestionPackage::MAX_TETEL, $felsorolt, $tipus);

            self::assertStringContainsString('Javasolt változások (60 db)', $level->body, $tipus . ': a fejléc az összeset számolja');
            self::assertStringContainsString('…és még ' . (60 - $felsorolt) . ' javasolt változás', $level->body, $tipus);
            self::assertStringContainsString('/templom/' . $this->churchId . '/javaslatok?packageId=' . $csomag->id, $level->body, $tipus);
        }
    }

    /**
     * Egy címzett hibája nem állítja meg a többiekét: a sorban utána jövő azonnali
     * címzett levelet, a napi összefoglalós címzettek tételt kapnak, a hiba pedig
     * `[miserend]` előtaggal kerül a naplóba.
     *
     * Az adminok kerülnek sorra elsőként, ezért a hibázó címzett egy admin.
     */
    public function testTheRecipientsAfterAFailingOneStillGetTheirs(): void {
        $hibazo = $this->admin('instant');
        $egyhazmegyei = $this->egyhazmegyeiFelelos('daily');
        $azonnali = $this->gondnok('instant');
        $napi = $this->gondnok('daily');

        HibazoJavaslatCsomag::$hibazoCim = $hibazo;
        $csomag = $this->csomag([$this->ujMise(0)], HibazoJavaslatCsomag::class);

        self::assertFalse($csomag->emails(), 'a hibát a visszatérési érték jelzi');

        self::assertNull($this->level($hibazo));
        self::assertNotNull($this->level($azonnali), 'a hiba utáni azonnali címzett is megkapja a levelet');
        self::assertTrue($this->osszefoglaloTetel($egyhazmegyei), 'a hiba utáni napi címzett is megkapja a tételt');
        self::assertTrue($this->osszefoglaloTetel($napi), 'a hiba utáni napi címzett is megkapja a tételt');

        $naplo = (string) file_get_contents($this->logFajl);
        self::assertStringContainsString('[miserend] Javaslat-értesítő (csomag #' . $csomag->id, $naplo);
        self::assertStringContainsString('szimulált hiba', $naplo);
    }

    /** A kis csomag levele ugyanaz, mint a korlát előtt: minden javaslat, „és még" nélkül. */
    public function testASmallPackageMailIsUnchanged(): void {
        $cim = $this->gondnok('instant');
        $csomag = $this->csomag([
            $this->ujMise(0),
            ['massId' => 101549, 'massState' => 'MODIFIED', 'changes' => ['startDate' => '2026-11-29T07:00:00', 'comment' => 'rorate']],
            ['massId' => 101550, 'massState' => 'DELETED', 'changes' => []],
        ]);

        self::assertTrue($csomag->emails());

        $level = $this->level($cim);
        self::assertNotNull($level);
        self::assertStringContainsString('Javasolt változások (3 db)', $level->body);
        self::assertSame(1, substr_count($level->body, 'ÚJ mise'));
        self::assertSame(1, substr_count($level->body, 'MÓDOSÍTOTT mise'));
        self::assertSame(1, substr_count($level->body, 'TÖRÖLT mise'));
        self::assertStringNotContainsString('és még', $level->body);

        // Bájtra ugyanaz, mint a korlát nélküli renderelés (a modellt adja a sablonnak).
        $regi = CalSuggestionPackage::with('suggestions', 'church')->findOrFail($csomag->id);
        $regi->addressee = (object) ['email' => $cim];
        $mail = new \Eloquent\Email();
        $mail->render('suggestion_responsible', $regi);
        self::assertSame($mail->body, $level->body);
    }
}

/** A teszt kedvéért: egy kijelölt címzettnél elszáll a küldés, mint élesben a túl nagy levél. */
final class HibazoJavaslatCsomag extends CalSuggestionPackage {

    public static ?string $hibazoCim = null;

    public function sendMail(string $type, string $to, $addressee = false): bool {
        if ($to === self::$hibazoCim) {
            throw new \RuntimeException('szimulált hiba');
        }
        return parent::sendMail($type, $to, $addressee);
    }
}
