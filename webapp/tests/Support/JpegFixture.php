<?php

/**
 * #945/#947: tesztképek, a tesztben előállítva — bináris fixture nélkül.
 *
 * A képek négy színű négyzetből állnak (bal fent piros, jobb fent zöld, bal lent kék,
 * jobb lent fehér), így a sarkok színéből kiolvasható, hogyan fordult vagy tükröződött
 * a kép. A metaadat-blokkokba egy jól kereshető jelzőszöveg kerül: ha a kimenetben
 * megtalálható, a metaadat átjutott.
 *
 * A tests/bootstrap.php-hoz szándékosan nem kötöm: a tesztfájlok require_once-szal töltik be.
 */
final class JpegFixture {

    const JELZO = 'TITKOS-JELZO-947';

    /** Az egyes EXIF-tájolások után látható sarkok (bal fent, jobb fent, bal lent, jobb lent). */
    const ALLO_SARKOK = [
        1 => 'RGBW', 2 => 'GRWB', 3 => 'WBGR', 4 => 'BWRG',
        5 => 'RBGW', 6 => 'BRWG', 7 => 'WGBR', 8 => 'GWRB',
    ];

    public static function negyszinu(int $w, int $h, int $minoseg = 95): string {
        $kep = self::negyszinuKep($w, $h);
        ob_start();
        imagejpeg($kep, null, $minoseg);
        return (string) ob_get_clean();
    }

    public static function negyszinuPng(int $w, int $h): string {
        $kep = self::negyszinuKep($w, $h);
        ob_start();
        imagepng($kep);
        return (string) ob_get_clean();
    }

    /**
     * Exif APP1 szegmens a JFIF után. IFD0: ImageDescription (a jelző), Orientation, és
     * kérésre GPSInfo egy GPS-IFD-re (É 47° 29').
     */
    public static function exiffel(string $jpeg, int $tajolas, string $jelzo = self::JELZO,
            string $bajtsorrend = 'MM', bool $gps = true): string {
        $tartalom = "Exif\0\0" . self::tiff($tajolas, $jelzo, $bajtsorrend, $gps);
        return self::beszur($jpeg, "\xFF\xE1" . pack('n', strlen($tartalom) + 2) . $tartalom);
    }

    /**
     * Exif APP1 szegmens tetszőleges IFD0-bejegyzésekkel (big-endian): a hibás vagy szokatlan
     * tájolás-címkékhez. Egy bejegyzés: [címke, típus, darab, az érték 4 bájtja].
     *
     * @param list<array{0:int,1:int,2:int,3:string}> $bejegyzesek
     */
    public static function exifBejegyzesekkel(string $jpeg, array $bejegyzesek): string {
        $tiff = 'MM' . pack('n', 42) . pack('N', 8) . pack('n', count($bejegyzesek));
        foreach ($bejegyzesek as [$cimke, $tipus, $darab, $ertek]) {
            $tiff .= pack('nnN', $cimke, $tipus, $darab) . $ertek;
        }
        $tartalom = "Exif\0\0" . $tiff . pack('N', 0);
        return self::beszur($jpeg, "\xFF\xE1" . pack('n', strlen($tartalom) + 2) . $tartalom);
    }

    /** XMP (APP1), IPTC (APP13 „Photoshop 3.0") és megjegyzés (COM) szegmens. */
    public static function xmpIptcMegjegyzessel(string $jpeg, string $jelzo = self::JELZO): string {
        $xmp = "http://ns.adobe.com/xap/1.0/\0"
            . '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF><rdf:Description dc:creator="' . $jelzo
            . '"/></rdf:RDF></x:xmpmeta>';
        $iptc = "Photoshop 3.0\0" . '8BIM' . "\x04\x04\0\0" . pack('N', strlen($jelzo) + 5)
            . "\x1C\x02\x50" . pack('n', strlen($jelzo)) . $jelzo;
        $megjegyzes = 'Fotozta: ' . $jelzo;

        $szegmensek = "\xFF\xE1" . pack('n', strlen($xmp) + 2) . $xmp
            . "\xFF\xED" . pack('n', strlen($iptc) + 2) . $iptc
            . "\xFF\xFE" . pack('n', strlen($megjegyzes) + 2) . $megjegyzes;
        return self::beszur($jpeg, $szegmensek);
    }

