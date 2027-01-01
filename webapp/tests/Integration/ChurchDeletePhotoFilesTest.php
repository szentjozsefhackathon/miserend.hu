<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/JpegFixture.php';

/**
 * #947: a templom törlése a képeit soronként, a Photo::delete()-en át törli.
 *
 * Eddig itt `$this->photos()->delete()` állt: tömeges törlés, ami a Photo::delete()-et
 * kihagyja. A sorok eltűntek, a képfájlok a lemezen és a nyilvános címükön maradtak.
 *
 * A Church::delete() a valódi képkönyvtárral dolgozik (kepek/templomok), ezért a teszt is
 * ott, egy most létrehozott templom könyvtárában fut, és utána eltakarít. Ahol a
 * képkönyvtár nem írható, kimarad — a CI-ban várhatóan ez a helyzet: ott a checkout a
 * futtató felhasználóé, a konténer pedig www-data-ként fut.
 */
final class ChurchDeletePhotoFilesTest extends TestCase {

    private int $churchId = 0;
    private string $konyvtar = '';

    protected function setUp(): void {
        $gyoker = (new \Eloquent\Photo())->pathToPhotos;
        if (!is_dir($gyoker) || !is_writable($gyoker)) {
            self::markTestSkipped('a képkönyvtár nem írható: ' . $gyoker);
        }

        DB::beginTransaction();
        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'Templomtörlés teszt 947', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);

        // Az új azonosítónak még nem lehet könyvtára: ha mégis van, nem a miénk, nem nyúlunk hozzá.
        $konyvtar = $gyoker . '/' . $this->churchId;
        if (file_exists($konyvtar)) {
            self::markTestSkipped('a templom könyvtára már létezik: ' . $konyvtar);
        }
        $this->konyvtar = $konyvtar;
        mkdir($this->konyvtar . '/kicsi', 0775, true);
    }

    protected function tearDown(): void {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($this->konyvtar !== '') {
            $this->torol($this->konyvtar);
        }
    }

    public function testDeletingAChurchRemovesItsPhotoFiles(): void {
        foreach (['egy.jpg', 'ketto.jpg'] as $nev) {
            file_put_contents($this->konyvtar . '/' . $nev, JpegFixture::negyszinu(40, 20));
            file_put_contents($this->konyvtar . '/kicsi/' . $nev, JpegFixture::negyszinu(20, 10));
            DB::table('photos')->insert([
                'church_id' => $this->churchId, 'filename' => $nev, 'title' => $nev, 'flag' => 'n', 'weight' => 0,
            ]);
        }

        \Eloquent\Church::find($this->churchId)->delete();

        self::assertSame(0, DB::table('photos')->where('church_id', $this->churchId)->count());
        foreach (['egy.jpg', 'ketto.jpg'] as $nev) {
            self::assertFileDoesNotExist($this->konyvtar . '/' . $nev);
            self::assertFileDoesNotExist($this->konyvtar . '/kicsi/' . $nev);
        }
    }

    private function torol(string $ut): void {
        if (!is_dir($ut)) {
            return;
        }
        foreach (scandir($ut) as $bejegyzes) {
            if ($bejegyzes === '.' || $bejegyzes === '..') continue;
            $teljes = $ut . '/' . $bejegyzes;
            is_dir($teljes) ? $this->torol($teljes) : @unlink($teljes);
        }
        @rmdir($ut);
    }
}
