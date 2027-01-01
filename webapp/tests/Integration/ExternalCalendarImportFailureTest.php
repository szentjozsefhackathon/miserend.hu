<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #959: egy hibás külső naptár miatt hónapokig sikertelen volt a naptár-import cronja,
 * és sem a /health, sem a naptárak táblája nem mutatta, melyik naptár a hibás.
 *
 * Hálózat nélkül: a cron importálója kicserélhető, a jó naptár egy helyi fájlból jön, a
 * rossz úgy hasal el, ahogy a letöltő egy 404-re. A többi aktív naptárat a tranzakción
 * belül kikapcsoljuk, hogy a futás eredménye csak a teszt naptáraitól függjön.
 */
final class ExternalCalendarImportFailureTest extends TestCase
{
    private const JO_URL = 'https://naptar.example.test/jo.ics';
    /** A Google privát iCal-címének alakja: az útvonalban titkos token. */
    private const TOKEN = 'private-TITOK959';
    private const ROSSZ_URL = 'https://rossz.example.test/calendar/ical/x/' . self::TOKEN . '/basic.ics';

    private string $feedFajl;
    private string $naploFajl;
    private string $eredetiNaplo;

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection()->beginTransaction();

        Eloquent\ExternalCalendar::where('active', 1)->update(['active' => 0]);

        $this->feedFajl = (string) tempnam(sys_get_temp_dir(), 'naptar959');
        file_put_contents($this->feedFajl, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nUID:959-1@example.test\r\nSUMMARY:Vasárnapi szentmise\r\n"
            . "DTSTART;TZID=Europe/Budapest:20261220T100000\r\nDURATION:PT1H\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n");