    /** PNG szöveges blokkal (tEXt) az IEND előtt. */
    public static function pngSzoveggel(string $png, string $jelzo = self::JELZO): string {
        $adat = "Author\0" . $jelzo;
        $blokk = pack('N', strlen($adat)) . 'tEXt' . $adat . pack('N', crc32('tEXt' . $adat));
        $iend = strrpos($png, 'IEND') - 4;
        return substr($png, 0, $iend) . $blokk . substr($png, $iend);
    }

    /** A négy sarok színe: pl. 'RGBW'. Ismeretlen szín: '?'. */
    public static function sarkok(string $ut): string {
        $kep = imagecreatefromstring((string) file_get_contents($ut));
        $w = imagesx($kep);
        $h = imagesy($kep);
        $m = 3;
        $szin = function (int $x, int $y) use ($kep): string {
            $rgb = imagecolorat($kep, $x, $y);
            [$r, $g, $b] = [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];
            if ($r > 200 && $g > 200 && $b > 200) return 'W';
            if ($r > 150 && $g < 100 && $b < 100) return 'R';
            if ($g > 150 && $r < 100 && $b < 100) return 'G';
            if ($b > 150 && $r < 100 && $g < 100) return 'B';
            return '?';
        };
        return $szin($m, $m) . $szin($w - 1 - $m, $m) . $szin($m, $h - 1 - $m) . $szin($w - 1 - $m, $h - 1 - $m);
    }

    /** Ideiglenes fájlba írja a tartalmat; a hívó törli. */
    public static function fajlba(string $tartalom): string {
        $ut = tempnam(sys_get_temp_dir(), 'kep947');
        file_put_contents($ut, $tartalom);
        return $ut;
    }

    private static function negyszinuKep(int $w, int $h): \GdImage {
        $kep = imagecreatetruecolor($w, $h);
        $fw = intdiv($w, 2);
        $fh = intdiv($h, 2);
        imagefilledrectangle($kep, 0, 0, $fw - 1, $fh - 1, imagecolorallocate($kep, 255, 0, 0));
        imagefilledrectangle($kep, $fw, 0, $w - 1, $fh - 1, imagecolorallocate($kep, 0, 255, 0));
        imagefilledrectangle($kep, 0, $fh, $fw - 1, $h - 1, imagecolorallocate($kep, 0, 0, 255));
        imagefilledrectangle($kep, $fw, $fh, $w - 1, $h - 1, imagecolorallocate($kep, 255, 255, 255));
        return $kep;
    }

    /** A szegmenseket a JFIF (APP0) után szúrja be, ha van; különben rögtön az SOI után. */
    private static function beszur(string $jpeg, string $szegmensek): string {
        $hely = 2;
        if (substr($jpeg, 2, 2) === "\xFF\xE0") {
            $hely = 4 + unpack('n', substr($jpeg, 4, 2))[1];
        }
        return substr($jpeg, 0, $hely) . $szegmensek . substr($jpeg, $hely);
    }

    private static function tiff(int $tajolas, string $jelzo, string $bajtsorrend, bool $gps): string {
        [$s, $l] = $bajtsorrend === 'II' ? ['v', 'V'] : ['n', 'N'];
        $leiras = $jelzo . "\0";
        if (strlen($leiras) % 2) {
            $leiras .= "\0";
        }
        $bejegyzes = $gps ? 3 : 2;
        $leirasHelye = 8 + 2 + 12 * $bejegyzes + 4;
        $gpsHelye = $leirasHelye + strlen($leiras);
        $szelessegHelye = $gpsHelye + 2 + 2 * 12 + 4;

        $t = $bajtsorrend . pack($s, 42) . pack($l, 8);
        $t .= pack($s, $bejegyzes);
        $t .= pack($s . $s . $l, 0x010E, 2, strlen($jelzo) + 1) . pack($l, $leirasHelye);   // ImageDescription
        $t .= pack($s . $s . $l, 0x0112, 3, 1) . pack($s, $tajolas) . "\0\0";              // Orientation
        if ($gps) {
            $t .= pack($s . $s . $l, 0x8825, 4, 1) . pack($l, $gpsHelye);                  // GPSInfo
        }
        $t .= pack($l, 0);
        $t .= $leiras;
        if ($gps) {
            $t .= pack($s, 2);
            $t .= pack($s . $s . $l, 0x0001, 2, 2) . "N\0\0\0";                             // GPSLatitudeRef
            $t .= pack($s . $s . $l, 0x0002, 5, 3) . pack($l, $szelessegHelye);             // GPSLatitude
            $t .= pack($l, 0);
            $t .= pack(str_repeat($l, 6), 47, 1, 29, 1, 0, 1);
        }
        return $t;
    }
}
