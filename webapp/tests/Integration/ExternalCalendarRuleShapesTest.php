<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #ISSUE: a külső naptár szabálya a szerveren ugyanazokra a napokra essen, mint a
 * weboldal naptárában és az eredeti naptárban.
 *
 * A teszt-feedek (`fixtures/naptar-import/`) a gyakori alakokat hordozzák, egyszer a
 * Google Naptár írásmódjával (sorszám a BYDAY-ben), egyszer az Outlookéval (BYSETPOS).
 * A várt napok az eredeti RRULE RFC 5545 szerinti kibontásai, a naptár rrule.js-ével
 * (2.8.1) számolva. Ugyanez az rrule.js a tárolt szabályokból is ezeket adja.
 *
 * A szerver oldalát úgy bontom ki, ahogy a misék indexe (`ElasticsearchApi::updateMasses`):
 * `CalMass::generateMassPeriodInstancesForYears()`, majd `SimpleRRule`.
 */
final class ExternalCalendarRuleShapesTest extends TestCase {

    private const TID = 1;
    private const FIXTURAK = __DIR__ . '/fixtures/naptar-import/';

    /** @var array<string, array<int, string>> cím → év → 'HH-NN óó:pp' napok */
    private const VARHATO = [
        'Első pénteki és első szombati szentmise' => [
            2027 => '01-01 18:00, 01-02 18:00, 02-05 18:00, 02-06 18:00, 03-05 18:00, 03-06 18:00, 04-02 18:00, 04-03 18:00, 05-01 18:00, 05-07 18:00, 06-04 18:00, 06-05 18:00, 07-02 18:00, 07-03 18:00, 08-06 18:00, 08-07 18:00, 09-03 18:00, 09-04 18:00, 10-01 18:00, 10-02 18:00, 11-05 18:00, 11-06 18:00, 12-03 18:00, 12-04 18:00',
            2028 => '01-01 18:00, 01-07 18:00, 02-04 18:00, 02-05 18:00, 03-03 18:00, 03-04 18:00, 04-01 18:00, 04-07 18:00, 05-05 18:00, 05-06 18:00, 06-02 18:00, 06-03 18:00, 07-01 18:00, 07-07 18:00, 08-04 18:00, 08-05 18:00, 09-01 18:00, 09-02 18:00, 10-06 18:00, 10-07 18:00, 11-03 18:00, 11-04 18:00, 12-01 18:00, 12-02 18:00',
        ],
        'Templomszentelés évfordulója' => [
            2027 => '10-31 10:00',
            2028 => '10-29 10:00',
        ],
        'Elsővasárnapi szentmise' => [
            2027 => '01-03 08:30, 02-07 08:30, 03-07 08:30, 04-04 08:30, 05-02 08:30, 06-06 08:30, 07-04 08:30, 08-01 08:30, 09-05 08:30, 10-03 08:30, 11-07 08:30, 12-05 08:30',
            2028 => '01-02 08:30, 02-06 08:30, 03-05 08:30, 04-02 08:30, 05-07 08:30, 06-04 08:30, 07-02 08:30, 08-06 08:30, 09-03 08:30, 10-01 08:30, 11-05 08:30, 12-03 08:30',
        ],
        'Szentségimádás a hónap 2. és 4. csütörtökén' => [
            2027 => '01-14 17:00, 01-28 17:00, 02-11 17:00, 02-25 17:00, 03-11 17:00, 03-25 17:00, 04-08 17:00, 04-22 17:00, 05-13 17:00, 05-27 17:00, 06-10 17:00, 06-24 17:00, 07-08 17:00, 07-22 17:00, 08-12 17:00, 08-26 17:00, 09-09 17:00, 09-23 17:00, 10-14 17:00, 10-28 17:00, 11-11 17:00, 11-25 17:00, 12-09 17:00, 12-23 17:00',
            2028 => '01-13 17:00, 01-27 17:00, 02-10 17:00, 02-24 17:00, 03-09 17:00, 03-23 17:00, 04-13 17:00, 04-27 17:00, 05-11 17:00, 05-25 17:00, 06-08 17:00, 06-22 17:00, 07-13 17:00, 07-27 17:00, 08-10 17:00, 08-24 17:00, 09-14 17:00, 09-28 17:00, 10-12 17:00, 10-26 17:00, 11-09 17:00, 11-23 17:00, 12-14 17:00, 12-28 17:00',
        ],
        // 2019-es kezdés: a szerver éves ága csak 2019–2021-et bontotta ki.
        'Szent István-napi búcsú' => [
            2027 => '08-20 10:00',
            2028 => '08-20 10:00',
        ],
    ];

    private int $naptarId;
    private string $logFile;
    private string $eredetiLog;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();

        $this->naptarId = (int) \Eloquent\ExternalCalendar::create([
            'church_id' => self::TID,
            'name' => 'Naptár 1',
            'url' => 'https://calendar.google.com/calendar/ical/szabaly-alakok/public/basic.ics',
            'active' => 1,
        ])->id;

        $this->logFile = sys_get_temp_dir() . '/miserend-naptar-szabaly-alakok.log';
        @unlink($this->logFile);
        $this->eredetiLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void {
        ini_set('error_log', $this->eredetiLog);
        @unlink($this->logFile);
        DB::rollBack();
        parent::tearDown();
    }

