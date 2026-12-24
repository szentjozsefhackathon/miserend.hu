<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * Az `emails.body` TEXT, legfeljebb 65 535 bájt. Szigorú SQL-módban a nagyobb törzs
 * mentése „Data too long for column 'body'" kivételt dobott, már a `send()` első
 * lépésénél: a levél nem ment ki, és a hívó címzett-ciklusa megállt.
 *
 * Az `Email::save()` mostantól levágja a túl nagy törzset, és a végére írja, hogy
 * levágta. Ez az utolsó védvonal; a sablonok maguk is korlátozzák a méretüket.
 *
 * Tranzakcióban fut, tearDown-ban rollback.
 */
final class EmailBodyLimitTest extends TestCase {

    private const CIM = 'torzs-hatar@example.invalid';

    private string $eredetiLog;
    private string $logFajl;

    protected function setUp(): void {
        $this->eredetiLog = (string) ini_get('error_log');
        $this->logFajl = (string) tempnam(sys_get_temp_dir(), 'email-torzs-');
        ini_set('error_log', $this->logFajl);

        DB::beginTransaction();
    }

    protected function tearDown(): void {
        DB::rollBack();

        ini_set('error_log', $this->eredetiLog);
        @unlink($this->logFajl);
    }

    private function level(string $torzs): \Eloquent\Email {
        $email = new \Eloquent\Email();
        $email->debug = 5; // fekete lyuk: SMTP nélkül, de a sor létrejön
        $email->type = 'phpunit';
        $email->subject = 'phpunit';
        $email->body = $torzs;
        return $email;
    }

    private function mentettTorzs(\Eloquent\Email $email): string {
        return (string) DB::table('emails')->where('id', $email->id)->value('body');
    }

    /** A LÉNYEG: a túl nagy levél kimegy, levágva, kivétel helyett. */
    public function testAnOversizedBodyIsCutInsteadOfThrowing(): void {
        $torzs = str_repeat("<p>Árvíztűrő tükörfúrógép &amp; társai</p>\n", 4000);
        self::assertGreaterThan(\Eloquent\Email::MAX_BODY_BYTES, strlen($torzs));

        $email = $this->level($torzs);
        self::assertTrue($email->send(self::CIM));

        $mentett = $this->mentettTorzs($email);
        self::assertLessThanOrEqual(\Eloquent\Email::MAX_BODY_BYTES, strlen($mentett));
        self::assertStringStartsWith(substr($torzs, 0, 1000), $mentett);
        self::assertStringContainsString('A levél túl hosszú volt, ezért itt levágtam.', $mentett);
        self::assertSame('blackhole', DB::table('emails')->where('id', $email->id)->value('status'));

        self::assertStringContainsString('[miserend] email törzs levágva', (string) file_get_contents($this->logFajl));
    }

    /** A sorba tett levélre is vigyáz: ott is a mentés szállt el. */
    public function testAnOversizedQueuedBodyIsCutToo(): void {
        $email = $this->level(str_repeat('x', \Eloquent\Email::MAX_BODY_BYTES + 1));
        self::assertTrue($email->addToQueue(self::CIM));

        self::assertLessThanOrEqual(\Eloquent\Email::MAX_BODY_BYTES, strlen($this->mentettTorzs($email)));
    }

    /**
     * Karaktert nem tör ketté, és félbevágott címkét vagy entitást sem hagy a végén. Az
     * eltolással a vágás az egység minden bájtjára esik egyszer.
     */
    public function testTheCutLeavesNoBrokenCharacterTagOrEntity(): void {
        $egyseg = '<a href="https://example.invalid/templom/1/javaslatok">ő&amp;ű</a>';
        foreach (range(0, strlen($egyseg) - 1) as $eltolas) {
            $email = $this->level(str_repeat('x', $eltolas) . str_repeat($egyseg, 2000));
            $email->send(self::CIM);

            $mentett = $this->mentettTorzs($email);
            $eleje = substr($mentett, 0, (int) strrpos($mentett, "\n<p><i>…A levél túl hosszú volt"));

            self::assertTrue(mb_check_encoding($mentett, 'UTF-8'), 'eltolás: ' . $eltolas);
            self::assertDoesNotMatchRegularExpression('/<[^<>]*$/', $eleje, 'félbevágott címke, eltolás: ' . $eltolas);
            self::assertDoesNotMatchRegularExpression('/&#?[a-zA-Z0-9]*$/', $eleje, 'félbevágott entitás, eltolás: ' . $eltolas);
        }
    }

    /** A határon belüli levélhez nem nyúl. */
    public function testABodyWithinTheLimitIsLeftAlone(): void {
        $torzs = str_repeat('ő', intdiv(\Eloquent\Email::MAX_BODY_BYTES, 2)) . 'x';
        self::assertSame(\Eloquent\Email::MAX_BODY_BYTES, strlen($torzs));

        $email = $this->level($torzs);
        $email->send(self::CIM);

        self::assertSame($torzs, $this->mentettTorzs($email));
        self::assertSame('', (string) file_get_contents($this->logFajl));
    }
}
