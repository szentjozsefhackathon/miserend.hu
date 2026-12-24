<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/** „Jók az időpontok" és „Nem jók": mit jegyzünk meg, mit nem, és mikor évül el. Valódi kérésekkel, mint a böngésző. */
class VisitorConfirmationTest extends TestCase {

    private int $church;

    protected function setUp(): void {
        $this->church = szabadTemplomId();
        DB::table('templomok')->insert(['id' => $this->church, 'nev' => 'Próba templom', 'ok' => 'i', 'miseaktiv' => 1,
            'frissites' => '2020-01-01', 'lat' => 47.0, 'lon' => 19.0, 'boundaries_checked_at' => date('Y-m-d H:i:s'),
            'plebania' => '', 'leiras' => '', 'megjegyzes' => '', 'misemegj' => '', 'bucsu' => '', 'adminmegj' => '', 'log' => '']);
        $start = date('Y') . '-01-01T08:00:00';
        DB::table('cal_masses')->insert(['church_id' => $this->church, 'title' => 'Szentmise', 'types' => '[]',
            'rite' => 'ROMAN_CATHOLIC', 'start_date' => $start, 'duration' => '{"hours":1}', 'lang' => 'hu', 'comment' => '',
            'rrule' => json_encode(['freq' => 'daily', 'dtstart' => $start, 'until' => (date('Y') + 1) . '-12-31T23:59:59']),
            'created_at' => '2020-01-01', 'updated_at' => '2020-01-01']);
    }

    protected function tearDown(): void {
        DB::table('visitor_confirmations')->where('church_id', '>=', $this->church)->delete();
        DB::table('cal_masses')->where('church_id', $this->church)->delete();
        DB::table('church_links')->where('church_id', $this->church)->delete();
        DB::table('templomok')->where('id', $this->church)->delete();
    }

    private function click(\CsrfFormClient $visitor, array $fields = [], bool $token = true): string {
        return $visitor->post('/ajax/confirmschedule', $fields + ['tid' => $this->church, 'day' => date('Y-m-d'), 'website' => ''],
            $token, '/templom/' . $this->church);
    }

    /** Az utolsó „jók" és „nem jók" jelzés napja. */
    private function days(): array {
        $row = DB::table('visitor_confirmations')->where('church_id', $this->church)->first();
        return [$row->good_on ?? null, $row->wrong_on ?? null];
    }

    private function line(string $which = 'good'): ?string {
        return \VisitorConfirmation::forChurch(\Eloquent\Church::find($this->church))[$which] ?? null;
    }

    private function page(?\CsrfFormClient $visitor = null): string {
        return ($visitor ?? new \CsrfFormClient())->get('/templom/' . $this->church);
    }

    public function testGoodTimesAreShownToTheOtherVisitors(): void {
        $visitor = new \CsrfFormClient();
        self::assertMatchesRegularExpression('/id="church-good" hidden/', $this->page($visitor));

        // JavaScript nélkül a válasz átirányítás, a kliens tehát a templom oldalát kapja vissza.
        $this->click($visitor);
        self::assertSame([date('Y-m-d'), null], $this->days());
        $page = $this->page();
        self::assertStringContainsString('Egy látogató szerint jók az időpontok (' . date('Y') . '. ', $page);
        self::assertMatchesRegularExpression('/id="church-wrong" hidden/', $page);

        // Aki többször jelez, ugyanazt a dátumot írja felül.
        $this->click($visitor);
        self::assertSame(1, DB::table('visitor_confirmations')->where('church_id', $this->church)->count());
        self::assertSame('2020-01-01', (string) DB::table('templomok')->where('id', $this->church)->value('frissites'));
    }

    /** A látogató böngészőjében semmi nem marad: a jelzéstől nem kap sütit. */
    public function testTheVisitorGetsNoCookie(): void {
        $visitor = new \CsrfFormClient();
        $this->page($visitor);
        $before = $visitor->sutik();
        $this->click($visitor);
        $this->click($visitor, ['answer' => 'wrong']);
        self::assertSame($before, $visitor->sutik());
        self::assertSame(['csrf'], array_keys($before));
    }

