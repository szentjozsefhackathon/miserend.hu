<?php

use PHPUnit\Framework\TestCase;

/**
 * #946: a jóváhagyásra váró kép ne szivárogjon ki — forrásszintű őrök.
 *
 * Három út vezethetne ki egy függő képet: a fájlja a közvetlen címén, egy szűretlen
 * `Photo::` lekérdezés valamelyik nyilvános kimenetben, vagy a csak a szerkesztőnek szánt
 * kapcsolatok (`allPhotos`, `pendingPhotos`) máshol. Mindhármat itt rögzítem, a
 * CsrfCoverageTest mintájára: aki új kimenetet ír, annak itt kell döntenie.
 */
final class PendingPhotoExposureTest extends TestCase {

    /** Ahol a függő képet is látni KELL. Egyik sem nyilvános kimenet. */
    const SZURETLEN_LEKERDEZES_HELYE = [
        'classes/eloquent/photo.php'         => 'a modell maga (törlés: hivatkozik-e még sor a fájlra)',
        'classes/eloquent/church.php'        => 'a templom törlése minden képét viszi',
        'classes/html/church/editphotos.php' => 'a szerkesztő: a jóváhagyó itt látja a függőt (#870 szűkítéssel)',
        'classes/photos.php'                 => 'heti cron: a hiányzó méretek pótlása',
    ];

    /** A csak szerkesztőnek szánt kapcsolatok helye. */
    const SZERKESZTOI_KAPCSOLAT_HELYE = [
        'classes/eloquent/church.php',
        'classes/html/church/editphotos.php',
        'templates/church/editphotos.twig',
    ];

    /** A Photo statikus, nem lekérdező tagjai. */
    const NEM_LEKERDEZES = ['class', 'kicsinyites', 'exifOrientation', 'applyOrientation', 'kezdoAllapot', 'feltolt'];

    /**
     * A függő kép fájlja `….jpg.fuggo`. A képkönyvtár fehérlistája (kepek/.htaccess, a
     * vhostban ugyanez) csak kép-kiterjesztést ad ki: Apache-ban az utolsó illeszkedő
     * FilesMatch dönt.
     */
    public function testTheImageWhitelistNeverServesAPendingFile(): void {
        $htaccess = (string) file_get_contents(PATH . 'kepek/.htaccess');
        preg_match_all('/<FilesMatch "([^"]+)">\s*Require all (granted|denied)/', $htaccess, $szabalyok, PREG_SET_ORDER);
        self::assertNotEmpty($szabalyok, 'nem találom a FilesMatch szabályokat');

        $kiszolgalt = function (string $nev) use ($szabalyok): bool {
            $dontes = true;
            foreach ($szabalyok as [, $minta, $hatas]) {
                if (preg_match('~' . $minta . '~', $nev)) {
                    $dontes = $hatas === 'granted';
                }
            }
            return $dontes;
        };

        self::assertTrue($kiszolgalt('1234567890.jpg'));
        self::assertTrue($kiszolgalt('1234567890.PNG'));
        foreach (['1234567890.jpg', '1234567890.jpeg', '1234567890.png', '1234567890.gif'] as $nev) {
            self::assertFalse($kiszolgalt($nev . \Eloquent\Photo::FUGGO_UTOTAG), $nev . \Eloquent\Photo::FUGGO_UTOTAG);
        }
    }

    /** Minden közvetlen `Photo::` lekérdezés szűr az állapotra — vagy kivétel, indokkal. */
    public function testEveryDirectPhotoQueryFiltersTheStatus(): void {
        $hibak = [];
        foreach ($this->forrasok('classes', 'php') as $relativ => $kod) {
            if (isset(self::SZURETLEN_LEKERDEZES_HELYE[$relativ])) {
                continue;
            }
            foreach (self::szuretlenLekerdezesek($kod) as $tag) {
                $hibak[] = $relativ . ': Photo::' . $tag . '(…) — se approved(), se pending()';
            }
        }

        self::assertSame([], $hibak, "Szűretlen kép-lekérdezés. Ha nyilvános kimenet, kell bele az approved(); "
            . "ha szándékosan lát függő képet is, vedd fel a kivételek közé, indokkal.");
    }

