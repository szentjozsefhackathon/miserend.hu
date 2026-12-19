<?php

use Html\Ajax\Calendar\Http\ChangeRequest;
use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * #ISSUE: az egyszeri alkalomnak nincs időszaka.
 *
 * A szerkesztő az „Egyszeri alkalom" választásakor törli és elrejti az időszakot, a
 * mentés viszont csak a beküldött mezőket írta felül, és ilyenkor se `periodId`, se
 * `experiod` nem ment. Az ismétlődőből egyszerire átírt mise (a fejlesztői adatban a
 * 98098) így megtartotta a régi időszakát és kizárásait: a naptár és a szerver is az
 * időszak-példányok első napjára tette, a saját napján sehol nem jelent meg. A javaslat
 * elfogadása ugyanígy járt.
 *
 * A mentést és az elfogadást az osztályon át hívom, nem HTTP-n: a HTTP-s teszt a futó
 * példány kódját érné el. Tranzakcióban fut, tearDown-ban rollback.
 */
final class OneOffMassPeriodTest extends TestCase {

    private const MIGRACIO = '/docker/mysql/migrations/ISSUE-egyszeri-alkalom-idoszak.sql';
    private const NAP = '2026-02-22T07:00:00';

    private int $templom;
    private int $teli;
    private int $osz;
    private $elozoUser;

    protected function setUp(): void {
        parent::setUp();

        // Nem nyilvános templom: az elfogadás menti a templomot is, a nyilvánosét pedig
        // ilyenkor újraindexelné (ES, kozossegek.hu). Ennél csak egy üres törlés megy ki.
        $templom = DB::table('templomok')->where('ok', '<>', 'i')->whereNull('deleted_at')->orderBy('id')->value('id');
        if ($templom === null) {
            self::markTestSkipped('nincs nem nyilvános templom az adatbázisban');
        }
        $this->templom = (int) $templom;

        DB::beginTransaction();

        global $user;
        $this->elozoUser = $user ?? null;
        $user = new \User(DB::table('user')->where('jogok', 'LIKE', '%miserend%')->value('uid'));

        // A 98098 környezete: Téli időszámítás, a kizárás az Ősz.
        $this->teli = $this->idoszak('TESZT Téli időszámítás', 4, [['2025-10-26', '2026-03-29'], ['2026-10-25', '2027-03-28']]);
        $this->osz = $this->idoszak('TESZT Ősz', 6, [['2025-08-31', '2025-11-29'], ['2026-08-31', '2026-11-29']]);
        \Eloquent\CalMass::forgetPeriodCache();
    }

    protected function tearDown(): void {
        if (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
            global $user;
            $user = $this->elozoUser;
        }
        \Eloquent\CalMass::forgetPeriodCache();
        parent::tearDown();
    }

    /* --- a szerkesztő mentése (Masses::save) --- */

    /** A hiba magja: ismétlődőből egyszerire írva a régi időszak és a kizárások maradtak. */
    public function testAzEgyszerireAtirtMiseElvesztiAzIdoszakatEsAKizarasait(): void {
        $id = $this->sor($this->teli, $this->heti(), '2025-10-26T07:00:00', [
            'experiod' => json_encode([$this->osz]),
            'manual_experiod' => json_encode([$this->osz]),
        ]);

        $this->mentes([$this->egyszeri($id)]);

        $sor = DB::table('cal_masses')->where('id', $id)->first();
        self::assertNull($sor->period_id);
        self::assertNull($sor->experiod);
        self::assertNull($sor->manual_experiod);
        self::assertSame(self::NAP, $sor->start_date);
        self::assertSame(['2026-02-22 07:00'], $this->alkalmak($id), 'egyszer, a saját napján');
    }

    /** A javítás előtti szerkesztő újramentéskor a régi időszakot vissza is küldte. */
    public function testAzIdoszakotKuldoEgyszeriAlkalomIsIdoszakNelkulMentodik(): void {
        $id = $this->sor($this->teli, $this->egyszeriSzabaly(), self::NAP, ['experiod' => json_encode([$this->osz])]);

        $this->mentes([$this->egyszeri($id) + ['periodId' => $this->teli]]);

        $sor = DB::table('cal_masses')->where('id', $id)->first();
        self::assertNull($sor->period_id);
        self::assertNull($sor->experiod);
        self::assertSame(['2026-02-22 07:00'], $this->alkalmak($id));
    }

