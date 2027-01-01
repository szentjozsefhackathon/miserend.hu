<?php

use PHPUnit\Framework\TestCase;

/**
 * #938: a találati lista az alkalom végét is kiírja, ha a hossza ismert („20:00–22:00”).
 *
 * A vég falióra szerinti, nap nélkül: (kezdés + hossz) mod 24 óra. Egy napos vagy
 * hosszabb alkalomnál ez félrevezető: a 40 órás szentségimádás „08:00–00:00”, az egész
 * napos import „00:00–00:00” lenne. Ott csak a kezdés látszik, mint korábban.
 */
class SearchResultEndTimeTest extends TestCase {

    /** A lista egyetlen sorának időpontja, a valódi sablonból. */
    private function idopont(int $kezdesPerc, int $hosszPerc): string {
        $html = $GLOBALS['twig']->render('search/resultsmasses.twig', ['results' => [(object) [
            'church' => ['id' => 1, 'nev' => 'Próba templom', 'frissites' => date('Y-m-d')],
            'start_date' => '2027-01-08T' . sprintf('%02d:%02d', intdiv($kezdesPerc, 60), $kezdesPerc % 60) . ':00+01:00',
            'start_minutes' => $kezdesPerc,
            'duration_minutes' => $hosszPerc,
            'rite' => 'ROMAN_CATHOLIC',
            'title' => 'Szentségimádás',
            'lang' => ['hu'],
            'types' => [],
            'comment' => '',
        ]]]);

        self::assertSame(1, preg_match('#<span class="badge badge-primary">([^<]*)</span>#', $html, $talalat),
            'nincs időpont a sorban');
        return $talalat[1];
    }

    public function testTheEndIsShownWhenTheDurationIsKnown(): void {
        self::assertSame('20:00–22:00', $this->idopont(20 * 60, 120));
    }

    /** Az éjszakába nyúló alkalom vége másnap reggel van: ezt a falióra helyesen mutatja. */
    public function testAnOvernightSessionEndsTheNextMorning(): void {
        self::assertSame('20:00–08:00', $this->idopont(20 * 60, 12 * 60));
    }

    public function testWithoutADurationOnlyTheStartIsShown(): void {
        self::assertSame('18:00', $this->idopont(18 * 60, 0));
    }

    /** A 40 órás alkalom nem „08:00–00:00”, az egész napos import nem „00:00–00:00”. */
    public function testADayOrLongerShowsOnlyTheStart(): void {
        self::assertSame('08:00', $this->idopont(8 * 60, 2400));
        self::assertSame('00:00', $this->idopont(0, 1440));
    }
}