    /** Az őr maga is működik: a szűretlent elkapja, a szűrtet és a nem-lekérdezést nem. */
    public function testTheScannerCatchesAnUnfilteredQuery(): void {
        self::assertSame(['where'], self::szuretlenLekerdezesek('<?php $k = \Eloquent\Photo::where("flag", "i")->get();'));
        self::assertSame(['orderBy'], self::szuretlenLekerdezesek("<?php \$k = Photo::\n    orderBy('id')->get();"));
        self::assertSame([], self::szuretlenLekerdezesek('<?php $k = \Eloquent\Photo::approved()->where("flag", "i")->get();'));
        self::assertSame([], self::szuretlenLekerdezesek('<?php $k = \Eloquent\Photo::where("x", 1)->pending()->get();'));
        self::assertSame([], self::szuretlenLekerdezesek('<?php $a = \Eloquent\Photo::FUGGO; $b = Photo::class; $c = TesztKepkonyvtarPhoto::where("x", 1)->get();'));
    }

    /** @return string[] a szűretlen `Photo::` hívások első tagja */
    private static function szuretlenLekerdezesek(string $kod): array {
        $szuretlen = [];
        preg_match_all('/(?<![\w$>])\\\\?(?:Eloquent\\\\)?Photo::\s*(\w+)/', $kod, $talalatok, PREG_OFFSET_CAPTURE);
        foreach ($talalatok[1] as [$tag, $hely]) {
            if (in_array($tag, self::NEM_LEKERDEZES, true) || defined(\Eloquent\Photo::class . '::' . $tag)) {
                continue;
            }
            $vege = strpos($kod, ';', $hely);
            $utasitas = substr($kod, $hely, $vege === false ? null : $vege - $hely);
            if (!preg_match('/\b(approved|pending)\s*\(/', $utasitas)) {
                $szuretlen[] = $tag;
            }
        }
        return $szuretlen;
    }

    /** Az `allPhotos` és a `pendingPhotos` csak a szerkesztőben él. */
    public function testTheEditorOnlyRelationsStayInTheEditor(): void {
        $hibak = [];
        foreach ([...$this->forrasok('classes', 'php'), ...$this->forrasok('templates', 'twig')] as $relativ => $kod) {
            if (in_array($relativ, self::SZERKESZTOI_KAPCSOLAT_HELYE, true)) {
                continue;
            }
            if (preg_match('/\b(allPhotos|pendingPhotos)\b/', $kod, $m)) {
                $hibak[] = $relativ . ': ' . $m[1];
            }
        }

        self::assertSame([], $hibak, 'A függő képeket is tartalmazó kapcsolat a szerkesztőn kívül.');
    }

    /** @return array<string,string> relatív út => forrás, megjegyzések nélkül (PHP) */
    private function forrasok(string $konyvtar, string $kiterjesztes): array {
        $forrasok = [];
        $bejaro = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PATH . $konyvtar, FilesystemIterator::SKIP_DOTS));
        foreach ($bejaro as $fajl) {
            if ($fajl->getExtension() !== $kiterjesztes) {
                continue;
            }
            $kod = (string) file_get_contents($fajl->getPathname());
            if ($kiterjesztes === 'php') {
                $kod = self::megjegyzesekNelkul($kod);
            }
            $forrasok[substr($fajl->getPathname(), strlen(PATH))] = $kod;
        }
        ksort($forrasok);
        return $forrasok;
    }

    private static function megjegyzesekNelkul(string $kod): string {
        $tiszta = '';
        foreach (token_get_all($kod) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $tiszta .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $tiszta .= is_array($token) ? $token[1] : $token;
        }
        return $tiszta;
    }
}
