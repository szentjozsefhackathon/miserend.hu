<?php

use PHPUnit\Framework\TestCase;

/**
 * Az iCal EXDATE-je az elmaradó alkalom kezdetére mutat, helyi időben.
 *
 * Eddig a kivételnap UTC-éjfélként ment ki a budapesti zóna címkéjével
 * (`20261224T230000`), és a naptárprogram semmit nem hagyott ki: a hétköznapi mise
 * karácsonykor is ott állt a karácsonyiak mellett.
 */
final class IcalExdateTest extends TestCase {

    public function testAKivetelnapAMiseKezdeteHelyiIdoben(): void {
        self::assertSame(['20261224T180000', '20261225T180000'],
            \Html\Church\Ical::exdateValues(['2026-12-24', '2026-12-25'], '2026-01-01T18:00:00+01:00'));
    }

    /** A zóna címkéje miatt nyáron is a falióra számít, nem a téli eltolás. */
    public function testNyaronIsAFaliorasIdo(): void {
        self::assertSame(['20260705T180000'],
            \Html\Church\Ical::exdateValues(['2026-07-05'], '2026-01-01T18:00:00+01:00'));
    }

    /** A nyári eltolással mentett kezdés is a helyi időt adja. */
    public function testANyariEltolasuKezdes(): void {
        self::assertSame(['20261101T100000'],
            \Html\Church\Ical::exdateValues(['2026-11-01'], '2026-10-03T10:00:00+02:00'));
    }

    /** Időponttal érkező kivételnél a budapesti nap számít (UTC 23:00 = másnap). */
    public function testAzUtcIdopontABudapestiNapra(): void {
        self::assertSame(['20261225T070000'],
            \Html\Church\Ical::exdateValues(['2026-12-24T23:00:00Z'], '2026-12-24T07:00:00+01:00'));
    }
}