    /** „Csak jelzem": egy kattintás, és a többi látogató figyelmeztetést kap. */
    public function testWrongTimesWarnTheOtherVisitors(): void {
        self::assertStringContainsString('Csak jelzem, hogy nem jók', $this->page());
        $this->click(new \CsrfFormClient(), ['answer' => 'wrong']);
        self::assertSame([null, date('Y-m-d')], $this->days());

        $page = $this->page();
        self::assertStringContainsString('Egy látogató szerint nem jók az időpontok (' . date('Y') . '. ', $page);
        self::assertDoesNotMatchRegularExpression('/id="church-wrong" hidden/', $page);
        self::assertStringContainsString('Indulás előtt kérdezd meg a plébániát.', $page);
        DB::table('church_links')->insert(['church_id' => $this->church, 'href' => 'https://plebania.example/']);
        self::assertStringContainsString('<a href="https://plebania.example/" target="_blank" rel="noopener">a plébánia oldalán</a>', $this->page());

        // Más szerint jók: mindkettő látszik.
        $this->click(new \CsrfFormClient());
        self::assertSame([date('Y-m-d'), date('Y-m-d')], $this->days());

        // A szerkesztő ellenőrizte: a figyelmeztetés eltűnik.
        DB::table('templomok')->where('id', $this->church)->update(['frissites' => date('Y-m-d')]);
        self::assertSame(['', ''], [$this->line(), $this->line('wrong')]);
    }

    /** A plébánia honlapja az első, utána a Facebook. YouTube és nem webcím nem lehet. */
    public function testParishPage(): void {
        $links = fn(string ...$hrefs) => array_map(fn($href) => ['href' => $href], $hrefs);
        $page = fn(string ...$hrefs) => \VisitorConfirmation::parishPage($links(...$hrefs));
        self::assertSame('https://plebania.hu/', $page('https://www.facebook.com/x', 'https://youtube.com/x', 'https://plebania.hu/'));
        self::assertSame('https://www.facebook.com/x', $page('javascript:alert(1)', 'https://youtu.be/x', 'https://www.facebook.com/x'));
        self::assertNull($page('javascript:alert(1)', 'www.plebania.hu'));
        self::assertNull($page());
    }

    public function testHiddenFieldAndMissingTokenAreNotCounted(): void {
        $this->click(new \CsrfFormClient(), ['website' => 'http://example.com']);
        self::assertSame([null, null], $this->days(), 'kitöltött rejtett mező');

        $visitor = new \CsrfFormClient();
        $this->click($visitor, [], false);
        self::assertStringContainsString('403', $visitor->utolsoStatusz);
        self::assertSame([null, null], $this->days(), 'token nélkül');
    }

    public function testDailyLimit(): void {
        $rows = [];
        $earlier = DB::table('visitor_confirmations')->where('good_on', date('Y-m-d'))->orWhere('wrong_on', date('Y-m-d'))->count();
        for ($i = 1; $i <= \VisitorConfirmation::DAILY_LIMIT - $earlier; $i++) {
            $rows[] = ['church_id' => $this->church + $i, 'good_on' => date('Y-m-d')];
        }
        DB::table('visitor_confirmations')->insert($rows);
        self::assertFalse(\VisitorConfirmation::add($this->church, \VisitorConfirmation::WRONG));
        self::assertSame([null, null], $this->days());

        DB::table('visitor_confirmations')->where('church_id', $this->church + 1)->delete();
        self::assertTrue(\VisitorConfirmation::add($this->church, \VisitorConfirmation::WRONG));
        self::assertSame([null, date('Y-m-d')], $this->days());
    }

