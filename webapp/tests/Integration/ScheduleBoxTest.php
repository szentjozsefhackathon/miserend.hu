<?php

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A templomoldal miserend-dobozának adatai (`ScheduleBox`), rögzített „ma" dátummal.
 * Tranzakcióban fut, tearDown-ban rollback.
 */
final class ScheduleBoxTest extends TestCase {

    /** Szeged, Havas Boldogasszony: sok mise, ünnepi rend, megjegyzések. */
    private const SZEGED = 1155;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();
        \Eloquent\CalMass::forgetPeriodCache();
        Carbon::setTestNow(Carbon::parse('2026-12-21 12:00:00', 'Europe/Budapest'));
    }

    protected function tearDown(): void {
        Carbon::setTestNow();
        DB::rollBack();
        \Eloquent\CalMass::forgetPeriodCache();
        parent::tearDown();
    }

    private function adat(int $tid): array {
        $church = \Eloquent\Church::find($tid);
        $ma = Carbon::now()->startOfDay();
        return \ScheduleBox::data($church, $ma, \ScheduleBox::calendar($church, $ma));
    }

    /** Egy nap alkalmai, ahogy a böngésző is kiolvassa őket. */
    private function nap(array $adat, string $datum): array {
        $napok = explode('.', $adat['napok']);
        $nap = $napok[(int) round(Carbon::parse($adat['elso'])->diffInDays(Carbon::parse($datum)))];
        return $nap === '' ? [] : array_map(static fn($i) => $adat['alkalmak'][(int) $i], explode(',', $nap));
    }

    private function egyszeriMise(array $mezok): array {
        DB::table('cal_masses')->where('church_id', 1)->delete();
        DB::table('cal_masses')->insert($mezok + [
            'church_id' => 1,
            'title' => 'Szentmise',
            'types' => '[]',
            'rite' => 'ROMAN_CATHOLIC',
            'lang' => 'hu',
            'comment' => '',
            'start_date' => '2026-12-22T10:00:00',
            'rrule' => '{"freq":"daily","count":1,"dtstart":"2026-12-22T10:00:00"}',
        ]);
        return $this->nap($this->adat(1), '2026-12-22')[0];
    }

    public function testKetTeljesEvMindenNapjaBenneVan(): void {
        $adat = $this->adat(self::SZEGED);

        self::assertSame(['2026-12-21', '2026-01-01', '2027-12-31'], [$adat['ma'], $adat['elso'], $adat['utolso']]);
        self::assertCount(730, explode('.', $adat['napok']));
        self::assertNotEmpty($this->nap($adat, '2026-01-01'));
        self::assertNotEmpty($this->nap($adat, '2027-12-31'));
    }

    /** A doboz és a szerver listája (ez megy a keresőknek is) ugyanazt mondja. */
    public function testAzElsoHetUgyanazMintAListaban(): void {
        foreach ([self::SZEGED, 1, 213, 246, 1192, 2413] as $tid) {
            $church = \Eloquent\Church::find($tid);
            $ma = Carbon::now()->startOfDay();
            $adat = $this->adat($tid);
            $kulon = \WeekSchedule::churchPageList($church, $ma);

            self::assertSame($kulon, \WeekSchedule::churchPageList($church, $ma, \ScheduleBox::calendar($church, $ma)), (string) $tid);
            foreach ($kulon['napok'] as $nap) {
                self::assertSame(
                    array_map(static fn($a) => [$a['ismeretlen'] ? '' : $a['ido'], $a['cim'], $a['megjegyzes']], $nap['alkalmak']),
                    array_map(static fn($a) => [$a['ido'] ?? '', $a['cim'], $a['megjegyzes'] ?? ''], $this->nap($adat, $nap['datum'])),
                    $tid . ' ' . $nap['datum']
                );
            }
        }
    }

    public function testEgyAlkalomMindenReszlete(): void {
        $alkalom = $this->egyszeriMise([
            'title' => 'MASS_TITLE.ADORATION',
            'types' => '["FAMILY","GUITAR"]',
            'rite' => 'GREEK_CATHOLIC',
            'lang' => 'hu,de',
            'comment' => 'a kápolnában<br />csendes',
            'duration' => '{"hours":1,"minutes":30}',
            'location_lat' => 46.18, 'location_lon' => 20.03, 'location_name' => 'Röszkei puszta, kereszt',
        ]);

        self::assertSame([
            'ido' => '10:00',
            'cim' => 'Szentségimádás',
            'fajta' => 'imadas',
            'jelek' => [['family', 'családos/mocorgós'], ['guitar', 'gitáros']],
            'nyelv' => 'magyar-német nyelven',
            'zaszlo' => 'de',
            'ritus' => 'Görögkatolikus',
            'megjegyzes' => 'a kápolnában csendes',
            'hely' => 'Röszkei puszta, kereszt',
            'terkep' => 'https://www.openstreetmap.org/?mlat=46.18&mlon=20.03#map=16/46.18/20.03',
            'alkalmi' => 1,
            'ismetles' => 'Egyszeri alkalom',
            'hossz' => '1 óra 30 perc',
        ], $alkalom);
    }

    public function testAzUresAdatokKimaradnak(): void {
        self::assertSame(
            ['ido' => '10:00', 'cim' => 'Szentmise', 'fajta' => 'mise', 'alkalmi' => 1, 'ismetles' => 'Egyszeri alkalom'],
            $this->egyszeriMise(['duration' => null])
        );
    }

    /** 1192: a heti 0:00 azt jelenti, hogy az időpont nem ismert. */
    public function testIsmeretlenIdopontnalNincsIdo(): void {
        $alkalom = $this->nap($this->adat(1192), '2026-12-22')[0];

        self::assertArrayNotHasKey('ido', $alkalom);
        self::assertSame('délután', $alkalom['megjegyzes']);
    }

    /** 2413: január 1-jén a heti és az ünnepi rend is ad 18:00-s misét; a nap ettől még ünnepi. */
    public function testAzonosAlkalomEgyszerVanEsAzUnnepiMaradMeg(): void {
        $este = array_values(array_filter($this->nap($this->adat(2413), '2027-01-01'), static fn($a) => $a['ido'] === '18:00'));

        self::assertCount(1, $este);
        self::assertSame(1, $este[0]['alkalmi']);
    }

    public static function ismetlesek(): array {
        return [
            'minden nap' => ['Egész évben', ['freq' => 'weekly', 'byweekday' => ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU']], 'Egész évben, minden nap'],
            'egymás utáni napok' => ['Advent', ['freq' => 'weekly', 'byweekday' => ['FR', 'MO', 'TU', 'TH', 'WE']], 'Advent, hétfőtől péntekig minden nap'],
            'két nap' => ['Nyár', ['freq' => 'weekly', 'byweekday' => ['TU', 'FR']], 'Nyár, minden kedden és pénteken'],
            'három külön nap' => ['Nyár', ['freq' => 'weekly', 'byweekday' => ['MO', 'WE', 'FR']], 'Nyár, minden hétfőn, szerdán és pénteken'],
            'kéthetente' => [null, ['freq' => 'weekly', 'byweekday' => ['SU'], 'interval' => 2], 'Kéthetente vasárnap'],
            'háromhetente' => [null, ['freq' => 'weekly', 'byweekday' => ['SU'], 'interval' => 3], ''],
            'páratlan heteken' => ['Egész évben', ['freq' => 'weekly', 'byweekday' => ['SU'], 'byweekno' => range(1, 53, 2)], 'Egész évben, páratlan heteken vasárnap'],
            'páros heteken' => ['Nyár', ['freq' => 'weekly', 'byweekday' => ['TU', 'FR'], 'byweekno' => range(2, 52, 2)], 'Nyár, páros heteken kedden és pénteken'],
            'néhány héten' => ['Nyár', ['freq' => 'weekly', 'byweekday' => ['SU'], 'byweekno' => [27, 28]], ''],
            'negyedévente' => ['Egész évben', ['freq' => 'monthly', 'byweekday' => ['SU'], 'bysetpos' => 1, 'interval' => 3], ''],
            'első péntek' => ['Egész évben', ['freq' => 'monthly', 'byweekday' => ['FR'], 'bysetpos' => 1], 'Egész évben, minden hónap első péntekén'],
            'utolsó szombat' => ['Egész évben', ['freq' => 'monthly', 'byweekday' => ['SA'], 'bysetpos' => -1], 'Egész évben, minden hónap utolsó szombatján'],
            'karácsony' => ['Karácsony', ['freq' => 'monthly', 'bymonth' => 12, 'bymonthday' => [24]], 'Minden évben, szenteste'],
            'nagyszerda' => ['Szent Három nap', ['freq' => 'weekly', 'byweekday' => ['WE']], 'Szent Három nap, minden szerdán'],
            'húsvét' => ['Szent Három nap', ['freq' => 'weekly', 'byweekday' => ['SA']], 'Minden évben, a húsvéti vigílián'],
            'ünnep' => ['Vízkereszt', ['freq' => 'yearly', 'count' => 1], 'Vízkereszt, minden évben'],
            'évente, egész évben' => ['Egész évben', ['freq' => 'yearly', 'count' => 1], 'Minden évben'],
            'időszak nélküli évforduló' => [null, ['freq' => 'yearly', 'bymonth' => [8], 'bymonthday' => [20]], 'Minden évben, augusztus 20.'],
            'egyszeri' => [null, ['freq' => 'daily', 'count' => 1], 'Egyszeri alkalom'],
            'szabály nélkül' => [null, null, 'Egyszeri alkalom'],
        ];
    }

    #[DataProvider('ismetlesek')]
    public function testAzIsmetlodesOlvashatoMondat(?string $idoszak, ?array $szabaly, string $vart): void {
        $mise = new \Eloquent\CalMass();
        $mise->rrule = $szabaly;
        if ($idoszak !== null) {
            $mise->setRelation('period', \Eloquent\CalPeriod::where('name', $idoszak)->firstOrFail());
        }

        self::assertSame($vart, \ScheduleBox::recurrence($mise));
    }

    /** Az importált sorozatnak nincs időszaka: a jövő év is benne van, a lemondott nap nincs. */
    public function testAzImportaltSorozatMindketEvbenBenneVan(): void {
        $this->egyszeriMise([]);
        DB::table('cal_masses')->where('church_id', 1)->delete();
        DB::table('cal_masses')->insert([
            'church_id' => 1, 'title' => 'Szentmise', 'types' => '[]', 'rite' => 'ROMAN_CATHOLIC', 'lang' => 'hu', 'comment' => '',
            'start_date' => '2026-01-04T10:00:00', 'exdate' => json_encode(['2026-01-18']),
            'rrule' => json_encode(['freq' => 'weekly', 'interval' => 2, 'byweekday' => ['SU'], 'dtstart' => '2026-01-04T10:00:00']),
        ]);

        $napok = array_keys(\ScheduleBox::calendar(\Eloquent\Church::find(1), Carbon::parse('2026-12-24')));
        self::assertSame(['2026-01-04', '2026-02-01'], array_slice($napok, 0, 2));
        self::assertSame('2027-12-19', end($napok));
        self::assertCount(51, $napok);
    }

    /** A jövő év fájlja sokáig nincs meg a forrásnál: ezt nem kérdezhetjük meg minden megnyitáskor. */
    public function testAzUnnepekForrasatNemKerdeziMindenMegnyitas(): void {
        $forras = new class extends \ExternalApi\NapilelkibatyuApi {
            public int $keresek = 0;
            public array $napok = [];
            function getLiturgicalDaysInRange($from, $until) {
                $this->keresek++;
                return $this->napok;
            }
        };
        $fajl = PATH . 'fajlok/tmp/unnepnevek_2099.json';
        try {
            self::assertSame([], \ScheduleBox::feastsOfYear(2099, $forras));
            self::assertSame([], \ScheduleBox::feastsOfYear(2099, $forras));
            self::assertSame(1, $forras->keresek, 'az üres eredmény is megmarad');

            touch($fajl, strtotime('-2 hours'));
            $forras->napok = ['2099-12-25' => ['level' => 1, 'name' => 'karácsony – Ünnepi mise'], '2099-12-28' => ['level' => 9, 'name' => 'köznap']];
            self::assertSame(['2099-12-25' => 'Karácsony'], \ScheduleBox::feastsOfYear(2099, $forras), 'egy óra múlva újra próbálja');

            touch($fajl, strtotime('-2 weeks'));
            $forras->napok = [];
            self::assertSame(['2099-12-25' => 'Karácsony'], \ScheduleBox::feastsOfYear(2099, $forras), 'ha a forrás nem elérhető, a régi marad');
        } finally {
            @unlink($fajl);
        }
    }
}