    /** Új egyszeri alkalom sem kaphat időszakot, és a szabály nélküli (egyszerű felvitel) sem. */
    public function testUjEgyszeriAlkalomIdoszakNelkulJonLetre(): void {
        $this->mentes([
            ['id' => -1, 'periodId' => $this->teli, 'experiod' => [$this->osz]] + $this->egyszeri(0, 'TESZT új egyszeri'),
            ['id' => -2, 'periodId' => $this->teli, 'churchId' => $this->templom, 'title' => 'TESZT szabály nélkül',
             'rite' => 'ROMAN_CATHOLIC', 'startDate' => self::NAP, 'lang' => 'hu'],
        ]);

        foreach (['TESZT új egyszeri', 'TESZT szabály nélkül'] as $cim) {
            $sor = DB::table('cal_masses')->where('title', $cim)->first();
            self::assertNotNull($sor, $cim);
            self::assertNull($sor->period_id, $cim);
            self::assertNull($sor->experiod, $cim);
        }
    }

    /** Részleges mentésnél (nincs benne szabály) a tárolt szabály dönt. */
    public function testReszlegesMentesnelATaroltSzabalyDont(): void {
        $id = $this->sor($this->teli, $this->egyszeriSzabaly(), self::NAP, ['experiod' => json_encode([$this->osz])]);

        $this->mentes([['id' => $id, 'title' => 'TESZT átnevezve']]);

        $sor = DB::table('cal_masses')->where('id', $id)->first();
        self::assertSame('TESZT átnevezve', $sor->title);
        self::assertNull($sor->period_id);
        self::assertNull($sor->experiod);
    }

    /** Az ismétlődő és az évente egyszeri (`yearly`, `count: 1`) mise időszakhoz kötött. */
    public function testAzIsmetlodoEsAzEventeEgyszeriMiseMegtartjaAzIdoszakat(): void {
        $heti = $this->sor($this->teli, $this->heti(), '2025-10-26T08:00:00', ['experiod' => json_encode([$this->osz])]);
        $eves = $this->sor($this->teli, ['freq' => 'yearly', 'count' => 1, 'dtstart' => '2025-10-26T09:00:00'], '2025-10-26T09:00:00');

        $this->mentes([
            ['id' => $heti, 'periodId' => $this->teli, 'rrule' => $this->heti(), 'title' => 'TESZT heti'],
            ['id' => $eves, 'periodId' => $this->teli, 'title' => 'TESZT éves'],
        ]);

        self::assertSame($this->teli, (int) DB::table('cal_masses')->where('id', $heti)->value('period_id'));
        self::assertSame([$this->osz], json_decode((string) DB::table('cal_masses')->where('id', $heti)->value('experiod'), true));
        self::assertSame($this->teli, (int) DB::table('cal_masses')->where('id', $eves)->value('period_id'));
    }

    /* --- a javaslat elfogadása --- */

    /**
     * A javaslat a változott mezőket hordozza: a szerkesztő diffjéből a hiányzó
     * `periodId` és `experiod` kiesik (undefined), tehát az elfogadás sem nullázta őket.
     */
    public function testAzElfogadottJavaslatIsIdoszakNelkulIrja(): void {
        $atirt = $this->sor($this->teli, $this->heti(), '2025-10-26T07:00:00', ['experiod' => json_encode([$this->osz])]);

        $csomag = $this->csomag([
            ['mass_id' => $atirt, 'mass_state' => 'MODIFIED',
             'changes' => ['startDate' => self::NAP, 'rrule' => $this->egyszeriSzabaly()]],
            // Új misénél a szerkesztő az azonosítót kiveszi a javaslatból.
            ['mass_id' => null, 'mass_state' => 'NEW',
             'changes' => array_diff_key(['periodId' => $this->teli] + $this->egyszeri(0, 'TESZT javasolt egyszeri'), ['id' => 0])],
        ]);

        $this->elfogad($csomag);

        $sor = DB::table('cal_masses')->where('id', $atirt)->first();
        self::assertSame(self::NAP, $sor->start_date);
        self::assertNull($sor->period_id);
        self::assertNull($sor->experiod);
        self::assertSame(['2026-02-22 07:00'], $this->alkalmak($atirt));

        $uj = DB::table('cal_masses')->where('title', 'TESZT javasolt egyszeri')->first();
        self::assertNotNull($uj);
        self::assertNull($uj->period_id);
    }

    /* --- a migráció --- */

