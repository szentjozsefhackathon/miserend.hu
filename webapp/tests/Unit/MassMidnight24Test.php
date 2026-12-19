<?php

use PHPUnit\Framework\TestCase;

/**
 * #958: a 24:00-ra mentett éjféli mise egy nappal korábban jelent meg.
 *
 * Két karácsonyi mise kezdete a fejlesztői adatban `2026-12-24T24:00:00`, a napja
 * `bymonthday [24]` (100580, 107955). A régi `misek.ido` TIME mezőből jöttek, az átállás
 * szó szerint fűzte az időszak kezdetéhez. A PHP és a böngésző a 24:00-t a következő nap
 * 00:00-jának olvassa, a szabály napja viszont 24-e maradt: a szerver dec. 24. 00:00-ra
 * tette (a 23-áról 24-ére virradó éjjel), a szerkesztő naptára sehova.
 *
 * A helyesen rögzített éjféli mise alakja: 00:00, `bymonthday [25]` (115349).
 */
class MassMidnight24Test extends TestCase {

    /** A két élesen talált sor alakja. */
    private const HIBAS_SOR = [
        'period_id' => 22,
        'start_date' => '2026-12-24T24:00:00',
        'rrule' => ['freq' => 'monthly', 'until' => '2026-12-26T23:59:59', 'bymonth' => 12,
                    'dtstart' => '2026-12-24T24:00:00', 'bymonthday' => [24]],
    ];

    /** @dataProvider ora24Ertekek */
    public function testAMentesElutasitjaA24OrasKezdest(string $ertek): void {
        $ok = \Eloquent\CalMass::invalidDateTimeReason(['start_date' => $ertek]);

        $this->assertNotNull($ok, "Ezt el kellett volna utasítani: $ertek");
        $this->assertStringContainsString($ertek, $ok, 'A hibaüzenet mondja meg, mi a rossz érték.');
        $this->assertStringContainsString('következő nap 00:00', $ok, 'A hibaüzenet mondja meg, mit kell helyette.');
    }

    public static function ora24Ertekek(): array {
        return [
            'az élesen talált érték' => ['2026-12-24T24:00:00'],
            'másodperc nélkül' => ['2026-12-24T24:00'],
            'szóközzel' => ['2026-12-24 24:00:00'],
            // A PHP ezt is átfordítja (dec. 25. 00:30), tehát ugyanúgy félreolvasható.
            '24:30' => ['2026-12-24T24:30:00'],
            'zónával' => ['2026-12-24T24:00:00+01:00'],
        ];
    }

    /** Ugyanez a szabály dtstart-jában és until-jában. */
    public function testAzIsmetlodesDtstartjaSemLehet24Oras(): void {
        $ok = \Eloquent\CalMass::invalidDateTimeReason([
            'start_date' => '2026-12-24T00:00:00',
            'rrule' => ['freq' => 'monthly', 'dtstart' => '2026-12-24T24:00:00', 'bymonth' => 12, 'bymonthday' => [24]],
        ]);

        $this->assertNotNull($ok);
        $this->assertStringContainsString('dtstart', $ok);
    }

    public function testAzIsmetlodesUntiljaSemLehet24Oras(): void {
        $ok = \Eloquent\CalMass::invalidDateTimeReason([
            'start_date' => '2026-12-24T00:00:00',
            'rrule' => ['freq' => 'monthly', 'dtstart' => '2026-12-24T00:00:00', 'until' => '2026-12-26T24:00:00'],
        ]);

        $this->assertNotNull($ok);
        $this->assertStringContainsString('until', $ok);
    }

    /** A szerkesztő JSON-sztringként is küldheti a szabályt; az élesen talált sor teljes egészében. */
    public function testAzElesenTalaltSorNemMenthetoUjra(): void {
        $sor = self::HIBAS_SOR;
        $sor['rrule'] = json_encode($sor['rrule']);

        $this->assertNotNull(\Eloquent\CalMass::invalidDateTimeReason($sor));
    }

    /** @dataProvider helyesEjfelek */
    public function testAHelyesEjfeliMiseAtmegy(array $sor): void {
        $this->assertNull(\Eloquent\CalMass::invalidDateTimeReason($sor));
    }

