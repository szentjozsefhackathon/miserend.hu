<?php

use PHPUnit\Framework\TestCase;

/**
 * #950: a szabály kibontása a szerveren — ugyanúgy, ahogy a naptár bontja ki.
 *
 * Ugyanazt a szabályt két motor bontja ki: a weboldal naptárában az rrule.js, a
 * szerveren a `SimpleRRule`. Ha eltérnek, a weboldal jót mutat, a v4 API, az
 * sqlite-export és az iCal viszont rosszat — és ezt csak az veszi észre, aki a
 * mobilappban nézi. A karácsonyi miséknél pontosan ez történt: a 25-i és 26-i
 * misék a szerveren mind 24-ére kerültek.
 */
final class RRuleExpansionTest extends TestCase {

    /** @return string[] az előfordulások 'Y-m-d H:i' alakban, budapesti idő szerint */
    private function alkalmak(array $rrule): array {
        return array_values(array_map(
            fn($d) => $d->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i'),
            (new \SimpleRRule($rrule))->getOccurrences()
        ));
    }

    /**
     * A Karácsony időszak egy miséje, ahogy a naptár menti
     * (`MassUtil.createEventByType()`, `SpecialType.CHRISTMAS`): a dtstart az
     * időszak kezdete, a `bymonth` szám, a valódi napot a `bymonthday` adja.
     */
    private function karacsonyi(string $ido, int $nap, string $eltolas = ''): array {
        return [
            'dtstart' => "2026-12-24T{$ido}:00{$eltolas}",
            'until' => '2026-12-26T23:59:59',
            'freq' => 'monthly',
            'bymonth' => 12,
            'bymonthday' => [$nap],
        ];
    }

    public static function karacsonyiNapok(): array {
        return [
            'Szenteste' => [24, '2026-12-24'],
            'Karácsony' => [25, '2026-12-25'],
            'Karácsony másnapja' => [26, '2026-12-26'],
        ];
    }

    /**
     * A bejelentett hiba: a dtstart napja (12-24) ismétlődött, a `bymonthday`-t
     * senki nem nézte.
     *
     * @dataProvider karacsonyiNapok
     */
    public function testAKaracsonyiMiseABymonthdayNapjanVan(int $nap, string $datum): void {
        self::assertSame(["$datum 09:00"], $this->alkalmak($this->karacsonyi('09:00', $nap)));
    }

    /**
     * Az ES-index, az sqlite-export és az iCal nem a nyers szabályt kapja: a
     * `generateMassPeriodInstancesForYears()` a dtstart-ot az időszak kezdetére
     * igazítja, eltolással. Annak is a jó napot kell adnia.
     */
    public function testAzIdoszakhozIgazitottSzabalyIsAJoNapotAdja(): void {
        self::assertSame(['2026-12-25 07:00'], $this->alkalmak($this->karacsonyi('07:00', 25, '+01:00')));
    }

    /** A bejelentés példája: a szegedi Havas Boldogasszony-templom (1155) karácsonya. */
    public function testAHavasBoldogasszonyTemplomKaracsonya(): void {
        $alkalmak = [];
        foreach ([['07:00', 25], ['09:00', 25], ['11:00', 25], ['18:00', 25],
                  ['07:00', 26], ['09:00', 26], ['11:00', 26], ['18:00', 26],
                  ['06:00', 24], ['23:59', 24]] as [$ido, $nap]) {
            array_push($alkalmak, ...$this->alkalmak($this->karacsonyi($ido, $nap)));
        }
        sort($alkalmak);

        self::assertSame([
            '2026-12-24 06:00', '2026-12-24 23:59',
            '2026-12-25 07:00', '2026-12-25 09:00', '2026-12-25 11:00', '2026-12-25 18:00',
            '2026-12-26 07:00', '2026-12-26 09:00', '2026-12-26 11:00', '2026-12-26 18:00',
        ], $alkalmak, '24-én két mise, 25-én és 26-án négy-négy — nem tíz 24-én');
    }