    /**
     * A migráció pontosan azokat a sorokat teszi rendbe, amelyeket a mentés is
     * nullázna (`CalMass::isOneOffRule()`), a dátumukhoz nem nyúl, és másodszorra
     * már nincs dolga.
     */
    public function testAMigracioUgyanazokatASorokatTesziRendbeMintAMentes(): void {
        $osz = json_encode([$this->osz]);
        $esetek = [
            'egyszeri, időszakkal (98098)' => [$this->teli, $this->egyszeriSzabaly(), self::NAP, ['experiod' => $osz]],
            'egyszeri, az időszak első napján' => [$this->teli, $this->egyszeriSzabaly('2025-10-26T07:00:00'), '2025-10-26T07:00:00', []],
            'egyszeri, csak kizárással' => [null, $this->egyszeriSzabaly(), self::NAP, ['experiod' => $osz]],
            'egyszeri, csak kézi kizárással' => [null, $this->egyszeriSzabaly(), self::NAP, ['manual_experiod' => $osz]],
            'egyszeri, a darabszám szövegként' => [$this->teli, ['count' => '1'] + $this->egyszeriSzabaly(), self::NAP, []],
            'szabály nélkül, időszakkal' => [$this->teli, null, self::NAP, []],
            'egyszeri, rendben' => [null, $this->egyszeriSzabaly(), self::NAP, []],
            'napi, két alkalom' => [$this->teli, ['count' => 2] + $this->egyszeriSzabaly(), self::NAP, []],
            'évente egyszeri' => [$this->teli, ['freq' => 'yearly', 'count' => 1, 'dtstart' => self::NAP], self::NAP, []],
            'heti, kizárással' => [$this->teli, $this->heti(), '2025-10-26T07:00:00', ['experiod' => $osz]],
        ];

        $idk = [];
        foreach ($esetek as $nev => [$periodId, $rrule, $kezdes, $tobbi]) {
            $idk[$nev] = $this->sor($periodId, $rrule, $kezdes, $tobbi);
        }

        [, $elonezet] = $this->migralj();

        $elonezetben = [];
        foreach ($elonezet as $e) {
            $elonezetben[(int) $e->id] = (int) $e->idoszak_elejen;
        }

        foreach ($esetek as $nev => [$periodId, $rrule, $kezdes, $tobbi]) {
            $utana = DB::table('cal_masses')->where('id', $idk[$nev])->first();
            $rendbeteendo = \Eloquent\CalMass::isOneOffRule($rrule)
                && ($periodId !== null || $tobbi !== []);

            self::assertSame($rendbeteendo, array_key_exists($idk[$nev], $elonezetben), "$nev: előnézet");
            self::assertSame($kezdes, $utana->start_date, "$nev: a dátum marad");
            self::assertEquals($rrule, $utana->rrule === null ? null : json_decode($utana->rrule, true), "$nev: a szabály marad");

            if ($rendbeteendo) {
                self::assertNull($utana->period_id, $nev);
                self::assertNull($utana->experiod, $nev);
                self::assertNull($utana->manual_experiod, $nev);
                self::assertSame(date('Y-m-d'), (string) $utana->updated_at, "$nev: az ES-újraindexelés ebből tudja");
            } else {
                self::assertSame($periodId, $utana->period_id === null ? null : (int) $utana->period_id, "$nev: nem nyúlhat hozzá");
                self::assertSame('2026-01-03', (string) $utana->updated_at, "$nev: nem nyúlhat hozzá");
            }
        }

        // Az újramentés az időszak első napjára tolhatta: ezt az előnézet megjelöli.
        self::assertSame(1, $elonezetben[$idk['egyszeri, az időszak első napján']]);
        self::assertSame(0, $elonezetben[$idk['egyszeri, időszakkal (98098)']]);

        // Másodszorra nincs mit átírnia.
        [$masodszor] = $this->migralj();
        self::assertSame(0, $masodszor);
    }

    /* --- segédek --- */

    private function idoszak(string $nev, int $suly, array $peldanyok): int {
        $id = DB::table('cal_periods')->insertGetId(['name' => $nev, 'weight' => $suly, 'multi_day' => 1]);
        foreach ($peldanyok as [$kezdet, $veg]) {
            DB::table('cal_generated_periods')->insert([
                'period_id' => $id, 'name' => $nev, 'weight' => $suly, 'start_date' => $kezdet, 'end_date' => $veg,
            ]);
        }
        return $id;
    }

    private function egyszeriSzabaly(string $dtstart = self::NAP): array {
        return ['freq' => 'daily', 'count' => 1, 'dtstart' => $dtstart];
    }

