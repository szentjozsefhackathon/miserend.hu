<?php

use PHPUnit\Framework\TestCase;

/**
 * #957: az ISO-év 53. hete.
 *
 * A 2026-os ISO-évnek 53 hete van, az 53. hét 2026. dec. 28. – 2027. jan. 3. A szerkesztő
 * eddig 1…51-et írt a páratlan, 2…52-t a páros hetekre, így ezen a héten egyik sem volt,
 * a jan. 3-i vasárnapi sem. Az 53 páratlan, ezért a páratlan listába kerül.
 *
 * A SimpleRRule a hét hétfőjének ISO-hétszámát nézi (`format('W')`), tehát az 53 pontosan
 * erre a hétre talál, 52 hetes évben pedig semmire.
 */
final class Het53Test extends TestCase {

    private const MINDEN_NAP = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** @return string[] az alkalmak napjai, Y-m-d */
    private static function napok(array $byweekno, array $napok, string $tol, string $ig): array {
        $szabaly = new \SimpleRRule([
            'freq' => 'weekly',
            'dtstart' => $tol,
            'until' => $ig,
            'byweekday' => $napok,
            'byweekno' => $byweekno,
        ]);

        return array_values(array_map(
            fn($alkalom) => $alkalom->format('Y-m-d'),
            $szabaly->getOccurrences()
        ));
    }

    private static function paratlan(): array {
        return range(1, 53, 2);
    }

    private static function regiParatlan(): array {
        return range(1, 51, 2);
    }

    private static function paros(): array {
        return range(2, 52, 2);
    }

    /** A bejelentett eset: a páratlan heti vasárnapi mise jan. 3-án is megvan. */
    public function testAParatlanHetiVasarnapiMiseJanuar3AnIsMegvan(): void {
        self::assertSame(
            ['2026-12-06', '2026-12-20', '2027-01-03', '2027-01-10', '2027-01-24'],
            self::napok(self::paratlan(), ['SU'], '2026-12-01T09:00:00', '2027-01-31T23:59:59')
        );
    }

    /** A régi lista ugyanitt kihagyta, ezért kell a migráció a meglévő misékre. */
    public function testARegiListaKihagytaAz53Hetet(): void {
        self::assertSame(
            ['2026-12-06', '2026-12-20', '2027-01-10', '2027-01-24'],
            self::napok(self::regiParatlan(), ['SU'], '2026-12-01T09:00:00', '2027-01-31T23:59:59')
        );
    }

    /** Az 53. hét hétfőtől vasárnapig, átnyúlva az évhatáron. */
    public function testAz53HetMindenNapja(): void {
        self::assertSame(
            ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-03'],
            self::napok([53], self::MINDEN_NAP, '2026-12-21T09:00:00', '2027-01-10T23:59:59')
        );
    }

    /**
     * Az időszak-példány az évhatáron is kezdődhet (jan. 1., péntek). A hét hétfője ilyenkor
     * még 2026-ra esik, az ISO-hétszám akkor is 53.
     */
    public function testAJanuar1EnInduloPeldanyIsMegkapjaAVasarnapot(): void {
        self::assertSame(
            ['2027-01-03', '2027-01-10', '2027-01-24'],
            self::napok(self::paratlan(), ['SU'], '2027-01-01T09:00:00', '2027-01-31T23:59:59')
        );
    }

    /** A páros heti mise az 53. héten nincs: az 53 páratlan. */
    public function testAParosHetiMiseAz53HetenNincs(): void {
        self::assertSame(
            ['2026-12-13', '2026-12-27', '2027-01-17', '2027-01-31'],
            self::napok(self::paros(), ['SU'], '2026-12-01T09:00:00', '2027-01-31T23:59:59')
        );
    }

    /** 52 hetes évben az 53 nem talál semmire: 2027-ben az új és a régi lista ugyanazt adja. */
    public function testOtvenketHetesEvbenAz53NemValtoztat(): void {
        $tol = '2027-11-01T09:00:00';
        $ig = '2028-02-29T23:59:59';

        self::assertSame(
            self::napok(self::regiParatlan(), self::MINDEN_NAP, $tol, $ig),
            self::napok(self::paratlan(), self::MINDEN_NAP, $tol, $ig)
        );
    }

    /** A sablonok és a levelek leírása is páratlan hetet mond. */
    public function testALeirasParatlanHeteken(): void {
        self::assertSame(
            'vasárnap, páratlan heteken',
            \SimpleRRule::humanText(['freq' => 'weekly', 'byweekday' => ['SU'], 'byweekno' => self::paratlan()])
        );
    }

    /**
     * Az sqlite v5 RRULE-ja (`toRfcString`) az 53-at is kiviszi. Az iCal saját sorosítóval
     * írja ki a tárolt listát; azt ez a teszt nem nézi.
     */
    public function testAzRruleSzovegbenOttAz53(): void {
        self::assertStringEndsWith(
            ';BYWEEKNO=' . implode(',', self::paratlan()),
            \SimpleRRule::toRfcString(['freq' => 'weekly', 'byweekday' => ['SU'], 'byweekno' => self::paratlan()])
        );
    }
}