    /** @return string az import kimenete (a cron ezt írja ki) */
    private function importal(string $fajl): string {
        ob_start();
        try {
            \ExternalCalendarImporter::replaceFromIcs(file_get_contents(self::FIXTURAK . $fajl), self::TID, $this->naptarId);
        } finally {
            $kimenet = (string) ob_get_clean();
        }

        return $kimenet;
    }

    /** @return \Eloquent\CalMass[] */
    private function misek(string $cim): array {
        return \Eloquent\CalMass::where('external_calendar_id', $this->naptarId)
            ->where('title', $cim)->orderBy('id')->get()->all();
    }

    /**
     * A misék napjai egy évben, a szerver szerint, időrendben.
     *
     * Évenként másolattal: a generálás a misére visszaírja a feldolgozott év záródátumát,
     * és ugyanazzal a példánnyal a következő évet már kihagyná.
     */
    private function szerverNapjai(array $misek, int $ev): string {
        $napok = [];
        foreach ($misek as $mise) {
            foreach (\Eloquent\CalMass::generateMassPeriodInstancesForYears([clone $mise], [], [$ev]) as $sor) {
                foreach ((new \SimpleRRule($sor['rrule']))->getOccurrences() as $alkalom) {
                    if ((int) $alkalom->year === $ev) {
                        $napok[] = $alkalom->format('m-d H:i');
                    }
                }
            }
        }
        sort($napok);

        return implode(', ', $napok);
    }

    public function testASorszamosNapokASzerverenIsAzEredetiNaptarNapjairaEsnek(): void {
        $kimenet = $this->importal('sorszamos-napok.ics');

        self::assertStringNotContainsString('⚠', $kimenet, 'Egyik szabályt sem utasíthatja el.');
        // Az első péntek és az első szombat, illetve a 2. és a 4. csütörtök két mise.
        self::assertCount(2, $this->misek('Első pénteki és első szombati szentmise'));
        self::assertCount(2, $this->misek('Szentségimádás a hónap 2. és 4. csütörtökén'));
        self::assertCount(1, $this->misek('Templomszentelés évfordulója'));

        foreach (self::VARHATO as $cim => $evek) {
            foreach ($evek as $ev => $napok) {
                self::assertSame($napok, $this->szerverNapjai($this->misek($cim), $ev), "$cim, $ev");
            }
        }
    }

    /** Az Outlook a sorszámot a BYSETPOS-ba írja. Ugyanaz a jelentés, ugyanaz a tárolt szabály. */
    public function testAzOutlookAlakUgyanazokatASzabalyokatAdja(): void {
        $cimek = ['Templomszentelés évfordulója', 'Elsővasárnapi szentmise', 'Szentségimádás a hónap 2. és 4. csütörtökén'];
        $szabalyok = static fn(array $misek): array => array_map(static fn($m) => $m->rrule, $misek);

        $this->importal('sorszamos-napok.ics');
        $google = [];
        foreach ($cimek as $cim) {
            $google[$cim] = $szabalyok($this->misek($cim));
        }

        $kimenet = $this->importal('bysetpos.ics');

        self::assertStringNotContainsString('⚠', $kimenet);
        foreach ($cimek as $cim) {
            self::assertSame($google[$cim], $szabalyok($this->misek($cim)), $cim);
            self::assertSame(self::VARHATO[$cim][2027], $this->szerverNapjai($this->misek($cim), 2027), $cim);
        }
    }

    /**
     * Amire nincs pontos, mindkét oldalon egyformán kibontott megfelelő, az az első
     * alkalmával kerül be, és ezt a kimenet és a szerver-napló is megmondja.
     */
    public function testAmiNemVehetoAtAzElsoAlkalmavalKerulBeEsNaplozom(): void {
        $kimenet = $this->importal('nem-atveheto.ics');
        $naplo = (string) @file_get_contents($this->logFile);

        $esetek = [
            'Szentmise a hónap utolsó hétköznapján' => ['2027-01-29T18:00:00', 'FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1'],
            'Szentmise a hónap utolsó előtti vasárnapján' => ['2027-01-24T10:00:00', 'FREQ=MONTHLY;BYDAY=-2SU'],
            'Nyári vasárnapi szentmise' => ['2027-06-06T08:00:00', 'FREQ=WEEKLY;BYMONTH=6,7,8;BYDAY=SU'],
        ];
        foreach ($esetek as $cim => [$kezdes, $rrule]) {
            $misek = $this->misek($cim);
            self::assertCount(1, $misek, $cim);
            self::assertNull($misek[0]->rrule, $cim);
            self::assertSame($kezdes, $misek[0]->start_date, $cim);
            self::assertSame(substr($kezdes, 5, 5) . ' ' . substr($kezdes, 11, 5), $this->szerverNapjai($misek, 2027), $cim);

            self::assertStringContainsString(htmlspecialchars("„{$cim}”: az ismétlődést nem veszem át"), $kimenet, $cim);
            self::assertStringContainsString('[miserend] ExternalCalendarImporter: templom #' . self::TID . ", „{$cim}”", $naplo, $cim);
            self::assertStringContainsString('RRULE:' . $rrule, $naplo, $cim);
        }
    }
}
