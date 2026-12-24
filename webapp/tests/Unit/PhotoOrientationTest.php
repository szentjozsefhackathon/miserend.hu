<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/JpegFixture.php';

/**
 * #945: az álló telefonos kép fekvőként jelent meg; #947: a kép metaadatai kint maradtak.
 *
 * A telefon az álló képet fekvő pixelekkel és egy EXIF-tájolásjelzővel menti. A GD a
 * jelzőt nem olvassa, és újrakódoláskor nem is írja vissza: eddig minden újrakódolás
 * véglegesen oldalra fordította a képet. Itt a tájolás kiolvasását, alkalmazását és a
 * kimenet metaadat-mentességét mérjük — adatbázis és képkönyvtár nélkül.
 */
final class PhotoOrientationTest extends TestCase {

    private array $fajlok = [];

    protected function tearDown(): void {
        foreach ($this->fajlok as $fajl) {
            if (is_file($fajl)) @unlink($fajl);
        }
        $this->fajlok = [];
    }

    public static function tajolasok(): array {
        $sorok = [];
        foreach (JpegFixture::ALLO_SARKOK as $tajolas => $sarkok) {
            $sorok["tájolás $tajolas"] = [$tajolas, $sarkok];
        }
        return $sorok;
    }

    /**
     * Az olvasó mindkét bájtsorrendben. Feltöltéskor és a tisztítóban is ez dönt, minden
     * környezetben ugyanúgy.
     *
     * @dataProvider tajolasok
     */
    public function testTheReaderReadsEveryOrientation(int $tajolas): void {
        foreach (['MM', 'II'] as $bajtsorrend) {
            $ut = $this->fajl(JpegFixture::exiffel(JpegFixture::negyszinu(40, 20), $tajolas, JpegFixture::JELZO, $bajtsorrend));

            self::assertSame($tajolas, \PhotoMetadata::orientation($ut), "bájtsorrend: $bajtsorrend");
            self::assertSame($tajolas, \Eloquent\Photo::exifOrientation($ut), "bájtsorrend: $bajtsorrend");
        }
    }

    /** Ahol nincs (értelmes) jelző, ott 1 — és figyelmeztetés sincs. */
    public function testMissingOrBrokenOrientationDefaultsToOne(): void {
        $jpeg = JpegFixture::negyszinu(40, 20);
        $esetek = [
            'nincs EXIF' => $jpeg,
            'csonka Exif-blokk' => "\xFF\xD8\xFF\xE1\x00\x10Exif\0\0MM\x00\x2A\xFF\xFF\xFF\xFF",
            'rossz IFD-eltolás' => substr($jpeg, 0, 2) . "\xFF\xE1\x00\x14Exif\0\0MM\x00\x2A\x7F\xFF\xFF\xF0\x00\x00\x00\x00" . substr($jpeg, 2),
            'érvénytelen érték (9)' => JpegFixture::exiffel($jpeg, 9),
            // A böngészők (Chrome, Firefox) csak az egyelemű SHORT címkét fogadják el: ami
            // mást hordoz, azt a feltöltő is forgatás nélkül látta.
            'LONG típusú címke' => JpegFixture::exifBejegyzesekkel($jpeg, [[0x0112, 4, 1, pack('N', 6)]]),
            'kételemű címke' => JpegFixture::exifBejegyzesekkel($jpeg, [[0x0112, 3, 2, pack('nn', 6, 0)]]),
            'PNG' => JpegFixture::negyszinuPng(40, 20),
            'üres fájl' => '',
            'szemét' => random_bytes(64),
        ];

        $figyelmeztetesek = self::figyelmeztetesek(function () use ($esetek) {
            foreach ($esetek as $nev => $tartalom) {
                $ut = $this->fajl($tartalom);
                self::assertSame(1, \PhotoMetadata::orientation($ut), $nev);
                self::assertSame(1, \Eloquent\Photo::exifOrientation($ut), $nev);
                \PhotoMetadata::vizsgal($ut);
            }

            self::assertSame(1, \PhotoMetadata::orientation('/nincs/ilyen/fajl.jpg'));
            self::assertSame(1, \PhotoMetadata::orientation(sys_get_temp_dir()), 'könyvtár');
        });

        self::assertSame([], $figyelmeztetesek);
    }