    // ---- a BYDAY nélküli havi szabály többi része ------------------------------

    /** A `bymonth` szűrő: decemberi szabály novemberben és januárban nem ad alkalmat. */
    public function testABymonthSzur(): void {
        self::assertSame(['2026-12-25 10:00'], $this->alkalmak([
            'freq' => 'monthly', 'dtstart' => '2026-11-01T10:00:00',
            'until' => '2027-02-28T23:59:59', 'bymonth' => [12], 'bymonthday' => [25],
        ]));
    }

    /**
     * `bymonthday` nélkül a dtstart napja ismétlődik, és a hónapban nem létező napot
     * kihagyjuk. A régi kód a Carbon `addMonths()`-ával átcsordult (jan. 31. → márc.
     * 3.), és onnantól minden hónapban rossz napot adott.
     */
    public function testAHonapVegeNemCsordulAt(): void {
        self::assertSame(
            ['2027-01-31 08:00', '2027-03-31 08:00', '2027-05-31 08:00'],
            $this->alkalmak(['freq' => 'monthly', 'dtstart' => '2027-01-31T08:00:00',
                'until' => '2027-06-30T23:59:59'])
        );
    }

    /** A negatív nap a hónap végéről számol: -1 a hónap utolsó napja. */
    public function testANegativNapAHonapVegerolSzamol(): void {
        self::assertSame(
            ['2027-01-31 18:00', '2027-02-28 18:00', '2027-03-31 18:00'],
            $this->alkalmak(['freq' => 'monthly', 'dtstart' => '2027-01-01T18:00:00',
                'until' => '2027-03-31T23:59:59', 'bymonthday' => [-1]])
        );
    }

    /** Több nap egy hónapban: időrendben, és a `count` is időrendben vág. */
    public function testTobbNapIdorendbenEsACountIsIdorendbenVag(): void {
        self::assertSame(
            ['2027-01-10 09:00', '2027-01-20 09:00', '2027-02-10 09:00'],
            $this->alkalmak(['freq' => 'monthly', 'dtstart' => '2027-01-01T09:00:00',
                'count' => 3, 'bymonthday' => [20, 10]])
        );
    }

    /** Az első hónapban a dtstart előtti nap nem alkalom. */
    public function testADtstartElottiNapNemAlkalom(): void {
        self::assertSame(['2027-02-05 09:00'], $this->alkalmak([
            'freq' => 'monthly', 'dtstart' => '2027-01-10T09:00:00',
            'until' => '2027-02-28T23:59:59', 'bymonthday' => [5],
        ]));
    }

    // ---- a BYDAY-es havi szabály: a hónapléptetés ------------------------------

    /**
     * Az aug. 31-én induló időszak: az `addMonths()` okt. 1-jére csordult, és a
     * szeptember első pénteke kimaradt. A fejlesztői adatban két ilyen időszak 59
     * havi miséje érintett.
     */
    public function testAHonapVegerolIndulvaSemMaradKiHonap(): void {
        self::assertSame(
            ['2026-09-04 18:00', '2026-10-02 18:00', '2026-11-06 18:00'],
            $this->alkalmak(['freq' => 'monthly', 'dtstart' => '2026-08-31T18:00:00+02:00',
                'until' => '2026-11-29T23:59:59', 'byweekday' => ['FR'], 'bysetpos' => 1])
        );
    }

    /**
     * Nyári eltolással (+02:00) induló szabály: a nov. 1. 00:00+02:00 Budapesten még
     * okt. 31. 23:00, ezért az október kétszer került sorra (kétszer ugyanaz a mise),
     * a november pedig kimaradt.
     */
    public function testAzOsziOraatallitasnalSemDuplazSemKihagy(): void {
        self::assertSame(
            ['2026-10-04 10:00', '2026-11-01 10:00', '2026-12-06 10:00'],
            $this->alkalmak(['freq' => 'monthly', 'dtstart' => '2026-10-03T10:00:00+02:00',
                'until' => '2026-12-31T23:59:59', 'byweekday' => ['SU'], 'bysetpos' => 1])
        );
    }