    public static function helyesEjfelek(): array {
        return [
            // 115349: így rögzítik helyesen a szentesti éjféli misét.
            'dec. 24-i időszak-kezdet, 00:00, 25-e' => [[
                'start_date' => '2026-12-24T00:00:00',
                'rrule' => ['freq' => 'monthly', 'until' => '2026-12-26T23:59', 'bymonth' => 12,
                            'dtstart' => '2026-12-24T00:00:00', 'bymonthday' => [25]],
            ]],
            'a migrált alak' => [[
                'start_date' => '2026-12-25T00:00:00',
                'rrule' => ['freq' => 'monthly', 'until' => '2026-12-26T23:59:59', 'bymonth' => 12,
                            'dtstart' => '2026-12-25T00:00:00', 'bymonthday' => [25]],
            ]],
            'nap vége előtt egy perccel' => [['start_date' => '2026-12-24T23:59:00']],
            // A „24" máshol nem gond: perc, nap.
            'perc 24' => [['start_date' => '2026-12-24T10:24:00']],
        ];
    }

    /* --- az átírás (a generálás és a migráció közös szabálya) --- */

    public function testAKaracsonyiSor24OrajaAKovetkezoNap00Oraja(): void {
        $atirt = \Eloquent\CalMass::midnight24ToNextDay(self::HIBAS_SOR);

        $this->assertSame('2026-12-25T00:00:00', $atirt['start_date']);
        $this->assertSame([
            'freq' => 'monthly', 'until' => '2026-12-26T23:59:59', 'bymonth' => 12,
            'dtstart' => '2026-12-25T00:00:00', 'bymonthday' => [25],
        ], $atirt['rrule'], 'Csak a dtstart és a nap változik, a többi mező marad.');
    }

    public function testA25iEjfel26aLesz(): void {
        $sor = self::HIBAS_SOR;
        $sor['rrule']['bymonthday'] = [25];

        $this->assertSame([26], \Eloquent\CalMass::midnight24ToNextDay($sor)['rrule']['bymonthday']);
    }

    /** A JSON-sztring alakot is érti, ahogy a mentés is. */
    public function testJsonSztringkentErkezoSzabaly(): void {
        $sor = self::HIBAS_SOR;
        $sor['rrule'] = json_encode($sor['rrule']);

        $this->assertSame([25], \Eloquent\CalMass::midnight24ToNextDay($sor)['rrule']['bymonthday']);
    }

    /** Az egyszeri alkalomnál csak a dátum lép — év végén az év is. */
    public function testEgyszeriAlkalomEvValtassal(): void {
        $atirt = \Eloquent\CalMass::midnight24ToNextDay([
            'period_id' => null,
            'start_date' => '2026-12-31T24:00:00',
            'rrule' => ['freq' => 'daily', 'count' => 1, 'dtstart' => '2026-12-31T24:00:00'],
        ]);

        $this->assertSame('2027-01-01T00:00:00', $atirt['start_date']);
        $this->assertSame(['freq' => 'daily', 'count' => 1, 'dtstart' => '2027-01-01T00:00:00'], $atirt['rrule']);
    }

    public function testSzabalyNelkuliEgyszeriAlkalom(): void {
        $atirt = \Eloquent\CalMass::midnight24ToNextDay(['period_id' => null, 'start_date' => '2026-02-28T24:00']);

        $this->assertSame('2026-03-01T00:00:00', $atirt['start_date']);
        $this->assertNull($atirt['rrule']);
    }

    /**
     * A helyes adatot nem mozdítja: ami nem 24 órás, azon nincs mit átírni.
     *
     * @dataProvider nemIrhatoAt
     */
    public function testAmitNemIrAt(array $sor): void {
        $this->assertNull(\Eloquent\CalMass::midnight24ToNextDay($sor));
    }

