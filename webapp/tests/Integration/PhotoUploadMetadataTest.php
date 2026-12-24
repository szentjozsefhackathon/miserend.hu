<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/JpegFixture.php';
require_once __DIR__ . '/../Support/TesztKepkonyvtarPhoto.php';

/**
 * #945/#947: a feltöltés teljes útja — fájl a lemezen, sor az adatbázisban.
 *
 * Eddig az 1200×800-nál kisebb kép bájtra pontosan került ki a nyilvános címére, minden
 * metaadatával (GPS-szel együtt), a bélyegképe viszont oldalra fordult. A nagyobb kép
 * újrakódolva, de oldalra fordulva került ki. Az adatbázisba mindkét esetben fekvő méret
 * került, és a törölt kép fájlja a lemezen maradt.
 *
 * A képkönyvtár ideiglenes (TesztKepkonyvtarPhoto): a valódi `kepek/` fához nem nyúlunk.
 */
final class PhotoUploadMetadataTest extends TestCase {

    private string $gyoker;
    private int $churchId;

    protected function setUp(): void {
        DB::beginTransaction();

        // A `photos.church_id` idegen kulcs, tehát kell egy valódi templom-sor.
        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'Képmetaadat teszt', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);

        $this->gyoker = sys_get_temp_dir() . '/miserend-kepek-' . bin2hex(random_bytes(6));
        mkdir($this->gyoker, 0775, true);
        TesztKepkonyvtarPhoto::$gyoker = $this->gyoker;

