<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * A külső naptárban egyenként módosított alkalmak (`RECURRENCE-ID`).
 *
 * Ha a plébánia egy ismétlődő mise egyetlen alkalmát teszi át, a feedben a sorozat
 * változatlan marad, és mellé kerül egy azonos UID-ű esemény, amely a `RECURRENCE-ID`-vel
 * mondja meg, melyik alkalmat váltja ki (RFC 5545 3.8.4.4). Az import ezt nem nézte: a
 * régi és az új időpont is megjelent.
 *
 * A napokat úgy bontom ki, ahogy a misék indexe: `generateMassPeriodInstancesForYears()`,
 * majd `SimpleRRule`.
 */
final class ExternalCalendarMovedOccurrenceTest extends TestCase {

    private const TID = 1;

    /** Szombatonként 16:00, 2027. január 2-tól 30-ig: öt alkalom. */
    private const SOROZAT = [
        'DTSTART;TZID=Europe/Budapest:20270102T160000',
        'RRULE:FREQ=WEEKLY;UNTIL=20270130T225959Z;BYDAY=SA',
        'SUMMARY:Szentmise',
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
            'url' => 'https://calendar.google.com/calendar/ical/attett-alkalom/public/basic.ics',
            'active' => 1,
        ])->id;

        // Az egyszeri miséknél és az át nem vehető szabálynál is keletkezik naplósor.
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'naplo');
        $this->eredetiLog = (string) ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void {
        ini_set('error_log', $this->eredetiLog);
        @unlink($this->logFile);
        DB::rollBack();
        parent::tearDown();
    }

    /** @param string[] $sorok */
    private function esemeny(array $sorok, string $uid = 'szombat'): string {
        return implode("\r\n", ['BEGIN:VEVENT', ...$sorok, "UID:$uid@example.test", 'DURATION:PT1H', 'END:VEVENT']) . "\r\n";
    }

    /** @return string[] 2027 alkalmai az import után, 'HH-NN óó:pp cím' alakban, időrendben */
    private function alkalmak(string ...$esemenyek): array {
        ob_start();
        try {
            \ExternalCalendarImporter::replaceFromIcs(
                "BEGIN:VCALENDAR\r\n" . implode('', $esemenyek) . "END:VCALENDAR\r\n", self::TID, $this->naptarId);
        } finally {
            ob_end_clean();
        }

        $misek = \Eloquent\CalMass::where('external_calendar_id', $this->naptarId)->get()->all();
        $ki = [];
        foreach (\Eloquent\CalMass::generateMassPeriodInstancesForYears($misek, [], [2027]) as $resz) {
            foreach ((new \SimpleRRule($resz['rrule']))->getOccurrences() as $alkalom) {
                $ki[] = $alkalom->format('m-d H:i') . ' ' . $resz['title'];
            }
        }
        sort($ki);

        return $ki;
    }

    public function testAzAttettAlkalomCsakAzUjIdopontbanJelenikMeg(): void {
        self::assertSame(
            ['01-02 16:00 Szentmise', '01-09 18:00 Szentmise', '01-17 09:30 Szentmise', '01-23 16:00 Szentmise', '01-30 16:00 Szentmise'],
            $this->alkalmak(
                $this->esemeny(self::SOROZAT),
                // Ugyanaznap később, illetve másik napra.
                $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270109T180000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270109T160000', 'SUMMARY:Szentmise']),
                $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270117T093000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270116T160000', 'SUMMARY:Szentmise'])
            )
        );
    }

    /** A Google a módosított alkalmat gyakran a sorozat ELÉ írja. */
    public function testASorozatElottAlloModositasIsSzamit(): void {
        self::assertSame(
            ['01-02 16:00 Szentmise', '01-09 18:00 Szentmise', '01-16 16:00 Szentmise', '01-23 16:00 Szentmise', '01-30 16:00 Szentmise'],
            $this->alkalmak(
                $this->esemeny(['DTSTART:20270109T170000Z', 'RECURRENCE-ID;TZID=Europe/Budapest:20270109T160000', 'SUMMARY:Szentmise']),
                $this->esemeny(self::SOROZAT)
            )
        );
    }

    /** Csak a címe változott: egyszer jelenik meg, az új címmel. */
    public function testAzIdopontjabanMaradoAlkalomEgyszerJelenikMeg(): void {
        self::assertSame(
            ['01-02 16:00 Szentmise', '01-09 16:00 Igeliturgia', '01-16 16:00 Szentmise', '01-23 16:00 Szentmise', '01-30 16:00 Szentmise'],
            $this->alkalmak(
                $this->esemeny(self::SOROZAT),
                $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270109T160000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270109T160000', 'SUMMARY:Igeliturgia'])
            )
        );
    }

    /** Az elmaradást a STATUS vagy az átírt cím jelzi; a sorozat alkalma egyiknél sem maradhat ott. */
    public function testALemondottAlkalomNemJelenikMeg(): void {
        self::assertSame(
            ['01-02 16:00 Szentmise', '01-23 16:00 Szentmise', '01-30 16:00 Szentmise'],
            $this->alkalmak(
                $this->esemeny(self::SOROZAT),
                $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270109T160000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270109T160000', 'STATUS:CANCELLED', 'SUMMARY:Szentmise']),
                $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270116T160000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270116T160000', 'SUMMARY:Szentmise ELMARAD'])
            )
        );
    }

    /**
     * A kiváltott alkalom napja a mi időnk szerint értendő, bármilyen alakban jön.
     * Az éjfél utáni mise UTC-ben még az előző napon van.
     *
     * @dataProvider recurrenceIdAlakok
     */
    public function testARecurrenceIdMindenAlakjaAHelyiNapotVesziKi(string $kezdes, string $recurrenceId, string $varhato): void {
        self::assertSame(
            ["01-02 $varhato Szentmise", '01-10 11:00 Szentmise', "01-16 $varhato Szentmise"],
            $this->alkalmak(
                $this->esemeny([$kezdes, 'RRULE:FREQ=WEEKLY;COUNT=3;BYDAY=SA', 'SUMMARY:Szentmise']),
                $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270110T110000', $recurrenceId, 'SUMMARY:Szentmise'])
            )
        );
    }

    public static function recurrenceIdAlakok(): array {
        $este = 'DTSTART;TZID=Europe/Budapest:20270102T160000';
        $ejfelUtan = 'DTSTART;TZID=Europe/Budapest:20270102T003000';

        return [
            'azonos eltolású másik zóna' => [$este, 'RECURRENCE-ID;TZID=Africa/Ceuta:20270109T160000', '16:00'],
            'UTC' => [$este, 'RECURRENCE-ID:20270109T150000Z', '16:00'],
            'UTC, az előző napon' => [$ejfelUtan, 'RECURRENCE-ID:20270108T233000Z', '00:30'],
            'másik zóna, az előző napon' => [$ejfelUtan, 'RECURRENCE-ID;TZID=America/New_York:20270108T183000', '00:30'],
            'zóna nélkül' => [$este, 'RECURRENCE-ID:20270109T160000', '16:00'],
            'csak dátum' => [$este, 'RECURRENCE-ID;VALUE=DATE:20270109', '16:00'],
            'egész napos sorozat' => ['DTSTART;VALUE=DATE:20270102', 'RECURRENCE-ID;VALUE=DATE:20270109', '00:00'],
        ];
    }

    /** Csak az azonos UID-ű sorozat alkalma esik ki, a másik aznapi mise marad. */
    public function testAMasikSorozatAznapiAlkalmaMarad(): void {
        $alkalmak = $this->alkalmak(
            $this->esemeny(self::SOROZAT),
            $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270102T080000', 'RRULE:FREQ=WEEKLY;COUNT=3;BYDAY=SA', 'SUMMARY:Reggeli mise'], 'reggel'),
            $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270109T180000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270109T160000', 'SUMMARY:Szentmise'])
        );

        self::assertContains('01-09 08:00 Reggeli mise', $alkalmak);
        self::assertContains('01-09 18:00 Szentmise', $alkalmak);
        self::assertNotContains('01-09 16:00 Szentmise', $alkalmak);
        self::assertCount(8, $alkalmak);
    }

    /**
     * Az át nem vehető szabályból csak az első alkalom kerül be (#990). Ha a plébánia
     * épp azt tette át, a régi időpont akkor sem maradhat ott.
     */
    public function testAzAtNemVehetoSorozatKivaltottElsoAlkalmaSemMarad(): void {
        self::assertSame(['01-24 11:30 Szentmise'], $this->alkalmak(
            $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270124T100000', 'RRULE:FREQ=MONTHLY;BYDAY=-2SU', 'SUMMARY:Szentmise']),
            $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270124T113000', 'RECURRENCE-ID;TZID=Europe/Budapest:20270124T100000', 'SUMMARY:Szentmise'])
        ));
    }

    /** Egy olvashatatlan RECURRENCE-ID miatt nem állhat le a naptár importja. */
    public function testAzOlvashatatlanRecurrenceIdNemBuktatjaElAzImportot(): void {
        self::assertCount(6, $this->alkalmak(
            $this->esemeny(self::SOROZAT),
            $this->esemeny(['DTSTART;TZID=Europe/Budapest:20270109T180000', 'RECURRENCE-ID:ismeretlen', 'SUMMARY:Szentmise'])
        ));
    }
}
