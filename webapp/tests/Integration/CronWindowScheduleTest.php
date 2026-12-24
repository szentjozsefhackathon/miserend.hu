<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * A crons tábla szintjén ugyanaz, mint a CronWindowDriftTest: a napi ablakos munka
 * sikere és bukása után a határidő a következő ablak elejére kerül, és az ablakon kívül
 * esedékessé vált munka a következő ablakban fut le.
 *
 * Rögzített órával: a success(), backOff() és nextDue() időbélyeget is kaphat.
 */
class CronWindowScheduleTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        DB::connection()->beginTransaction();
    }

    protected function tearDown(): void {
        DB::connection()->rollBack();
        parent::tearDown();
    }

    private function job(string $function, string $frequency, ?string $from, ?string $until, string $deadline): \Eloquent\Cron {
        $cron = new \Eloquent\Cron();
        $cron->class = '\Crons';
        $cron->function = $function;
        $cron->frequency = $frequency;
        $cron->from = $from;
        $cron->until = $until;
        $cron->attempts = 0;
        $cron->deadline_at = $deadline;
        $cron->save();
        return $cron;
    }

    public function testSuccessAnchorsTheDeadlineToTheNextWindowStart(): void {
        $job = $this->job('tesztSzentsegimadas', '1 day', '2am', '5am', '2026-12-18 04:47:00');
        $job->attempts = 2;

        $job->success(strtotime('2026-12-18 04:52:31'));
        $job->refresh();

        $this->assertSame('2026-12-19 02:00:00', (string) $job->deadline_at);
        $this->assertSame('2026-12-18 04:52:31', (string) $job->lastsuccess_at);
        $this->assertSame(0, (int) $job->attempts);
    }

    /** Bukás után is a szokásos ritmus jön, tehát ugyanaz a horgony. */
    public function testFailureIsAnchoredToo(): void {
        $job = $this->job('tesztSzentsegimadas', '1 day', '2am', '5am', '2026-12-18 02:00:00');

        $job->backOff(strtotime('2026-12-18 02:07:10'));
        $job->refresh();

        $this->assertSame('2026-12-19 02:00:00', (string) $job->deadline_at);
        $this->assertNull($job->lastsuccess_at);
    }

    public function testAJobWithoutAWindowKeepsNowPlusFrequency(): void {
        $job = $this->job('tesztAblakNelkul', '1 day', null, null, '2026-12-18 04:47:00');

        $job->success(strtotime('2026-12-18 04:52:31'));
        $job->refresh();

        $this->assertSame('2026-12-19 04:52:31', (string) $job->deadline_at);
    }

    /**
     * Az élesben látott állapot: a határidő 04:52, az ablak 5-kor zár. Zárt ablakban nem
     * indul, a következő ablakban igen, és onnan az ablak elejéhez igazodik.
     */
    public function testAJobDuePastItsWindowRunsInTheNextWindow(): void {
        // Csak a tesztmunka legyen esedékes.
        DB::table('crons')->update(['deadline_at' => '2027-06-01 00:00:00']);
        $job = $this->job('tesztSzentsegimadas', '1 day', '2am', '5am', '2026-12-19 04:52:00');

        // Nyitott ablak, de még nincs itt a határidő. A valódi óra már túl van rajta,
        // tehát ez bukik el, ha a nextDue() a megadott idő helyett a valódit nézi.
        $this->assertNull(\Eloquent\Cron::nextDue(strtotime('2026-12-19 04:50:00')), 'a határidő előtt nem esedékes');

        foreach (['2026-12-19 05:00:00', '2026-12-19 14:00:00', '2026-12-20 01:55:00'] as $mikor) {
            $this->assertNull(\Eloquent\Cron::nextDue(strtotime($mikor)), "zárt ablak: $mikor");
        }

        $kovetkezo = \Eloquent\Cron::nextDue(strtotime('2026-12-20 02:05:00'));
        $this->assertNotNull($kovetkezo, 'a következő ablakban sorra kell kerülnie');
        $this->assertSame($job->id, $kovetkezo->id);

        $kovetkezo->success(strtotime('2026-12-20 02:07:10'));
        $kovetkezo->refresh();
        $this->assertSame('2026-12-21 02:00:00', (string) $kovetkezo->deadline_at);
    }

    /** A legrégebben esedékes, NYITOTT ablakú munka indul; a zárt ablakú nem állja el az utat. */
    public function testAClosedWindowDoesNotBlockOtherJobs(): void {
        DB::table('crons')->update(['deadline_at' => '2027-06-01 00:00:00']);
        $this->job('tesztZartAblak', '1 day', '2am', '5am', '2026-12-19 04:52:00');
        $nyitott = $this->job('tesztAblakNelkul', '1 day', null, null, '2026-12-19 09:00:00');

        $kovetkezo = \Eloquent\Cron::nextDue(strtotime('2026-12-19 14:00:00'));

        $this->assertNotNull($kovetkezo);
        $this->assertSame($nyitott->id, $kovetkezo->id);
    }
}
