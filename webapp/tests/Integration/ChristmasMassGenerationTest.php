<?php

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * #950: a karácsonyi misék a valódi generálási úton is a saját napjukra kerülnek.
 *
 * A v4 API (Elasticsearch), az sqlite-export és az iCal nem a nyers szabályt bontja
 * ki, hanem a `generateMassPeriodInstancesForYears()` kimenetét, amelyben a dtstart
 * az időszak kezdetéhez (12-24) van igazítva. Ez a teszt ezt az utat méri, a
 * törzsadat Karácsony időszakán (period_id 22).
 */
final class ChristmasMassGenerationTest extends TestCase {

    private const KARACSONY = 22;

    private int $churchId;

    protected function setUp(): void {
        parent::setUp();

        $van = DB::table('cal_generated_periods')
            ->where('period_id', self::KARACSONY)
            ->whereYear('start_date', 2026)
            ->exists();
        if (!$van) {
            self::markTestSkipped('Nincs 2026-os Karácsony időszak a törzsadatban.');
        }

        DB::beginTransaction();

        $minta = (array) DB::table('templomok')->where('ok', 'i')->first();
        $this->churchId = szabadTemplomId();
        $minta['id'] = $this->churchId;
        $minta['nev'] = 'Karácsonyi próbatemplom';
        DB::table('templomok')->insert($minta);
    }

    protected function tearDown(): void {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    /** Karácsonyi mise, ahogy a naptár menti (`SpecialType.CHRISTMAS`). */
    private function karacsonyiMise(string $ido, int $nap): \Eloquent\CalMass {
        $mise = new \Eloquent\CalMass();
        $mise->church_id = $this->churchId;
        $mise->period_id = self::KARACSONY;
        $mise->title = 'Szentmise';
        $mise->types = [];
        $mise->rite = 'ROMAN_CATHOLIC';
        $mise->start_date = "2026-12-24T{$ido}:00";
        $mise->duration = ['hours' => 1];
        $mise->lang = 'hu';
        $mise->comment = '';
        $mise->rrule = [
            'dtstart' => "2026-12-24T{$ido}:00",
            'until' => '2026-12-26T23:59:59',
            'freq' => 'monthly',
            'bymonth' => 12,
            'bymonthday' => [$nap],
        ];
        $mise->save();

        return $mise;
    }

    /** @return string[] a 2026-os előfordulások 'Y-m-d H:i' alakban */
    private function alkalmak(\Eloquent\CalMass $mise): array {
        $alkalmak = [];
        foreach (\Eloquent\CalMass::generateMassPeriodInstancesForYears([$mise], [], [2026]) as $peldany) {
            foreach ((new \SimpleRRule($peldany['rrule']))->getOccurrences() as $alkalom) {
                $alkalmak[] = $alkalom->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i');
            }
        }
        sort($alkalmak);

        return $alkalmak;
    }

    public function testASzentestiMiseSzentestereKerul(): void {
        self::assertSame(['2026-12-24 23:59'], $this->alkalmak($this->karacsonyiMise('23:59', 24)));
    }

    public function testAKaracsonyiMiseKaracsonyNapjaraKerul(): void {
        self::assertSame(['2026-12-25 09:00'], $this->alkalmak($this->karacsonyiMise('09:00', 25)),
            'eddig 2026-12-24 09:00 lett belőle');
    }

    public function testAKaracsonyMasnapjiMiseMasnapraKerul(): void {
        self::assertSame(['2026-12-26 18:00'], $this->alkalmak($this->karacsonyiMise('18:00', 26)),
            'eddig 2026-12-24 18:00 lett belőle');
    }
}
