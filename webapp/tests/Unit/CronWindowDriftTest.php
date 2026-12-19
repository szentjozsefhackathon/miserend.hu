<?php

use PHPUnit\Framework\TestCase;

/**
 * Élesben (2026-12-19) a `\ExternalApi\szentsegimadasApi::cron()` kihagyott egy napot: a
 * határideje 04:52-re csúszott, az ablaka (2–5 óra) 5-kor zárt, és aznap nem futott le.
 *
 * Az ok a határidő-számítás: „a futás vége + 1 nap". A futtató ötpercenként kopogtat és
 * körönként egy munkát indít, tehát a munka mindig legalább egy kopogással a határideje
 * után fut. A határidő így naponta legalább öt percet késett, visszafelé soha nem mozdult,
 * és amikor az ablak végére ért, a munka kihagyott egy napot.
 *
 * Minden időpont rögzített: a nextDeadline() és az isWithinWindow() tiszta függvény.
 */
class CronWindowDriftTest extends TestCase
{
    private const TOL = '2am';
    private const IG = '5am';

    private static function kovetkezo(string $gyakorisag, ?string $tol, ?string $ig, string $mikor): string
    {
        return \Eloquent\Cron::nextDeadline($gyakorisag, $tol, $ig, strtotime($mikor));
    }

    private static function nyitva(?string $tol, ?string $ig, string $mikor): bool
    {
        return \Eloquent\Cron::isWithinWindow($tol, $ig, strtotime($mikor));
    }

    /* ---------- a napi ablakos munka a következő ablak elejére kerül ---------- */

