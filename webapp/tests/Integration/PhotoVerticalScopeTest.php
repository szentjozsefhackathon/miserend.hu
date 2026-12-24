<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

/**
 * A `Photo::vertical()` csak az álló képeket adja.
 *
 * Eddig a feltétel `height > 'width'` volt: a „width" szövegként ment le, az adatbázis
 * 0-ra alakította, így minden méretes kép átment rajta. A nyitólap véletlen képe
 * (Html\Home: big()->vertical()) emiatt nagyjából minden második alkalommal fekvő volt.
 *
 * Tranzakcióban fut, saját templom-sorral.
 */
final class PhotoVerticalScopeTest extends TestCase {

    private int $churchId;

    protected function setUp(): void {
        DB::beginTransaction();

        // A `photos.church_id` idegen kulcs, tehát kell egy valódi templom-sor.
        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'Álló kép teszt', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();
    }

    public function testOnlyPortraitPhotosAreVertical(): void {
        $allo = $this->kep(600, 800);
        $this->kep(800, 600);     // fekvő
        $this->kep(700, 700);     // négyzet
        $this->kep(null, null);   // méret nélküli

        self::assertSame([$allo], $this->idk(\Eloquent\Photo::vertical()));
    }

    /** A nyitólap lekérdezése (Html\Home) fekvő képet nem választhat. */
    public function testTheHomePageQueryPicksOnlyPortraitPhotos(): void {
        $allo = $this->kep(900, 1200);
        $this->kep(1200, 900);

        self::assertSame([$allo], $this->idk(\Eloquent\Photo::big()->vertical()->where('flag', 'i')));
    }

    private function kep(?int $szelesseg, ?int $magassag): int {
        return (int) DB::table('photos')->insertGetId([
            'church_id' => $this->churchId,
            'filename' => bin2hex(random_bytes(5)) . '.jpg',
            'title' => '',
            'flag' => 'i',
            'weight' => 0,
            'width' => $szelesseg,
            'height' => $magassag,
        ]);
    }

    /** @return int[] */
    private function idk($lekerdezes): array {
        return $lekerdezes->where('church_id', $this->churchId)->orderBy('id')
            ->pluck('id')->map(fn($id) => (int) $id)->all();
    }
}