        // A Photo::uploadFile() ezt megköveteli.
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }

    protected function tearDown(): void {
        DB::rollBack();
        $this->torol($this->gyoker);
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    }

    /**
     * A LÉNYEG: a kis, álló telefonos kép (6-os tájolás, GPS) állva és metaadat nélkül
     * kerül ki — a nagy kép és a bélyegkép is —, az adatbázisba pedig álló méret.
     */
    public function testSmallPortraitPhoneJpegIsStoredUprightWithoutMetadata(): void {
        $photo = $this->feltolt(JpegFixture::exiffel(JpegFixture::negyszinu(400, 200), 6));

        [$nagy, $kicsi] = $this->fajlok($photo);
        self::assertSame([200, 400], array_slice(getimagesize($nagy), 0, 2));
        self::assertSame('BRWG', JpegFixture::sarkok($nagy));
        self::assertSame([60, 120], array_slice(getimagesize($kicsi), 0, 2));
        self::assertSame('BRWG', JpegFixture::sarkok($kicsi));

        foreach ([$nagy, $kicsi] as $fajl) {
            $tartalom = file_get_contents($fajl);
            self::assertStringNotContainsString("Exif\0\0", $tartalom, basename(dirname($fajl)));
            self::assertStringNotContainsString(JpegFixture::JELZO, $tartalom, basename(dirname($fajl)));
            self::assertFalse(\PhotoMetadata::szennyezett(\PhotoMetadata::vizsgal($fajl)));
        }

        $sor = DB::table('photos')->find($photo->id);
        self::assertSame([200, 400], [(int) $sor->width, (int) $sor->height]);
    }

    /** A nagy, álló kép 1200 pontra kicsinyítve, állva kerül ki; az adatbázisban az eredeti, álló méret. */
    public function testLargePortraitIsDownscaledUpright(): void {
        $photo = $this->feltolt(JpegFixture::exiffel(JpegFixture::negyszinu(1600, 1200, 85), 6));

        [$nagy, $kicsi] = $this->fajlok($photo);
        self::assertSame([900, 1200], array_slice(getimagesize($nagy), 0, 2));
        self::assertSame('BRWG', JpegFixture::sarkok($nagy));
        self::assertSame([90, 120], array_slice(getimagesize($kicsi), 0, 2));
        self::assertSame('BRWG', JpegFixture::sarkok($kicsi));

        $sor = DB::table('photos')->find($photo->id);
        self::assertSame([1200, 1600], [(int) $sor->width, (int) $sor->height]);
    }

    /** A jelző nélküli kép mérete és iránya nem változik. */
    public function testPlainJpegKeepsItsSizeAndOrientation(): void {
        $photo = $this->feltolt(JpegFixture::xmpIptcMegjegyzessel(JpegFixture::negyszinu(300, 200)));

        [$nagy] = $this->fajlok($photo);
        self::assertSame([300, 200], array_slice(getimagesize($nagy), 0, 2));
        self::assertSame('RGBW', JpegFixture::sarkok($nagy));
        self::assertStringNotContainsString(JpegFixture::JELZO, file_get_contents($nagy),
            'az XMP, az IPTC és a megjegyzés sem maradhat kint');
    }

    /**
     * A memóriába nem férő képet a mozgatás ELŐTT utasítjuk el: a memóriahiba nem kivétel,
     * az eredeti fájl a metaadataival együtt a nyilvános könyvtárban maradna.
     */
    public function testTooLargeImageIsRefusedBeforeItGetsPublic(): void {
        // Csak a fejléc óriási: a getimagesize() ennyit olvas, dekódolni nem kell.
        $ihdr = 'IHDR' . pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));

        try {
            $this->feltolt($png);
            self::fail('Az óriási képet el kellett volna utasítani.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Exception $e) {
            self::assertStringContainsString('20000×20000', $e->getMessage());
        }
        self::assertSame([], glob($this->gyoker . '/' . $this->churchId . '/*.*') ?: []);
        self::assertSame(0, DB::table('photos')->where('church_id', $this->churchId)->count());
    }

    /** A szokásos telefonos képek (12 MP) a 128 MB-os alapkorlátba is beleférnek. */
    public function testOrdinaryPhonePhotosFitTheDefaultLimit(): void {
        self::assertLessThan(100 * 1024 * 1024, \Eloquent\Photo::memoriaIgeny(4000, 3000));
        self::assertLessThan(ini_parse_quantity(\Eloquent\Photo::FELTOLTES_MEMORIA), \Eloquent\Photo::memoriaIgeny(8160, 6120));
    }

    /** A LÉNYEG (#947): a törölt kép mindkét fájlja eltűnik a lemezről. */
    public function testDeleteRemovesBothFiles(): void {
        $photo = $this->feltolt(JpegFixture::negyszinu(300, 200));
        [$nagy, $kicsi] = $this->fajlok($photo);

        $photo->delete();

        self::assertFileDoesNotExist($nagy);
        self::assertFileDoesNotExist($kicsi);
        self::assertNull(DB::table('photos')->find($photo->id));
    }

    /** Amire még másik sor hivatkozik, az a fájl marad (a régi adatban nyolc ilyen pár van). */
    public function testDeleteKeepsAFileThatAnotherRowStillUses(): void {
        $photo = $this->feltolt(JpegFixture::negyszinu(300, 200));
        [$nagy, $kicsi] = $this->fajlok($photo);
        DB::table('photos')->insert([
            'church_id' => $this->churchId, 'filename' => $photo->filename,
            'title' => 'ugyanaz a fájl', 'flag' => 'n', 'weight' => 0,
        ]);

        $photo->delete();

        self::assertFileExists($nagy);
        self::assertFileExists($kicsi);
    }

    /**
     * A `filename` oszlop illesztése kis- és nagybetűre, ékezetre érzéketlen. A régi adatban
     * öt templom+fájlnév pár csak a betű méretében tér el (pl. `veroce2.jpg` és
     * `veroce2.JPG`): ezek külön fájlok, mégis „ugyanannak" látszottak, és a törölt kép
     * fájlja a nyilvános címén maradt.
     */
    public function testDeleteRemovesAFileThatDiffersFromAnotherOnlyInCaseOrAccent(): void {
        $konyvtar = $this->gyoker . '/' . $this->churchId;
        mkdir($konyvtar . '/kicsi', 0775, true);
        $idk = [];
        foreach (['kep.jpg', 'KEP.jpg', 'kép.jpg'] as $nev) {
            file_put_contents($konyvtar . '/' . $nev, JpegFixture::negyszinu(40, 20));
            file_put_contents($konyvtar . '/kicsi/' . $nev, JpegFixture::negyszinu(20, 10));
            $idk[$nev] = (int) DB::table('photos')->insertGetId([
                'church_id' => $this->churchId, 'filename' => $nev, 'title' => $nev, 'flag' => 'n', 'weight' => 0,
            ]);
        }

        TesztKepkonyvtarPhoto::find($idk['KEP.jpg'])->delete();
        TesztKepkonyvtarPhoto::find($idk['kép.jpg'])->delete();

        foreach (['KEP.jpg', 'kép.jpg'] as $nev) {
            self::assertFileDoesNotExist($konyvtar . '/' . $nev);
            self::assertFileDoesNotExist($konyvtar . '/kicsi/' . $nev);
        }
        self::assertFileExists($konyvtar . '/kep.jpg', 'a megmaradt sor fájlja');
        self::assertFileExists($konyvtar . '/kicsi/kep.jpg');
    }

    private function feltolt(string $tartalom): \Eloquent\Photo {
        $forras = JpegFixture::fajlba($tartalom);

        $photo = new TesztKepkonyvtarPhoto();
        $photo->church_id = $this->churchId;
        // #946: a jóváhagyott kép útja; a függőét a PhotoApprovalTest méri.
        $photo->status = \Eloquent\Photo::JOVAHAGYOTT;
        $photo->flag = 'n';
        $photo->weight = 0;

        try {
            $photo->uploadFile([
                'name'     => 'IMG_0001.jpg',
                'type'     => 'image/jpeg',
                'size'     => filesize($forras),
                'error'    => UPLOAD_ERR_OK,
                'tmp_name' => $forras,
            ]);
        } finally {
            if (is_file($forras)) @unlink($forras);
        }

        return $photo;
    }

    /** @return array{0:string,1:string} a nagy kép és a bélyegkép útja */
    private function fajlok(\Eloquent\Photo $photo): array {
        $konyvtar = $this->gyoker . '/' . $this->churchId;
        return [$konyvtar . '/' . $photo->filename, $konyvtar . '/kicsi/' . $photo->filename];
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