    /** Az élesben látott eset: 04:52-kor ért véget a futás. */
    public function testALateRunIsAnchoredToTheNextWindowStart(): void
    {
        self::assertSame('2026-12-19 02:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2026-12-18 04:52:31'));
    }

    /** Az ablak elején végzett futás ugyanoda kerül: a késés nem adódik össze. */
    public function testAnEarlyRunLandsOnTheSameAnchor(): void
    {
        self::assertSame('2026-12-19 02:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2026-12-18 02:07:10'));
    }

    /**
     * Kézi futtatás délután (/health link, JOSM-frissítés). A „most + 1 nap" holnap
     * délutánra tette a határidőt, tehát a munka a következő éjszakát kihagyta.
     */
    public function testAManualRunInTheAfternoonDoesNotSkipTheNextNight(): void
    {
        self::assertSame('2026-12-19 02:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2026-12-18 14:00:00'));
    }

    /**
     * Az ablak nyitása előtti kézi futás az előző ablakhoz tartozik: az aznapi
     * éjszakai futás megmarad.
     */
    public function testARunBeforeTheWindowBelongsToThePreviousWindow(): void
    {
        self::assertSame('2026-12-19 02:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2026-12-19 01:30:00'));
    }

    public function testWeeklyAndMonthlyJobsAreAnchoredToo(): void
    {
        self::assertSame('2026-12-21 01:00:00', self::kovetkezo('1 week', '1am', '6am', '2026-12-14 05:58:40'));
        self::assertSame('2027-01-01 01:00:00', self::kovetkezo('1 month', '1am', '6am', '2026-12-01 03:17:00'));
    }

    /** 2027-03-28-án 2 óra nincs (2:00 → 3:00): az ablak aznap 3-kor nyit. */
    public function testDaylightSavingSpringForward(): void
    {
        self::assertSame('2027-03-28 03:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2027-03-27 02:07:00'));
        self::assertSame('2027-03-29 02:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2027-03-28 03:07:00'));
    }

    /* ---------- ami a horgonyra épül ---------- */

    /**
     * A Campaign heti kiosztása kihagyja, aki az utóbbi RECENT_HOURS órában adagot kapott.
     * Ennek rövidebbnek kell lennie, mint egy futás és a következő ütemezett futás közti
     * legkisebb köz, különben egy kézi futás után a következő heti adag kimarad. A
     * legkisebb köz: a futás közvetlenül az ablak nyitása előtt ér véget, tehát az előző
     * napi ablakhoz tartozik; a második eset a tavaszi óraátállítás hete. A +4 óra: a
     * határ budapesti idő, a DB-munkamenet +05:00-s (functions.php), az `updates` sorai
     * tehát legfeljebb 4 órával frissebbnek látszanak.
     */
    public function testCampaignRecentHoursIsShorterThanTheShortestWeeklyGap(): void
    {
        $friss = (new \ReflectionClassConstant(\Campaign::class, 'RECENT_HOURS'))->getValue();

        foreach (['2026-12-16 00:59:59', '2027-03-24 00:59:59'] as $vege) {
            $koz = (strtotime(self::kovetkezo('1 week', '1am', '6am', $vege)) - strtotime($vege)) / 3600;
            self::assertLessThan($koz, $friss + 4, "kézi futás vége: $vege, köz: $koz óra");
        }
    }

    /* ---------- ami nem változik ---------- */

    /** A napnál sűrűbb ablakos munka egy éjszaka többször fut: marad a ritmusa. */
    public function testSubDailyWindowedJobsKeepNowPlusFrequency(): void
    {
        self::assertSame('2026-12-19 03:30:05', self::kovetkezo('20 minutes', '1am', '6am', '2026-12-19 03:10:05'));
        self::assertSame('2026-12-19 06:10:00', self::kovetkezo('15 minutes', '1am', '6am', '2026-12-19 05:55:00'));
    }

    public function testJobsWithoutAWindowKeepNowPlusFrequency(): void
    {
        self::assertSame('2026-12-19 04:52:31', self::kovetkezo('1 day', null, null, '2026-12-18 04:52:31'));
        self::assertSame('2026-12-19 04:52:31', self::kovetkezo('1 day', '', '', '2026-12-18 04:52:31'));
        self::assertSame('2026-12-18 10:52:31', self::kovetkezo('6 hours', null, null, '2026-12-18 04:52:31'));
    }

    /* ---------- az ablak ---------- */

    /**
     * A futtató szigorúan az ablakon BELÜL indít. Az 5-kor záró ablakban a 04:52-es
     * határidőre tehát legfeljebb egy kopogás jut (04:55), és ha azt más munka viszi el,
     * aznap nem fut. Másnap viszont igen.
     */
    public function testAJobDuePastItsWindowRunsInTheNextWindow(): void
    {
        self::assertTrue(self::nyitva(self::TOL, self::IG, '2026-12-19 04:55:00'));
        self::assertFalse(self::nyitva(self::TOL, self::IG, '2026-12-19 05:00:00'));
        self::assertFalse(self::nyitva(self::TOL, self::IG, '2026-12-19 14:00:00'));
        self::assertFalse(self::nyitva(self::TOL, self::IG, '2026-12-20 02:00:00'));
        self::assertTrue(self::nyitva(self::TOL, self::IG, '2026-12-20 02:05:00'));

        // Lefut 02:05-kor, és onnan az ablak elejéhez igazodik.
        self::assertSame('2026-12-21 02:00:00', self::kovetkezo('1 day', self::TOL, self::IG, '2026-12-20 02:07:10'));
    }

    /**
     * Az éjfélen átnyúló ablak (22:00–02:00) a régi feltétellel SOHA nem volt nyitva,
     * az ilyen munka nem futott. A /health elakadás-számítása már eddig is így értette.
     */
    public function testAWindowCrossingMidnight(): void
    {
        self::assertTrue(self::nyitva('10pm', '2am', '2026-12-19 23:00:00'));
        self::assertTrue(self::nyitva('10pm', '2am', '2026-12-20 01:00:00'));
        self::assertFalse(self::nyitva('10pm', '2am', '2026-12-20 12:00:00'));
        self::assertFalse(self::nyitva('10pm', '2am', '2026-12-20 02:00:00'));

        // Az éjfél utáni futás az előző este nyílt ablakhoz tartozik.
        self::assertSame('2026-12-20 22:00:00', self::kovetkezo('1 day', '10pm', '2am', '2026-12-20 01:30:00'));
        self::assertSame('2026-12-20 22:00:00', self::kovetkezo('1 day', '10pm', '2am', '2026-12-19 23:10:00'));
    }

    public function testNoWindowMeansAlwaysOpen(): void
    {
        self::assertTrue(self::nyitva(null, null, '2026-12-19 14:00:00'));
        self::assertTrue(self::nyitva('', '', '2026-12-19 14:00:00'));
        // Fél ablak nem ablak, mint a /health számításában (Cron::hasWindow).
        self::assertTrue(self::nyitva('1am', null, '2026-12-19 14:00:00'));
    }

    /* ---------- sok nap egyben ---------- */

    /**
     * Két hónap a futtató szabályaival: ötperces kopogás, a munka a K-adik alkalmas
     * kopogáson indul (az előtte lévőket korábban esedékes munkák viszik el), és két
     * percig fut. Az időszakban benne van a tavaszi óraátállítás.
     *
     * Az új szabállyal minden nap lefut. A régi ugyanebben a szimulációban napot hagy ki;
     * ez mutatja, hogy a szimuláció a csúszást méri.
     *
     * @dataProvider sorbanAllas
     */
    public function testNoDayIsSkippedOverTwoMonths(int $k): void
    {
        $uj = static fn(int $vege): int => strtotime(\Eloquent\Cron::nextDeadline('1 day', self::TOL, self::IG, $vege));
        $regi = static fn(int $vege): int => strtotime('+1 day', $vege);

        self::assertSame([], self::kimaradtNapok($uj, $k));
        self::assertNotEmpty(self::kimaradtNapok($regi, $k), 'a régi szabály ugyanitt napot hagy ki');
    }

    public static function sorbanAllas(): array
    {
        return [
            'üres sor' => [1],
            'két munka előtte' => [3],
        ];
    }

    /** @return string[] azok a napok, amelyeken a munka nem futott */
    private static function kimaradtNapok(callable $szabaly, int $k): array
    {
        $kezd = strtotime('2027-02-20 00:00:00');
        $vege = strtotime('+60 days', $kezd);
        $hatarido = strtotime('2027-02-20 02:00:00');
        $futott = [];
        $alkalmas = 0;

        for ($t = $kezd; $t < $vege; $t += 300) {
            if ($hatarido < $t && \Eloquent\Cron::isWithinWindow(self::TOL, self::IG, $t) && ++$alkalmas >= $k) {
                $futott[date('Y-m-d', $t)] = true;
                $hatarido = $szabaly($t + 120);
                $alkalmas = 0;
            }
        }

        $kimaradt = [];
        for ($nap = $kezd; $nap < $vege; $nap = strtotime('+1 day', $nap)) {
            if (!isset($futott[date('Y-m-d', $nap)])) {
                $kimaradt[] = date('Y-m-d', $nap);
            }
        }
        return $kimaradt;
    }

    /**
     * A registry minden munkájára, egy hét minden időpontjára: a következő határidő
     * sosem korábbi a mostaninál, és a legalább napi ablakos munkáé az ablak kezdete.
     */
    public function testTheRegistryNeverGetsADeadlineInThePast(): void
    {
        $kezd = strtotime('2026-12-14 00:00:00');
        foreach (\Eloquent\Cron::registry() as $munka) {
            $tol = $munka['from'] ?? null;
            $ig = $munka['until'] ?? null;
            $gyakorisag = $munka['frequency'] ?? '1 day';
            $napi = strtotime('+' . $gyakorisag, $kezd) >= strtotime('+1 day', $kezd);

            for ($most = $kezd; $most < $kezd + 7 * 86400; $most += 37 * 60) {
                $hatarido = \Eloquent\Cron::nextDeadline($gyakorisag, $tol, $ig, $most);
                $nev = $munka['class'] . '::' . $munka['function'] . ' @ ' . date('Y-m-d H:i', $most);

                self::assertGreaterThan($most, strtotime($hatarido), $nev);
                if ($tol !== null && $napi) {
                    self::assertSame(date('H:i', strtotime('2026-12-14 ' . $tol)), date('H:i', strtotime($hatarido)), $nev);
                }
            }
        }
    }
}