    /** Ha a címke kétszer szerepel, az első dönt — a böngésző is azt veszi. */
    public function testTheFirstOrientationTagDecides(): void {
        $ut = $this->fajl(JpegFixture::exifBejegyzesekkel(JpegFixture::negyszinu(40, 20), [
            [0x0112, 3, 1, pack('n', 6) . "\0\0"],
            [0x0112, 3, 1, pack('n', 8) . "\0\0"],
        ]));

        self::assertSame(6, \PhotoMetadata::orientation($ut));
        self::assertSame(6, \PhotoMetadata::vizsgal($ut)['orientation']);
    }

    /**
     * A LÉNYEG (#945): a kicsinyítés a látható tájolás szerint írja ki a képet — átméretezve
     * és átméretezés nélkül is. 5-8 esetén a szélesség és a magasság felcserélődik.
     *
     * @dataProvider tajolasok
     */
    public function testResizeAppliesTheOrientation(int $tajolas, string $vartSarkok): void {
        $forras = $this->fajl(JpegFixture::exiffel(JpegFixture::negyszinu(80, 40), $tajolas));

        foreach ([1200 => [80, 40], 30 => [30, 15]] as $max => [$w, $h]) {
            $kimenet = $this->fajl('');
            \Eloquent\Photo::kicsinyites($forras, $kimenet, $max);

            $info = getimagesize($kimenet);
            $vart = $tajolas >= 5 ? [$h, $w] : [$w, $h];
            self::assertSame($vart, [$info[0], $info[1]], "max=$max");
            self::assertSame($vartSarkok, JpegFixture::sarkok($kimenet), "max=$max");
        }
    }

    /** A LÉNYEG (#947): a kimeneten semmilyen metaadat nincs, a GPS sem. */
    public function testResizeOutputCarriesNoMetadata(): void {
        $forras = $this->fajl(JpegFixture::xmpIptcMegjegyzessel(
            JpegFixture::exiffel(JpegFixture::negyszinu(80, 40), 6)
        ));
        $elotte = \PhotoMetadata::vizsgal($forras);
        self::assertTrue($elotte['exif'] && $elotte['gps'] && $elotte['xmp'] && $elotte['iptc'] && $elotte['megjegyzes'],
            'a teszt-bemenetnek minden metaadatot hordoznia kell');

        $kimenet = $this->fajl('');
        \Eloquent\Photo::kicsinyites($forras, $kimenet, 1200);

        $tartalom = file_get_contents($kimenet);
        self::assertStringNotContainsString("Exif\0\0", $tartalom);
        self::assertStringNotContainsString(JpegFixture::JELZO, $tartalom);
        self::assertStringNotContainsString('ns.adobe.com/xap', $tartalom);
        self::assertStringNotContainsString('Photoshop 3.0', $tartalom);
        self::assertSame(1, \Eloquent\Photo::exifOrientation($kimenet));
        self::assertFalse(\PhotoMetadata::szennyezett(\PhotoMetadata::vizsgal($kimenet)),
            'a tisztító a frissen kódolt fájlt is szennyezettnek látná, és örökké újrakódolná');
    }

    /** A PNG szöveges blokkja (szerző, szoftver, dátum) sem jut át. */
    public function testPngTextChunkIsDropped(): void {
        $forras = $this->fajl(JpegFixture::pngSzoveggel(JpegFixture::negyszinuPng(40, 20)));
        self::assertTrue(\PhotoMetadata::vizsgal($forras)['png_szoveg']);

        $kimenet = $this->fajl('');
        \Eloquent\Photo::kicsinyites($forras, $kimenet, 1200);

        self::assertSame(IMAGETYPE_PNG, getimagesize($kimenet)[2]);
        self::assertStringNotContainsString(JpegFixture::JELZO, file_get_contents($kimenet));
        self::assertFalse(\PhotoMetadata::szennyezett(\PhotoMetadata::vizsgal($kimenet)));
    }