    /** A `bymonth` a BYDAY-es ágban is szűr. */
    public function testABymonthABydayesAgbanIsSzur(): void {
        self::assertSame(['2026-12-06 10:00'], $this->alkalmak([
            'freq' => 'monthly', 'dtstart' => '2026-01-01T10:00:00', 'until' => '2026-12-31T23:59:59',
            'bymonth' => 12, 'byweekday' => ['SU'], 'bysetpos' => 1,
        ]));
    }

    // ---- éves szabály skalár értékekkel -----------------------------------------

    /** A skalár `bymonth` és `bymonthday` az éves ágat sem töri el. */
    public function testAzEvesSzabalySkalarErtekekkel(): void {
        self::assertSame(['2026-12-25 09:00'], $this->alkalmak([
            'freq' => 'yearly', 'dtstart' => '2026-01-01T09:00:00', 'until' => '2026-12-31T23:59:59',
            'bymonth' => 12, 'bymonthday' => 25,
        ]));
    }

    // ---- óraátállítás ------------------------------------------------------------

    /**
     * 2027 húsvétvasárnapja (márc. 28.) az óraátállítás napja. A húsvéti időszak
     * téli eltolással indul (`+01:00`), és a szerver eddig minden húsvéti misét egy
     * órával később adott ki (8 helyett 9-kor).
     */
    public function testAzOraatallitasNapjanIsAFaliorasIdoMarad(): void {
        self::assertSame(['2027-03-28 08:00'], $this->alkalmak([
            'freq' => 'weekly', 'dtstart' => '2027-03-25T08:00:00+01:00',
            'until' => '2027-03-29T23:59:59', 'byweekday' => ['SU'],
        ]));
    }

    /** Más zónájú templom (télen rögzített +02:00) időpontja nem mozdul. */
    public function testMasZonajuTemplomIdopontjaNemMozdul(): void {
        // 07:00 Bukarestben = 06:00 Budapesten — mint eddig.
        self::assertSame(['2026-12-25 06:00'], $this->alkalmak([
            'freq' => 'monthly', 'dtstart' => '2026-12-24T07:00:00+02:00',
            'until' => '2026-12-26T23:59:59', 'bymonth' => 12, 'bymonthday' => [25],
        ]));
    }

    // ---- a kimenet: halmaz, időrendben ------------------------------------------

    /**
     * A naptár néha kétszer menti ugyanazt a napot (`['WE', 'WE']`). A BYDAY halmaz:
     * az rrule.js egyszer adja az alkalmat, a szerver eddig kétszer.
     */
    public function testADuplanMentettNapEgyszerAdAlkalmat(): void {
        self::assertSame(['2027-01-06 17:00', '2027-01-13 17:00'], $this->alkalmak([
            'freq' => 'weekly', 'dtstart' => '2027-01-01T17:00:00', 'until' => '2027-01-14T23:59:59',
            'byweekday' => ['WE', 'WE'],
        ]));
    }

    /**
     * Időrendben, mint az rrule.js. A heti ág a felsorolás sorrendjében gyűjtött
     * (`['SU', 'TU']` → előbb a vasárnap), az iCal és a templomoldal pedig a lista
     * első elemét veszi kezdetnek.
     */
    public function testAzAlkalmakIdorendbenJonnek(): void {
        self::assertSame(['2025-07-01 18:00', '2025-07-06 18:00'], $this->alkalmak([
            'freq' => 'weekly', 'dtstart' => '2025-06-30T18:00:00', 'until' => '2025-07-06T23:59:59',
            'byweekday' => ['SU', 'TU'],
        ]));
    }
}