    public static function nemIrhatoAt(): array {
        $hibas = self::HIBAS_SOR;
        $heti = $hibas;
        $heti['rrule'] = ['freq' => 'weekly', 'until' => '2026-12-26T23:59:59', 'dtstart' => '2026-12-24T24:00:00', 'byweekday' => ['SA']];
        $honapElso = $hibas;
        $honapElso['rrule'] = ['freq' => 'monthly', 'until' => '2026-12-31T23:59:59', 'dtstart' => '2026-12-01T24:00:00', 'bysetpos' => 1, 'byweekday' => ['SA']];
        $honapElso['start_date'] = '2026-12-01T24:00:00';
        $dec26 = $hibas;
        $dec26['rrule']['bymonthday'] = [26];
        $zonas = $hibas;
        $zonas['rrule']['dtstart'] = '2026-12-24T24:00:00+01:00';
        $ellentmondo = $hibas;
        $ellentmondo['start_date'] = '2026-12-24T00:00:00';
        $idoszakosEgyszeri = $hibas;
        $idoszakosEgyszeri['rrule'] = ['freq' => 'daily', 'count' => 1, 'dtstart' => '2026-12-24T24:00:00'];
        $tobbMezo = $hibas;
        $tobbMezo['rrule']['interval'] = 1;

        return [
            '115349, a helyes éjféli mise' => [[
                'period_id' => 22,
                'start_date' => '2026-12-24T00:00:00',
                'rrule' => ['freq' => 'monthly', 'until' => '2026-12-26T23:59', 'bymonth' => 12,
                            'dtstart' => '2026-12-24T00:00:00', 'bymonthday' => [25]],
            ]],
            'közönséges heti mise' => [[
                'period_id' => 10,
                'start_date' => '2026-01-01T18:00:00',
                'rrule' => ['freq' => 'weekly', 'dtstart' => '2026-01-01T18:00:00', 'byweekday' => ['SU']],
            ]],
            // Az időszak utolsó szombatja után a vasárnap már kívül esne.
            'heti szombat 24:00' => [$heti],
            // A hónap első szombatja utáni nap nem mindig a hónap első vasárnapja.
            'hónap első szombatja 24:00' => [$honapElso],
            // Dec. 27. a Karácsony időszakon kívül van, a napválasztó sem kínálja.
            'dec. 26. 24:00' => [$dec26],
            'zónás dtstart' => [$zonas],
            'a kezdés és a dtstart ellentmond' => [$ellentmondo],
            'időszakhoz kötött egynapos szabály' => [$idoszakosEgyszeri],
            // Pontosan a karácsonyi mezők kellenek; a migráció is a mezők számát nézi.
            'karácsonyi szabály még egy mezővel' => [$tobbMezo],
        ];
    }

    /* --- a javaslatok útja --- */

    /** A javaslat elfogadáskor szó szerint íródik ki: a beküldésnél ugyanaz a határ kell. */
    public function testAJavaslatban24OrasKezdesNemMehetAt(): void {
        $hiba = \Html\Ajax\Calendar\Suggestions::invalidDateTimeIn([
            ['massState' => 'DELETED', 'massId' => 1, 'changes' => []],
            ['massState' => 'NEW', 'changes' => [
                'title' => 'Éjféli mise',
                'startDate' => '2026-12-24T24:00:00',
                'rrule' => ['freq' => 'monthly', 'bymonth' => 12, 'dtstart' => '2026-12-24T24:00:00', 'bymonthday' => [24]],
            ]],
        ]);

        $this->assertNotNull($hiba);
        $this->assertStringContainsString('Éjféli mise', $hiba);
        $this->assertStringContainsString('következő nap 00:00', $hiba);
    }

    /** A MODIFIED csak a változott mezőket hozza; ami hiányzik, azt nem kifogásoljuk. */
    public function testAReszlegesModositasAtmegy(): void {
        $this->assertNull(\Html\Ajax\Calendar\Suggestions::invalidDateTimeIn([
            ['massState' => 'MODIFIED', 'massId' => 5, 'changes' => ['title' => 'Igeliturgia']],
            ['massState' => 'NEW', 'changes' => [
                'title' => 'Éjféli mise',
                'startDate' => '2026-12-24T00:00:00',
                'rrule' => ['freq' => 'monthly', 'bymonth' => 12, 'dtstart' => '2026-12-24T00:00:00', 'bymonthday' => [25]],
            ]],
        ]));
    }

    /** A NaN ugyanígy megáll itt — eddig a javaslat útján átjutott. */
    public function testAJavaslatbanNaNSemMehetAt(): void {
        $this->assertNotNull(\Html\Ajax\Calendar\Suggestions::invalidDateTimeIn([
            ['massState' => 'NEW', 'changes' => ['startDate' => '2026-01-01TNaN:NaN:NaN']],
        ]));
    }
}