    private function heti(): array {
        return ['freq' => 'weekly', 'until' => '2026-03-28T23:59:59', 'dtstart' => '2025-10-26T07:00:00', 'byweekday' => ['SU']];
    }

    private function sor(?int $periodId, ?array $rrule, string $kezdes, array $tobbi = []): int {
        return DB::table('cal_masses')->insertGetId($tobbi + [
            'church_id' => $this->templom,
            'period_id' => $periodId,
            'title' => 'TESZT egyszeri',
            'types' => '[]',
            'rite' => 'ROMAN_CATHOLIC',
            'start_date' => $kezdes,
            'rrule' => $rrule === null ? null : json_encode($rrule),
            'lang' => 'hu',
            'comment' => '',
            'created_at' => '2026-01-03',
            'updated_at' => '2026-01-03',
        ]);
    }

    /** Amit a szerkesztő egyszeri alkalomra küld (`MassUtil.createMass()`): se `periodId`, se `experiod`. */
    private function egyszeri(int $id, string $cim = 'TESZT egyszeri'): array {
        return [
            'id' => $id, 'churchId' => $this->templom, 'title' => $cim, 'types' => [],
            'rite' => 'ROMAN_CATHOLIC', 'startDate' => self::NAP,
            'rrule' => ['dtstart' => self::NAP, 'freq' => 'daily', 'count' => 1],
            'lang' => 'hu', 'comment' => '',
        ];
    }

    private function mentes(array $misek): void {
        $masses = new class extends \Html\Ajax\Calendar\Masses {
            public $tid;
            public function __construct() {}
            // Az eredeti exit-tel zár, az a teljes tesztfutást leállítaná.
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException($code . ': ' . $message);
            }
        };
        $masses->tid = $this->templom;
        $masses->save(new ChangeRequest($misek, []));
    }

    private function csomag(array $javaslatok): int {
        $csomag = (int) DB::table('cal_suggestion_packages')->insertGetId([
            'church_id' => $this->templom, 'sender_name' => 'TESZT', 'sender_email' => null, 'state' => 'PENDING',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        foreach ($javaslatok as $javaslat) {
            DB::table('cal_suggestions')->insert([
                'package_id' => $csomag, 'mass_id' => $javaslat['mass_id'], 'mass_state' => $javaslat['mass_state'],
                'changes' => json_encode($javaslat['changes']),
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        return $csomag;
    }

    private function elfogad(int $csomag): void {
        $suggestions = new class extends \Html\Ajax\Calendar\Suggestions {
            public $content;
            public function __construct() {}
            public function sendJsonError($message, $code): void {
                throw new \RuntimeException($code . ': ' . $message);
            }
        };
        \Closure::bind(function () use ($csomag) {
            $this->handleModifiedPost('accept', $csomag, ['state' => 'ACCEPTED']);
        }, $suggestions, \Html\Ajax\Calendar\Suggestions::class)();
    }

    /** @return string[] a mise alkalmai 2025–2027-ben, ahogy a szerver kiadja */
    private function alkalmak(int $id): array {
        \Eloquent\CalMass::forgetPeriodCache();
        $mise = \Eloquent\CalMass::findOrFail($id);

        $ki = [];
        foreach (\Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [], [2025, 2026, 2027]) as $sor) {
            foreach ((new \SimpleRRule($sor['rrule']))->getOccurrences() as $alkalom) {
                $ki[] = $alkalom->format('Y-m-d H:i');
            }
        }
        sort($ki);

        return array_values(array_unique($ki));
    }

    /** @return array{0: int, 1: array} az átírt sorok száma és az előnézet sorai */
    private function migralj(): array {
        $fajl = dirname(__DIR__, 3) . self::MIGRACIO;
        if (!is_readable($fajl)) {
            self::markTestSkipped('a migráció nem olvasható ebben a környezetben: ' . $fajl);
        }

        $sorok = array_filter(
            explode("\n", (string) file_get_contents($fajl)),
            fn($sor) => !str_starts_with(ltrim($sor), '--')
        );

        $atirt = 0;
        $elonezet = [];
        foreach (array_filter(array_map('trim', explode(';', implode("\n", $sorok)))) as $utasitas) {
            if (stripos($utasitas, 'USE ') === 0) {
                continue;
            }
            if (stripos($utasitas, 'UPDATE') === 0) {
                $atirt += DB::update($utasitas);
            } else {
                $elonezet = DB::select($utasitas);
            }
        }

        return [$atirt, $elonezet];
    }
}