    /** A „nem jók" magától eltűnik, a „jók" marad: az csak egy dátum, nem riaszt el senkit. */
    public function testTheWarningExpires(): void {
        $day = fn(int $days) => date('Y-m-d', strtotime("-$days days"));
        DB::table('visitor_confirmations')->insert(['church_id' => $this->church, 'good_on' => $day(400),
            'wrong_on' => $day(\VisitorConfirmation::WRONG_DAYS)]);
        self::assertNotSame('', $this->line('wrong'));

        DB::table('visitor_confirmations')->where('church_id', $this->church)
            ->update(['wrong_on' => $day(\VisitorConfirmation::WRONG_DAYS + 1)]);
        self::assertSame('', $this->line('wrong'));
        self::assertNotSame('', $this->line());
    }

    public function testChangedMassesMakeOlderAnswersInvalid(): void {
        [$good, $wrong] = [date('Y-m-d', strtotime('-5 days')), date('Y-m-d', strtotime('-20 days'))];
        DB::table('visitor_confirmations')->insert(['church_id' => $this->church, 'good_on' => $good, 'wrong_on' => $wrong]);
        self::assertStringStartsWith('Egy látogató szerint jók az időpontok (', $this->line());
        self::assertStringStartsWith('Egy látogató szerint nem jók az időpontok (', $this->line('wrong'));

        // Módosított mise: az aznapi jelzés sem számít.
        DB::table('cal_masses')->where('church_id', $this->church)->update(['updated_at' => $wrong]);
        self::assertSame('', $this->line('wrong'));
        self::assertNotSame('', $this->line());
        // Törölt mise: csak a templom dátuma változik.
        DB::table('templomok')->where('id', $this->church)->update(['frissites' => $good]);
        self::assertSame('', $this->line());
    }

    public function testAPageOpenedBeforeTheChangeIsNotCounted(): void {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        DB::table('cal_masses')->where('church_id', $this->church)->update(['updated_at' => $yesterday]);
        $visitor = new \CsrfFormClient();
        $this->click($visitor, ['day' => $yesterday]);
        self::assertSame([null, null], $this->days());
        self::assertStringContainsString('action="/ajax/confirmschedule"', $this->page($visitor), 'a friss lapról jelezhet');

        // Ma változott: ma nincs gomb, és a kézzel küldött kérés sem számít.
        $this->page($visitor);
        DB::table('cal_masses')->where('church_id', $this->church)->update(['updated_at' => date('Y-m-d')]);
        self::assertStringNotContainsString('action="/ajax/confirmschedule"', $this->page($visitor));
        $this->click($visitor, ['day' => '2999-01-01']);
        self::assertSame([null, null], $this->days());
    }

    /** Az importált miséket a napi import újraírja, ezért ott nem kérdezünk. */
    public function testImportedCalendarHasNoButton(): void {
        DB::table('cal_masses')->where('church_id', $this->church)->update(['external_calendar_id' => 1]);
        $page = $this->page();
        self::assertStringNotContainsString('action="/ajax/confirmschedule"', $page);
        self::assertStringNotContainsString('Javítom a naptárban', $page, 'importált misére a naptárban nem lehet javaslatot tenni');
        self::assertStringContainsString('Megírom, mi változott', $page);
        $this->click(new \CsrfFormClient());
        self::assertSame([null, null], $this->days());
    }

    public function testWithoutTheTableThePageHasNoButton(): void {
        DB::statement('RENAME TABLE visitor_confirmations TO visitor_confirmations_off');
        try {
            self::assertNull($this->line());
            $page = $this->page();
        } finally {
            DB::statement('RENAME TABLE visitor_confirmations_off TO visitor_confirmations');
        }
        self::assertStringContainsString('church-freshness--stale', $page);
        self::assertStringContainsString('Miserend', $page);
        self::assertStringNotContainsString('action="/ajax/confirmschedule"', $page);
        self::assertStringContainsString('Hibát találtál?', $page);
    }
}
