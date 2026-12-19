<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * #ISSUE: a period nélküli (importált) sorozat, több évre kérve.
 *
 * A `generateMassPeriodInstancesForYears()` a nyitott végű szabálynak az első kért év
 * végét adta záródátumnak, és ezt visszaírta a misére. A következő év már ezt az év
 * előtti záródátumot látta, és kihagyta a misét: az `updateMasses()` a [tavaly, idén,
 * jövőre] évekre fut, tehát a keresőbe csak a tavalyi alkalmak kerültek. A záródátumos
 * sorozat pedig minden évben az eredeti kezdettől indult, és annyiszor került az
 * indexbe, ahány kért évet átfogott.
 *
 * Az alkalmakat úgy bontom ki, ahogy a keresőindex (`ElasticsearchApi::updateMasses()`):
 * példányonként `new SimpleRRule($rrule)`. A várt napokat a SimpleRRule nélkül számolom.
 */
final class MassPeriodImportYearPartsTest extends TestCase {

    private const EVEK = [2025, 2026, 2027];

    /** Minden vasárnap 10-kor, 2024 óta, záródátum nélkül. */
    private const NYITOTT = ['freq' => 'weekly', 'byweekday' => ['SU'], 'dtstart' => '2024-01-07T10:00:00'];

    /** Minden vasárnap 18-kor, 2026. június végéig. */
    private const ZARO = ['freq' => 'weekly', 'byweekday' => ['SU'], 'dtstart' => '2024-01-07T18:00:00',
        'until' => '2026-06-30T23:59:00'];

    private function mise(int $id, array $rrule): \Eloquent\CalMass {
        $mise = new \Eloquent\CalMass();
        $mise->id = $id;
        $mise->church_id = 1;
        $mise->external_calendar_id = 7;
        $mise->period_id = null;
        $mise->title = 'Szentmise';
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->start_date = $rrule['dtstart'];
        $mise->rrule = $rrule;
        $mise->syncOriginal();
        return $mise;
    }

    /** @return array<int, array> a generált példányok */
    private function reszek(array $misek, array $evek = self::EVEK): array {
        return \Eloquent\CalMass::generateMassPeriodInstancesForYears($misek, [1 => 'Europe/Budapest'], $evek);
    }

    /** @return string[] az alkalmak 'Y-m-d H:i' alakban, időrendben, az ismétlődésekkel együtt */
    private function alkalmak(array $reszek): array {
        $ki = [];
        foreach ($reszek as $resz) {
            foreach ((new \SimpleRRule($resz['rrule']))->getOccurrences() as $alkalom) {
                $ki[] = $alkalom->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i');
            }
        }
        sort($ki);
        return $ki;
    }

    /** @return string[] $elso-től $utolso-ig, $hetek hetente */
    private function hetente(string $elso, string $utolso, int $hetek = 1): array {
        $ki = [];
        for ($nap = Carbon::parse($elso); $nap->lte(Carbon::parse($utolso)); $nap->addWeeks($hetek)) {
            $ki[] = $nap->format('Y-m-d H:i');
        }
        return $ki;
    }

    public function testANyitottVeguSorozatMindenKertEvreBekerul(): void {
        $reszek = $this->reszek([$this->mise(1, self::NYITOTT)]);

        self::assertSame(['2025', '2026', '2027'], array_map(fn($r) => substr($r['start_date'], 0, 4), $reszek));
        self::assertSame($this->hetente('2025-01-05 10:00', '2027-12-26 10:00'), $this->alkalmak($reszek));
    }

    public function testAZaroDatumosSorozatAlkalmaiNemDuplazodnak(): void {
        $alkalmak = $this->alkalmak($this->reszek([$this->mise(2, self::ZARO)]));

        self::assertSame(array_values(array_unique($alkalmak)), $alkalmak);
    }

    public function testAZaroDatumosSorozatAZaroDatumaigTart(): void {
        $reszek = $this->reszek([$this->mise(2, self::ZARO)]);

        self::assertCount(2, $reszek, 'a záródátum utáni évre nincs rész');
        self::assertStringStartsWith('2026-06-30T23:59', $reszek[1]['rrule']['until']);
        self::assertSame($this->hetente('2025-01-05 18:00', '2026-06-28 18:00'), $this->alkalmak($reszek));
    }

    public function testAMiseSzabalyaNemValtozik(): void {
        $misek = [
            $this->mise(1, self::NYITOTT),
            $this->mise(2, self::ZARO),
            $this->mise(3, ['freq' => 'weekly', 'byweekday' => ['WE'], 'dtstart' => '2025-11-05T07:00:00', 'count' => '20']),
        ];
        $eredeti = array_map(fn($m) => $m->rrule, $misek);

        $this->reszek($misek);

        foreach ($misek as $i => $mise) {
            self::assertSame($eredeti[$i], $mise->rrule);
            self::assertFalse($mise->isDirty('rrule'), "a(z) {$mise->id}. mise szabálya módosult");
        }
    }