        $this->naploFajl = sys_get_temp_dir() . '/miserend-naptar-import-959.log';
        @unlink($this->naploFajl);
        $this->eredetiNaplo = (string) ini_get('error_log');
        ini_set('error_log', $this->naploFajl);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->eredetiNaplo);
        @unlink($this->naploFajl);
        @unlink($this->feedFajl);
        DB::connection()->rollBack();
        parent::tearDown();
    }

    public function testEgyRosszFeedNemBuktatjaMegACront(): void
    {
        $jo = $this->naptar('Jó naptár', self::JO_URL);
        $rossz = $this->naptar('Rossz naptár', self::ROSSZ_URL);

        $kimenet = $this->futtat($this->importalo([self::JO_URL]));

        $jo->refresh();
        $this->assertNotNull($jo->last_import_at, 'a jó naptár frissül');
        $this->assertNull($jo->last_error);
        $this->assertTrue(Eloquent\CalMass::where('external_calendar_id', $jo->id)->exists());

        $rossz->refresh();
        $this->assertNull($rossz->last_import_at);
        $this->assertStringContainsString('HTTP 404', (string) $rossz->last_error);
        $this->assertNotNull($rossz->last_error_at);

        $this->assertStringContainsString('1 / 2 naptár importja elhasalt', $kimenet);

        // A napló a naptárat, a templomot és a hosztot is megnevezi. Az importáló a teljes
        // URL-t teszi az üzenetbe (ahogy a letöltő a #959 előtt): a recordFailure() akkor
        // is csak a hosztot engedi tovább, a naplóba, a /health-re és a cron kimenetébe.
        $naplo = (string) @file_get_contents($this->naploFajl);
        $this->assertStringContainsString(
            '[miserend] Naptár-import hiba, naptár #' . $rossz->id . ' (templom #1, rossz.example.test): '
                . 'Download failed: HTTP 404: Failed to download from rossz.example.test',
            $naplo
        );
        $this->assertStringNotContainsString(self::TOKEN, $naplo);
        $this->assertStringNotContainsString(self::TOKEN, (string) $rossz->last_error);
        $this->assertStringNotContainsString(self::TOKEN, $kimenet);
    }

    public function testHaMindenNaptarElhasalAFutasHibas(): void
    {
        $a = $this->naptar('A naptár', self::ROSSZ_URL);
        $b = $this->naptar('B naptár', 'https://masik.example.test/b.ics');

        $hiba = null;
        try {
            $this->futtat($this->importalo([]));
        } catch (RuntimeException $e) {
            $hiba = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $hiba, 'a teljes bukás kivételt dob');
        $this->assertStringContainsString('Mind a(z) 2 aktív külső naptár importja elhasalt', $hiba->getMessage());
        // A cron ezt az üzenetet a kimenetre és a naplóba is kiírja: token ebben sem lehet.
        $this->assertStringNotContainsString(self::TOKEN, $hiba->getMessage());

        // A bukott futás is rögzíti a hibát, sikeres importot viszont nem jelöl.
        foreach ([$a, $b] as $naptar) {
            $naptar->refresh();
            $this->assertNull($naptar->last_import_at);
            $this->assertStringContainsString('HTTP 404', (string) $naptar->last_error);
        }
    }

    public function testAHibaMegmaradAmigASikerNemTorli(): void
    {
        $ingadozoUrl = 'https://ingadozo.example.test/naptar.ics';
        $this->naptar('Mindig jó', self::JO_URL);
        $ingadozo = $this->naptar('Ingadozó', $ingadozoUrl);

        $this->futtat($this->importalo([self::JO_URL]));

        $ingadozo->refresh();
        $this->assertStringContainsString('HTTP 404', (string) $ingadozo->last_error);
        $this->assertNotNull($ingadozo->last_error_at);
        $this->assertNull($ingadozo->last_import_at);

        $this->futtat($this->importalo([self::JO_URL, $ingadozoUrl]));

        $ingadozo->refresh();
        $this->assertNull($ingadozo->last_error);
        $this->assertNull($ingadozo->last_error_at);
        $this->assertNotNull($ingadozo->last_import_at);
    }

    /**
     * Ha a feed neve már a templom másik naptáráé, a naptár az ideiglenes nevén importál.
     *
     * Eddig az átnevezés mentése az egyedi kulcson minden futáskor elhasalt, és a naptár
     * soha többé nem importált. Tipikus eset az URL-csere: a régi sor kikapcsolva is
     * megtartja a feedből vett nevét. A kulcs kollációja a kis- és nagybetűre, az ékezetre
     * nem érzékeny, ezért a feed nevét ettől eltérően írjuk.
     */
    public function testAFoglaltFeednevMellettIsImportal(): void
    {
        $this->naptar('Szent József templom - Miserend', 'https://regi.example.test/regi.ics', ['active' => 0]);
        $uj = $this->naptar('Naptár 1', self::JO_URL);
        $kapolnaUrl = 'https://kapolna.example.test/kapolna.ics';
        $kapolna = $this->naptar('Naptár 2', $kapolnaUrl);

        $kimenet = $this->futtat($this->importalo([self::JO_URL, $kapolnaUrl], [
            self::JO_URL => 'SZENT JOZSEF TEMPLOM - MISEREND',
            $kapolnaUrl => 'Kápolna',
        ]));

        $uj->refresh();
        $this->assertNull($uj->last_error);
        $this->assertNotNull($uj->last_import_at);
        $this->assertSame('Naptár 1', $uj->name, 'a foglalt név helyett marad az ideiglenes');
        $this->assertTrue(Eloquent\CalMass::where('external_calendar_id', $uj->id)->exists());
        $this->assertStringContainsString('a templom másik naptáráé, marad: Naptár 1', $kimenet);

        $kapolna->refresh();
        $this->assertSame('Kápolna', $kapolna->name, 'a szabad feednevet továbbra is átvesszük');
        $this->assertNull($kapolna->last_error);
    }

    /**
     * A hiba akkor is rögzül, ha a modellen félbemaradt módosítás ül.
     *
     * Ha egy mentés elhasal (itt: a név ütközik a templom másik naptárával, egyedi kulcs),
     * a módosítás a modellen marad. Egy `$calendar->save()` a hibával együtt ugyanazt
     * írná vissza, és a hiba nyom nélkül maradna. Az import saját átnevezése már előre
     * megnézi, foglalt-e a név (applyFeedName()), ezért itt a teszt importálója nevez át.
     */
    public function testAHibaAFelbemaradtModositasMellettIsRogzul(): void
    {
        $this->naptar('Szent József templom - Miserend', self::JO_URL);
        $ideiglenes = $this->naptar('Naptár 2', self::ROSSZ_URL);

        $this->futtat(static function (Eloquent\ExternalCalendar $naptar): void {
            if ($naptar->url === self::ROSSZ_URL) {
                $naptar->name = 'Szent József templom - Miserend';
                $naptar->save();
            }
        });

        $ideiglenes->refresh();
        $this->assertSame('Naptár 2', $ideiglenes->name);
        $this->assertStringContainsString('Duplicate entry', (string) $ideiglenes->last_error);
    }

    /**
     * A cron kimenete böngészőben is megnyílik (a /health futtató linkje): a feedből jövő
     * szöveg, a naptár neve és a nyers RRULE, csak escape-elve kerülhet bele.
     */
    public function testACronKimenetebeAFeedSzovegeEscapeelveKerul(): void
    {
        $this->naptar('<img src=x onerror=alert(1)>', self::JO_URL);
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:959-xss@example.test\r\nSUMMARY:Szentmise\r\n"
            . "DTSTART;TZID=Europe/Budapest:20261220T100000\r\nDURATION:PT1H\r\n"
            . "RRULE:FREQ=WEEKLY;BYMONTHDAY=<svg onload=alert(2)>\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $kimenet = $this->futtat(static function (Eloquent\ExternalCalendar $naptar) use ($ics): void {
            ExternalCalendarImporter::replaceFromIcs($ics, (int) $naptar->church_id, (int) $naptar->id);
        });

        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $kimenet);
        $this->assertStringContainsString('&lt;svg onload=alert(2)&gt;', $kimenet);
        $this->assertStringNotContainsString('<img', $kimenet);
        $this->assertStringNotContainsString('<svg', $kimenet);
    }

    /**
     * A feloldhatatlan hoszt DNS-hiba, nem URL-tiltás: a /health a valódi okot mutassa.
     * A feloldott címeket a teszt adja, tehát nincs hálózat és nincs DNS-kérés.
     */
    public function testAFeloldhatatlanHosztDnsHibakentJelenikMeg(): void
    {
        $uzenet = self::letoltesiHiba('https://nincs-ilyen.example.test/calendar/ical/x/' . self::TOKEN . '/basic.ics', []);
        $this->assertSame('Download failed: a(z) nincs-ilyen.example.test nem oldható fel IPv4-címre (DNS)', $uzenet);
        $this->assertStringNotContainsString(self::TOKEN, $uzenet);

        // A feloldott, de nem publikus cím továbbra is tiltott; hoszt nélküli URL-nél nincs DNS-ág.
        $tiltas = 'Download failed: Only public HTTPS iCalendar URLs are allowed.';
        $this->assertSame($tiltas, self::letoltesiHiba('https://belso.example.test/x.ics', ['10.0.0.4']));
        $this->assertSame($tiltas, self::letoltesiHiba('https:///x.ics', []));
    }

    public function testAHealthListajaAHibasEsAzElavultNaptarakat(): void
    {
        // Fix időpont, óraátállítástól távol: a napokban mért kor ne függjön a futás napjától.
        $most = strtotime('2026-12-15 12:00:00');
        $nap = 86400;
        $ido = static fn (int $t): string => date('Y-m-d H:i:s', $t);

        $hibas = $this->naptar('Hibás', 'https://a.example.test/a.ics', [
            'last_import_at' => $ido($most - 3600),
            'last_error' => 'HTTP 404',
            'last_error_at' => $ido($most - 600),
        ]);
        $elavult = $this->naptar('Elavult', 'https://b.example.test/b.ics', ['last_import_at' => $ido($most - 4 * $nap)]);
        $friss = $this->naptar('Friss', 'https://c.example.test/c.ics', ['last_import_at' => $ido($most - $nap)]);
        $this->naptar('Két és fél napos', 'https://g.example.test/g.ics', ['last_import_at' => $ido($most - (int) (2.5 * $nap))]);
        $sohaRegi = $this->naptar('Soha, régi', 'https://d.example.test/d.ics', ['created_at' => $ido($most - 5 * $nap)]);
        $this->naptar('Soha, új', 'https://e.example.test/e.ics', ['created_at' => $ido($most - 3600)]);
        $this->naptar('Kikapcsolt', 'https://f.example.test/f.ics', [
            'active' => 0,
            'last_error' => 'HTTP 500',
            'last_error_at' => $ido($most - 600),
        ]);

        // Napi cron: a 3 napnál régebbi siker elavult, a 2,5 napos még nem (egy-két kimaradt
        // futás belefér, ahogy az elakadt cronoknál). Elöl a hibás.
        $lista = ExternalCalendarImporter::problemCalendars('1 day', $most);

        $this->assertSame(
            [(int) $hibas->id, (int) $sohaRegi->id, (int) $elavult->id],
            array_map('intval', array_column($lista, 'id'))
        );

        $sorok = array_column($lista, null, 'id');
        $this->assertSame('HTTP 404', $sorok[$hibas->id]['last_error']);
        $this->assertNull($sorok[$hibas->id]['stale_reason']);
        $this->assertSame('soha nem volt sikeres importja (5 napja van felvéve)', $sorok[$sohaRegi->id]['stale_reason']);
        $this->assertSame('4 napja nincs sikeres importja', $sorok[$elavult->id]['stale_reason']);
        $this->assertSame(1, (int) $sorok[$elavult->id]['church_id']);
        $this->assertSame(DB::table('templomok')->where('id', 1)->value('nev'), $sorok[$elavult->id]['church_name']);

        // A küszöb a cron gyakoriságából jön: 6 órás cronnál a tegnapi import is elavult.
        $this->assertContains(
            (int) $friss->id,
            array_map('intval', array_column(ExternalCalendarImporter::problemCalendars('6 hours', $most), 'id'))
        );

        // Paraméter nélkül a crons sorából olvassa (élesben kézzel hangolt is lehet). A
        // módosítást a tearDown visszagörgeti.
        $this->assertSame(1, Eloquent\Cron::where('function', 'importAllExternalCalendars')->update(['frequency' => '6 hours']));
        $this->assertContains(
            (int) $friss->id,
            array_map('intval', array_column(ExternalCalendarImporter::problemCalendars(null, $most), 'id'))
        );

        $jelentes = ExternalCalendarImporter::healthReport();
        $this->assertTrue($jelentes['available']);
        $this->assertContains((int) $hibas->id, array_map('intval', array_column($jelentes['calendars'], 'id')));
    }

    public function testAHealthOldalEscapeelveIrjaKiAHibat(): void
    {
        $html = buildTwigEnvironment()->render('_health_external_calendars.twig', [
            'externalCalendarHealth' => ['available' => true, 'calendars' => [[
                'id' => 7,
                'church_id' => 1,
                'church_name' => 'Szent Anna',
                'name' => 'Miserend',
                'last_import_at' => '2026-12-01 03:00:00',
                'last_error' => '<script>alert(1)</script> HTTP 404',
                'last_error_at' => '2026-12-19 03:00:00',
                'stale_reason' => '18 napja nincs sikeres importja',
            ]]],
        ]);

        $this->assertStringContainsString('<a href="/templom/1">Szent Anna</a>', $html);
        $this->assertStringContainsString('Miserend', $html);
        $this->assertStringContainsString('2026-12-01 03:00:00', $html);
        $this->assertStringContainsString('18 napja nincs sikeres importja', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; HTTP 404', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);

        $hiba = buildTwigEnvironment()->render('_health_external_calendars.twig', [
            'externalCalendarHealth' => ['available' => false, 'reason' => "Unknown column 'c.last_error'"],
        ]);
        $this->assertStringContainsString('nem kérdezhető', $hiba);
        $this->assertStringContainsString('Unknown column &#039;c.last_error&#039;', $hiba);

        // A /health sablonja és osztálya be is köti a blokkot.
        $this->assertTrue(property_exists(\Html\Health::class, 'externalCalendarHealth'));
        $this->assertStringContainsString(
            "{% include '_health_external_calendars.twig' %}",
            (string) file_get_contents(PATH . 'templates/health.twig')
        );
    }

    private function naptar(string $nev, string $url, array $mezok = []): Eloquent\ExternalCalendar
    {
        $naptar = Eloquent\ExternalCalendar::create([
            'church_id' => 1,
            'name' => $nev,
            'url' => $url,
            'active' => 1,
        ]);
        if ($mezok !== []) {
            DB::table('external_calendars')->where('id', $naptar->id)->update($mezok);
            $naptar->refresh();
        }

        return $naptar;
    }

    /**
     * A cron importálója hálózat nélkül, az importFromUrl() lépéseivel, a letöltés és az
     * ES-frissítés nélkül. Az elérhető URL-ek a helyi feedet kapják (a `$feednevek` szerinti
     * X-WR-CALNAME-mel), a többi 404-es letöltési hibával hasal el. Az üzenetben
     * szándékosan a TELJES URL áll (ahogy a letöltő a #959 előtt írta): így a teszt a
     * recordFailure() szűrését ellenőrzi, nem a letöltőét.
     *
     * @param array<string,string> $feednevek URL => a feed X-WR-CALNAME-je
     */
    private function importalo(array $elerheto, array $feednevek = []): callable
    {
        $fajl = $this->feedFajl;

        return static function (Eloquent\ExternalCalendar $naptar) use ($elerheto, $feednevek, $fajl): void {
            if (!in_array($naptar->url, $elerheto, true)) {
                throw new RuntimeException('Download failed: HTTP 404: Failed to download from ' . $naptar->url);
            }
            $ics = (string) file_get_contents($fajl);
            if (isset($feednevek[$naptar->url])) {
                $ics = str_replace("VERSION:2.0\r\n", "VERSION:2.0\r\nX-WR-CALNAME:" . $feednevek[$naptar->url] . "\r\n", $ics);
            }
            ExternalCalendarImporter::applyFeedName($naptar, $ics);
            ExternalCalendarImporter::replaceFromIcs($ics, (int) $naptar->church_id, (int) $naptar->id);
        };
    }

    /** A (privát) letöltő hibaüzenete a megadott feloldott címekkel, hálózat nélkül. */
    private static function letoltesiHiba(string $url, array $ips): string
    {
        $letolto = new ReflectionMethod(ExternalCalendarImporter::class, 'downloadIcsFromUrl');
        try {
            $letolto->invoke(null, $url, $ips);
        } catch (Exception $e) {
            return $e->getMessage();
        }
        self::fail('A letöltésnek el kellett volna hasalnia: ' . $url);
    }

    private function futtat(callable $importalo): string
    {
        ob_start();
        try {
            ExternalCalendarImporter::importAllExternalCalendars($importalo);
        } finally {
            $kimenet = (string) ob_get_clean();
        }

        return $kimenet;
    }
}