    /** A JPEG minőségét kimondjuk (85), nem a GD alapértéke (75) dönt. */
    public function testJpegQualityIsExplicit(): void {
        $forras = $this->fajl(JpegFixture::negyszinu(80, 40));

        $kimenet = $this->fajl('');
        \Eloquent\Photo::kicsinyites($forras, $kimenet, 1200);
        self::assertStringContainsString('quality = 85', file_get_contents($kimenet));

        \Eloquent\Photo::kicsinyites($forras, $kimenet, 1200, 90);
        self::assertStringContainsString('quality = 90', file_get_contents($kimenet));
    }

    /** A nagyon keskeny kép kicsinyítése sem ad 0 széles képet vagy pontosságvesztési figyelmeztetést. */
    public function testResizeOfAVeryNarrowImageStaysValid(): void {
        $forras = $this->fajl(JpegFixture::negyszinu(1000, 3));

        $kimenet = $this->fajl('');
        \Eloquent\Photo::kicsinyites($forras, $kimenet, 120);

        $info = getimagesize($kimenet);
        self::assertSame(120, $info[0]);
        self::assertGreaterThanOrEqual(1, $info[1]);
    }

    /** A vizsgálat felismeri az egyes metaadat-fajtákat — értéket nem ad vissza. */
    public function testScanFlagsEachKindOfMetadata(): void {
        $tiszta = JpegFixture::negyszinu(40, 20);

        $v = \PhotoMetadata::vizsgal($this->fajl($tiszta));
        self::assertSame('jpeg', $v['tipus']);
        self::assertFalse(\PhotoMetadata::szennyezett($v), 'a GD saját megjegyzése nem metaadat');

        $v = \PhotoMetadata::vizsgal($this->fajl(JpegFixture::exiffel($tiszta, 1, JpegFixture::JELZO, 'II', false)));
        self::assertTrue($v['exif']);
        self::assertFalse($v['gps'], 'GPS-IFD nélkül nincs koordináta');

        $v = \PhotoMetadata::vizsgal($this->fajl(JpegFixture::exiffel($tiszta, 8)));
        self::assertTrue($v['gps']);
        self::assertSame(8, $v['orientation']);

        $v = \PhotoMetadata::vizsgal($this->fajl($tiszta . 'MOTION-PHOTO-TRAILER'));
        self::assertTrue($v['utana'], 'a kép vége után fűzött adat');

        $mpf = "MPF\0II*\0" . str_repeat("\0", 8);
        $v = \PhotoMetadata::vizsgal($this->fajl(substr($tiszta, 0, 2) . "\xFF\xE2" . pack('n', strlen($mpf) + 2) . $mpf . substr($tiszta, 2)));
        self::assertTrue($v['mpf']);

        $icc = "ICC_PROFILE\0\x01\x01" . str_repeat("\0", 16);
        $v = \PhotoMetadata::vizsgal($this->fajl(substr($tiszta, 0, 2) . "\xFF\xE2" . pack('n', strlen($icc) + 2) . $icc . substr($tiszta, 2)));
        self::assertFalse(\PhotoMetadata::szennyezett($v), 'a színprofil nem személyes adat, nem írjuk újra miatta');

        foreach (['gif' => 'imagegif', 'bmp' => 'imagebmp'] as $tipus => $iro) {
            $kep = imagecreatetruecolor(4, 4);
            ob_start();
            $iro($kep);
            self::assertSame($tipus, \PhotoMetadata::vizsgal($this->fajl((string) ob_get_clean()))['tipus']);
        }
    }

    /**
     * A hívás közben keletkezett figyelmeztetések és megjegyzések — a `@`-tal elnyomottak
     * nélkül, mert azok a felhasználóig sem jutnak el.
     *
     * @return string[]
     */
    private static function figyelmeztetesek(callable $hivas): array {
        $uzenetek = [];
        set_error_handler(function (int $szint, string $uzenet) use (&$uzenetek): bool {
            if (error_reporting() & $szint) {
                $uzenetek[] = $uzenet;
            }
            return true;
        });
        try {
            $hivas();
        } finally {
            restore_error_handler();
        }
        return $uzenetek;
    }

    private function fajl(string $tartalom): string {
        $ut = JpegFixture::fajlba($tartalom);
        $this->fajlok[] = $ut;
        return $ut;
    }
}