    /** A kéthetente ismétlődő sorozat évenként is a saját heteire esik. */
    public function testAKethetesSorozatNemCsuszikEl(): void {
        $reszek = $this->reszek([$this->mise(4, ['freq' => 'weekly', 'interval' => '2', 'byweekday' => ['SA'],
            'dtstart' => '2024-01-06T08:00:00'])]);

        self::assertSame($this->hetente('2025-01-04 08:00', '2027-12-18 08:00', 2), $this->alkalmak($reszek));
        // Az sqlite-export `datumtol`-ja: az év első alkalma, nem január 1.
        self::assertSame(['2025-01-04', '2026-01-03', '2027-01-02'], array_column($reszek, 'start_date'));
    }

    /** A darabszám az eredeti kezdettől fogy, az évhatáron nem indul újra. */
    public function testADarabszamosSorozatNemIndulUjra(): void {
        $reszek = $this->reszek([$this->mise(5, ['freq' => 'weekly', 'byweekday' => ['WE'],
            'dtstart' => '2025-11-05T07:00:00', 'count' => '20'])]);

        self::assertSame($this->hetente('2025-11-05 07:00', '2026-03-18 07:00'), $this->alkalmak($reszek));
        self::assertSame([], array_filter($reszek, fn($r) => isset($r['rrule']['count'])),
            'a rész záródátummal áll meg, nem darabszámmal');
    }

    /** A 31-én kezdődő rész februárja sem marad ki (a SimpleRRule hónap-lépése). */
    public function testAHonapUtolsoSzombatjaMindenHonapbanMegvan(): void {
        $reszek = $this->reszek([$this->mise(6, ['freq' => 'monthly', 'byweekday' => ['SA'], 'bysetpos' => -1,
            'dtstart' => '2024-01-27T15:00:00'])]);

        $vart = [];
        foreach (self::EVEK as $ev) {
            for ($ho = 1; $ho <= 12; $ho++) {
                $vart[] = Carbon::create($ev, $ho, 1)->lastOfMonth(Carbon::SATURDAY)->setTime(15, 0)->format('Y-m-d H:i');
            }
        }
        self::assertSame($vart, $this->alkalmak($reszek));
    }

    /**
     * Az iCal a mise és a példány azonosítójából rakja össze a UID-et. A két év része
     * eddig ugyanazt kapta volna (`mise-@hoszt`), és a naptárprogram csak az egyiket tartja
     * meg. Az év része a következő évben kért naptárban is ugyanazzal a UID-del megy ki.
     */
    public function testAzIcalUidEvenkentMasEsStabil(): void {
        $osztaly = new ReflectionClass(\Html\Church\Ical::class);
        $ical = $osztaly->newInstanceWithoutConstructor();
        $esemeny = $osztaly->getMethod('createCalendarEvent');
        $esemeny->setAccessible(true);
        $uidok = function (array $evek) use ($ical, $esemeny): array {
            $ki = [];
            foreach ($this->reszek([$this->mise(1, self::NYITOTT)], $evek) as $resz) {
                foreach ($esemeny->invoke($ical, $resz) as $sor) {
                    if (str_starts_with((string) $sor, 'UID:')) {
                        $ki[substr($resz['start_date'], 0, 4)] = $sor;
                    }
                }
            }
            return $ki;
        };

        $idei = $uidok([2026, 2027]);
        self::assertCount(2, array_unique($idei));
        self::assertSame($idei['2027'], $uidok([2027, 2028])['2027']);
    }

    /**
     * Amit a SimpleRRule nem tud kibontani, az eddig is csak a keresőt és az iCal-t vitte
     * el. Az sqlite-export a generálás kivételétől egészében elhasalna.
     */
    public function testAKiNemBonthatoSzabalyNemAllitjaMegAGeneralast(): void {
        // A szándékos hibasor ne a teszt kimenetébe menjen.
        $fajl = tempnam(sys_get_temp_dir(), 'naplo');
        $naplo = ini_set('error_log', $fajl);
        try {
            $reszek = $this->reszek([$this->mise(8, ['freq' => 'hourly', 'dtstart' => '2024-01-07T10:00:00'])]);
        } finally {
            ini_set('error_log', (string) $naplo);
            unlink($fajl);
        }

        self::assertSame(['2025-12-31', '2026-12-31', '2027-12-31'],
            array_map(fn($r) => substr($r['rrule']['until'], 0, 10), $reszek));
    }
}
