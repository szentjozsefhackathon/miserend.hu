<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #1066: egy cron-kör eddig egyetlen munkát futtatott, a hoszt crontabja 5 percenként
 * kopog. Élesben 2026-12-25 06:28-kor kilenc munka várt egyszerre, a 15 perces
 * Email::sendQueued() pedig kiszorult az 1–6 órás ablakából: a sorban álló levelek a
 * következő éjjelig ott maradtak.
 */
class CronRoundTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        DB::connection()->beginTransaction();
        // Csak az legyen esedékes, amit a teszt kér.
        DB::table('crons')->update(['deadline_at' => date('Y-m-d H:i:s', strtotime('+1 day')), 'attempts' => 0]);
        CronRoundTestCron::$ran = [];
        CronRoundTestCron::$failing = [];
        CronRoundTestCron::$seconds = 240;
    }

    protected function tearDown(): void {
        DB::connection()->rollBack();
        unset($_REQUEST['cron_id']);
        parent::tearDown();
    }

    /** Három ablak nélküli munka, a legrégebben esedékessel kezdve. */
    private function threeDue(): void {
        foreach (['cleanUsageStats' => '-3 hours', 'cleanOut' => '-2 hours', 'cleanExternalApiStats' => '-1 hour'] as $function => $ago) {
            DB::table('crons')->where('function', $function)
                ->update(['deadline_at' => date('Y-m-d H:i:s', strtotime($ago))]);
        }
    }

    private function round(): void {
        ob_start();
        try {
            new CronRoundTestCron();
        } finally {
            ob_end_clean();
        }
    }

    private function job(string $function): \Eloquent\Cron {
        return \Eloquent\Cron::where('function', $function)->firstOrFail();
    }

    public function testACommandLineRoundRunsEveryDueJob(): void {
        $this->threeDue();
        $before = date('Y-m-d H:i:s', time() - 1);

        $this->round();

        $this->assertSame(['cleanUsageStats', 'cleanOut', 'cleanExternalApiStats'], CronRoundTestCron::$ran);
        foreach (CronRoundTestCron::$ran as $function) {
            $job = $this->job($function);
            $this->assertGreaterThanOrEqual($before, $job->lastsuccess_at, $function);
            $this->assertGreaterThan(date('Y-m-d H:i:s'), $job->deadline_at, $function);
        }
    }

    /** A bukás jelzője a példányon ült: a kör későbbi munkáinak sikere elveszett volna. */
    public function testAFailedJobDoesNotSpoilTheRestOfTheRound(): void {
        $this->threeDue();
        CronRoundTestCron::$failing = ['cleanOut'];
        $before = date('Y-m-d H:i:s', time() - 1);

        $this->round();

        $this->assertSame(['cleanUsageStats', 'cleanOut', 'cleanExternalApiStats'], CronRoundTestCron::$ran);
        $failed = $this->job('cleanOut');
        $this->assertSame(1, (int) $failed->attempts);
        $this->assertGreaterThan(date('Y-m-d H:i:s'), $failed->deadline_at);
        $after = $this->job('cleanExternalApiStats');
        $this->assertSame(0, (int) $after->attempts);
        $this->assertGreaterThanOrEqual($before, $after->lastsuccess_at);
    }

    public function testAnExhaustedBudgetStartsNoFurtherJob(): void {
        $this->threeDue();
        CronRoundTestCron::$seconds = 0;

        $this->round();

        $this->assertSame(['cleanUsageStats'], CronRoundTestCron::$ran);
    }

    public function testAManualRunStartsOnlyTheRequestedJob(): void {
        $this->threeDue();
        $_REQUEST['cron_id'] = $this->job('cleanOut')->id;

        $this->round();

        $this->assertSame(['cleanOut'], CronRoundTestCron::$ran);
    }
}

/** A munkákat nem futtatja, csak feljegyzi: a teszt a kör menetét méri, nem a munkákat. */
class CronRoundTestCron extends \Html\Cron {
    public static array $ran = [];
    public static array $failing = [];
    public static int $seconds = 240;

    protected function roundSeconds(): int {
        return self::$seconds;
    }

    function runJob($job) {
        self::$ran[] = $job->function;
        if (in_array($job->function, self::$failing, true)) {
            throw new \RuntimeException('szándékos tesztbukás');
        }
    }
}
