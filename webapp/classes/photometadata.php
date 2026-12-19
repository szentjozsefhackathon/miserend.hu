<?php

use Illuminate\Database\Capsule\Manager as DB;

/**
 * #945/#947: a képfájlok metaadatainak felderítése és eltávolítása.
 *
 * Két dolgot tud:
 *   1. kiolvassa a JPEG EXIF-tájolásjelzőjét — ez az EGYETLEN olvasó: a feltöltés
 *      (Photo::exifOrientation()) és a tisztító is ezt használja, minden környezetben;
 *   2. átnézi és megtisztítja a már feltöltött képeket (tools/photo-metadata-clean.php).
 *
 * A JPEG-et szegmensenként járjuk be a képadatig (SOS), a képet nem dekódoljuk. A
 * metaadatok ÉRTÉKÉT soha nem adjuk vissza, csak azt, hogy jelen vannak-e — a
 * jelentésbe így koordináta, név vagy gépszám nem kerülhet.
 */
class PhotoMetadata {

    /** A GD minden általa írt JPEG-be ezt a megjegyzést teszi; ez nem személyes adat. */
    const GD_MEGJEGYZES = 'CREATOR: gd-jpeg';

    /** A tisztító újrakódolásának minősége (a feltöltésé 85, l. Photo::kicsinyites()). */
    const TISZTITO_MINOSEG = 90;

    /** A vizsgálat jelzői. Bármelyik igaz -> a fájl tisztításra szorul. */
    const JELZOK = ['exif', 'gps', 'xmp', 'iptc', 'mpf', 'megjegyzes', 'egyeb', 'utana', 'png_szoveg'];

    /** A képkönyvtárban kiszolgált kiterjesztések (= webapp/kepek/.htaccess fehérlistája). */
    const KEP_KITERJESZTESEK = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];

    /**
     * A JPEG EXIF-tájolása (1..8), saját olvasóval.
     *
     * Az első Exif APP1 szegmens IFD0-jának első 0x0112-es címkéjét nézi, és csak akkor
     * fogadja el, ha egyelemű SHORT — a Chrome és a Firefox is így dönt, tehát a kép úgy
     * áll, ahogy a feltöltő a böngészőben látta. Bármilyen rendellenességnél (nem JPEG,
     * csonka szegmens, rossz eltolás, más típus vagy darabszám, ismeretlen érték) 1-et ad,
     * és nem ad figyelmeztetést: ilyenkor egyszerűen nem forgatunk, ahogy eddig sem.
     */
    public static function orientation(string $ut): int {
        if (!is_file($ut)) {
            return 1;
        }
        $fh = @fopen($ut, 'rb');
        if ($fh === false) {
            return 1;
        }
        try {
            foreach (self::jpegSzegmensek($fh) as $jel => $adat) {
                if ($jel === 0xE1 && $adat !== null && strncmp($adat, "Exif\0\0", 6) === 0) {
                    return self::tiffAdatok(substr($adat, 6))['orientation'];
                }
            }
            return 1;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Egy képfájl metaadat-vizsgálata.
     *
     * @return array{tipus:string, orientation:int, exif:bool, gps:bool, xmp:bool, iptc:bool,
     *               mpf:bool, megjegyzes:bool, egyeb:bool, utana:bool, png_szoveg:bool}
     *         A `tipus`: jpeg | png | gif | bmp | egyeb | olvashatatlan.
     */
    public static function vizsgal(string $ut): array {
        $v = ['tipus' => 'olvashatatlan', 'orientation' => 1] + array_fill_keys(self::JELZOK, false);

        if (!is_file($ut) || !is_readable($ut)) {
            return $v;
        }
        $fh = @fopen($ut, 'rb');
        if ($fh === false) {
            return $v;
        }
        try {
            $fej = (string) fread($fh, 8);
            rewind($fh);
            if (strncmp($fej, "\xFF\xD8\xFF", 3) === 0) {
                $v['tipus'] = 'jpeg';
                self::jpegVizsgalat($fh, $v);
            } elseif ($fej === "\x89PNG\r\n\x1A\n") {
                $v['tipus'] = 'png';
                self::pngVizsgalat($fh, $v);
            } elseif (strncmp($fej, 'GIF8', 4) === 0) {
                $v['tipus'] = 'gif';
            } elseif (strncmp($fej, 'BM', 2) === 0) {
                $v['tipus'] = 'bmp';
            } else {
                $v['tipus'] = 'egyeb';
            }
        } finally {
            fclose($fh);
        }
        return $v;
    }

    /** Szorul-e tisztításra a vizsgált fájl: van rajta metaadat, vagy forgatni kell? */
    public static function szennyezett(array $v): bool {
        foreach (self::JELZOK as $jelzo) {
            if (!empty($v[$jelzo])) {
                return true;
            }
        }
        return ($v['orientation'] ?? 1) !== 1;
    }

    /**
     * Ennél fiatalabb árva képfájlt nem törlünk: lehet, hogy épp most töltik fel (l. arva()).
     */
    const ARVA_TURELMI_IDO = 3600;

    /**
     * A meglévő képek átnézése, kérésre tisztítása.
     *
     * Alapból CSAK OLVAS. A `kepek/templomok/<templom>/` és a `kicsi/` alkönyvtár
     * fájljait nézi; a pont-fájlokat (.htaccess, félbemaradt ideiglenesek) kihagyja.
     *
     * Opciók:
     *   - alkalmaz:       a metaadatos JPEG/PNG fájlokat újrakódolja (EXIF-tájolás szerint
     *                     elforgatva, átméretezés nélkül), és atomikusan a helyükre teszi;
     *                     a fájlnév nem változik, így az URL-ek, az API és az sqlite-export
     *                     sem;
     *   - arvak_torlese:  törli a lemezről azokat a képfájlokat, amelyekhez nincs `photos` sor
     *                     (a #947 előtt törölt, de a lemezen és az URL-jükön kint maradt képek);
     *                     az egy óránál fiatalabbat kihagyja;
     *   - limit:          legfeljebb ennyi fájlt kódol újra (próbafutáshoz);
     *   - lista:          a jelentés fájlonként is felsorolja a találatokat;
     *   - kep_osztaly:    a kicsinyítést és a tájolás olvasását adó osztály, alapból
     *                     \Eloquent\Photo (a tesztek cserélik).
     *
     * Újrafuttatható: egy sikeres `alkalmaz` után a második futás már nem talál semmit. Élő
     * oldal mellett is futhat: a friss árvát nem törli, a futás közben törölt képet nem hozza
     * vissza (l. ujrakodol()).
     */
    public static function tisztit(string $gyoker, array $opciok = []): array {
        if (!is_dir($gyoker)) {
            throw new \Exception('Nincs meg a képkönyvtár: ' . $gyoker);
        }

        $alkalmaz = !empty($opciok['alkalmaz']);
        $arvakTorlese = !empty($opciok['arvak_torlese']);
        $limit = isset($opciok['limit']) ? max(0, (int) $opciok['limit']) : null;
        $lista = !empty($opciok['lista']);
        $osztaly = $opciok['kep_osztaly'] ?? \Eloquent\Photo::class;

        $j = [
            'mod' => ['alkalmaz' => $alkalmaz, 'arvak_torlese' => $arvakTorlese],
            'fajl' => 0,
            'tipus' => array_fill_keys(['jpeg', 'png', 'gif', 'bmp', 'egyeb', 'olvashatatlan'], 0),
            'szennyezett' => 0,
            'jelzok' => array_fill_keys(array_merge(self::JELZOK, ['tajolas']), 0),
            'javitott' => 0,
            'elforgatott' => 0,
            'kicsi_ujra' => 0,
            'meretcsere' => 0,
            'kozben_eltunt' => 0,
            'arva' => 0,
            'arva_nem_kep' => 0,
            'arva_friss' => 0,
            'arva_torolve' => 0,
            'nem_irhato' => [],
            'hibak' => [],
            'lista' => [],
        ];

        foreach (self::bejegyzesek($gyoker) as $templom) {
            if (!ctype_digit($templom) || !is_dir($gyoker . '/' . $templom)) {
                continue;
            }
            $tid = (int) $templom;
            // #946: a jóváhagyásra váró kép fájlja `.fuggo` toldalékkal áll — az sem árva.
            // A toldalék nélküli nevet is elfogadjuk: a migráció és a kódtelepítés között
            // feltöltött függő kép még a régi módon, nyilvános néven került ki. A `.fuggo`
            // nevet a jóváhagyott sorhoz is elfogadjuk: ha a sor és a fájl állapota elválik
            // (visszaálláskor eldobott, majd a migrációval újra felvett oszlop minden sort
            // jóváhagyottá tesz; vagy kézi javítás), a fájl a kép egyetlen példánya.
            $nevek = [];
            foreach (DB::table('photos')->where('church_id', $tid)->pluck('filename') as $fajlnev) {
                $nevek[$fajlnev] = true;
                $nevek[$fajlnev . \Eloquent\Photo::FUGGO_UTOTAG] = true;
            }

            foreach (['', '/kicsi'] as $al) {
                $konyvtar = $gyoker . '/' . $templom . $al;
                if (!is_dir($konyvtar)) {
                    continue;
                }
                $irhato = is_writable($konyvtar);
                if (!$irhato) {
                    $j['nem_irhato'][] = $konyvtar;
                }

                foreach (self::bejegyzesek($konyvtar) as $nev) {
                    $ut = $konyvtar . '/' . $nev;
                    if ($nev[0] === '.' || !is_file($ut)) {
                        continue;
                    }
                    $j['fajl']++;

                    if (!isset($nevek[$nev])) {
                        self::arva($ut, $nev, $irhato && $arvakTorlese, $lista, $j);
                        continue;
                    }

                    $v = self::vizsgal($ut);
                    $j['tipus'][$v['tipus']]++;
                    if (!in_array($v['tipus'], ['jpeg', 'png'], true) || !self::szennyezett($v)) {
                        continue;
                    }

                    $j['szennyezett']++;
                    $talalt = [];
                    foreach (self::JELZOK as $jelzo) {
                        if ($v[$jelzo]) {
                            $j['jelzok'][$jelzo]++;
                            $talalt[] = $jelzo;
                        }
                    }
                    if ($v['orientation'] !== 1) {
                        $j['jelzok']['tajolas']++;
                        $talalt[] = 'tajolas=' . $v['orientation'];
                    }
                    if ($lista) {
                        $j['lista'][] = $ut . ' (' . implode(', ', $talalt) . ')';
                    }

                    if (!$alkalmaz || !$irhato || ($limit !== null && $j['javitott'] >= $limit)) {
                        continue;
                    }
                    try {
                        self::ujrakodol($ut, $v, $al === '' ? $tid : null, $nev, $j, $osztaly);
                    } catch (\Throwable $e) {
                        $j['hibak'][$ut] = $e->getMessage();
                    }
                }
            }
        }

        return $j;
    }

    /**
     * Maradt-e tennivaló? A CLI kilépési kódja ebből jön: 1, ha igen.
     *
     * Csak azt számolja, amit a futás kért, és amit a szkript el is tud végezni:
     *   - felmérés (se `alkalmaz`, se `arvak_torlese`): van-e metaadatos vagy forgatandó fájl,
     *     vagy törölhető árva kép;
     *   - `alkalmaz`: maradt-e metaadatos vagy forgatandó fájl (a `limit` vagy egy hiba miatt);
     *   - `arvak_torlese`: maradt-e árva kép — a friss is, azt egy óra múlva lehet törölni.
     * A hiba és a nem írható könyvtár mindig tennivaló. A nem kép árva soha: azt a szkript
     * nem törli, a photo-audit.php dolga.
     */
    public static function vanTennivalo(array $j): bool {
        $metaadat = $j['szennyezett'] > $j['javitott'] + $j['kozben_eltunt'];
        $arva = $j['arva'] - $j['arva_nem_kep'] > $j['arva_torolve'];
        $alkalmaz = !empty($j['mod']['alkalmaz']);
        $arvak = !empty($j['mod']['arvak_torlese']);

        $kert = (!$alkalmaz && !$arvak)
            ? ($metaadat || $arva)
            : (($alkalmaz && $metaadat) || ($arvak && $arva));

        return $kert || $j['hibak'] !== [] || $j['nem_irhato'] !== [];
    }

    /**
     * Egy szennyezett fájl újrakódolása a helyén.
     *
     * Ideiglenes fájlba írunk UGYANABBAN a könyvtárban, ellenőrizzük, és csak utána
     * nevezzük át az eredetire: a rename() atomikus, így a fájl egy pillanatig sem
     * félkész, és hiba esetén az eredeti érintetlen marad.
     *
     * A forgatandó kép bélyegképét is újragyártjuk: a bélyegképek a GD-ből jöttek, rajtuk
     * nincs tájolásjelző, tehát oldalra fordultak. A nagy kép cseréje az UTOLSÓ lépés, mert a
     * forgatás tudása (a jelző) csak rajta van: ha előbb őt cserélnénk, és a bélyegkép
     * elhasal, a következő futás már semmit nem látna, 0-val lépne ki, és a bélyegkép oldalra
     * fordulva maradna. Így bármelyik lépés hibájánál a nagy kép érintetlen, és az
     * újrafuttatás az egészet megismétli. (A már eddig is újrakódolt nagy képeken a jelző
     * elveszett: azokat semmi nem tudja visszaforgatni, újra kell tölteni őket.)
     *
     * @param class-string<\Eloquent\Photo> $osztaly
     */
    private static function ujrakodol(string $ut, array $v, ?int $tid, string $nev, array &$j, string $osztaly): void {
        $info = @getimagesize($ut);
        if ($info === false) {
            throw new \Exception('nem olvasható képként');
        }
        [$szelesseg, $magassag] = [$info[0], $info[1]];
        if (!self::elferAMemoriaban($szelesseg, $magassag)) {
            throw new \Exception(sprintf('%d×%d képpont nem fér a memóriakorlátba (%s); nagyobb korláttal futtasd: '
                . 'php -d memory_limit=1G …', $szelesseg, $magassag, ini_get('memory_limit')));
        }
        $tajolas = $v['tipus'] === 'jpeg' ? $osztaly::exifOrientation($ut) : 1;

        $kicsi = null;
        if ($tajolas !== 1 && $tid !== null) {
            $kicsi = dirname($ut) . '/kicsi/' . $nev;
            if (!is_dir(dirname($kicsi)) || !is_writable(dirname($kicsi))) {
                throw new \Exception('a bélyegkép könyvtára hiányzik vagy nem írható (l. tools/photo-dir-check.php); '
                    . 'addig a képhez sem nyúlok, különben a bélyegképe oldalra fordulva maradna');
            }
        }

        $ujNagy = self::ideiglenes($ut);
        $ujKicsi = $kicsi !== null ? self::ideiglenes($kicsi) : null;
        try {
            $osztaly::kicsinyites($ut, $ujNagy, max($szelesseg, $magassag), self::TISZTITO_MINOSEG);
            $uj = @getimagesize($ujNagy);
            $vart = $tajolas >= 5 ? [$magassag, $szelesseg] : [$szelesseg, $magassag];
            if ($uj === false || $uj[2] !== $info[2] || [$uj[0], $uj[1]] !== $vart) {
                throw new \Exception('az újrakódolt kép nem az elvárt méretű vagy típusú');
            }
            if ($ujKicsi !== null) {
                $osztaly::kicsinyites($ujNagy, $ujKicsi, 120);
            }

            // A futás közben törölt képet nem hozzuk vissza, a bélyegképét sem.
            if (!self::megvan($ut)) {
                $j['kozben_eltunt']++;
                return;
            }

            // Az 5-8 tájolás álló képet jelent: a sorban tárolt (nyers, fekvő) méretet
            // megcseréljük — de csak ott, ahol még a nyers méret áll, így egy második futás
            // nem cseréli vissza. Lekérdezés-építővel, hogy az `updated_at` ne változzon. A név
            // bájtra pontos: a `filename` illesztése a kis- és nagybetűt nem különbözteti meg.
            if ($tajolas >= 5 && $tid !== null) {
                $j['meretcsere'] += DB::table('photos')
                    ->where('church_id', $tid)
                    ->whereRaw('BINARY `filename` = ?', [self::sorNev($nev)])
                    ->where('width', $szelesseg)
                    ->where('height', $magassag)
                    ->update(['width' => $magassag, 'height' => $szelesseg]);
            }

            if ($ujKicsi !== null) {
                if (!self::helyere($ujKicsi, $kicsi, $ut)) {
                    $j['kozben_eltunt']++;
                    return;
                }
                $j['kicsi_ujra']++;
            }
            if (!self::helyere($ujNagy, $ut, $ut)) {
                $j['kozben_eltunt']++;
                return;
            }
            $j['javitott']++;
            if ($ujKicsi !== null) {
                $j['elforgatott']++;
            }
        } finally {
            foreach ([$ujNagy, $ujKicsi] as $ideiglenes) {
                if ($ideiglenes !== null && is_file($ideiglenes)) {
                    @unlink($ideiglenes);
                }
            }
        }
    }

    /**
     * Elfér-e a kép újrakódolása a memóriakorlátban.
     *
     * A GD pixelenként 4 bájtot foglal, és a kicsinyítés csúcsán két kép él egyszerre (a
     * forrás és a cél, forgatásnál a cél és az elforgatott). A korlát túllépése végzetes
     * hiba, nem kivétel: a futás félbeszakadna, és a következő ugyanennél a fájlnál halna
     * el. A feltöltés óta tárolt képek legfeljebb 1200 pontosak; ez a régebbieknek szól.
     */
    private static function elferAMemoriaban(int $szelesseg, int $magassag): bool {
        $korlat = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($korlat <= 0) {
            return true;
        }
        $kell = (int) ($szelesseg * $magassag * 4 * 2.5) + 16 * 1024 * 1024;
        return memory_get_usage(true) + $kell <= $korlat;
    }

    /** Ideiglenes fájlnév a cél könyvtárában: a rename() csak ugyanazon a fájlrendszeren atomikus. */
    private static function ideiglenes(string $ut): string {
        return dirname($ut) . '/.tisztitas-' . bin2hex(random_bytes(6)) . '.tmp';
    }

    /** Megvan-e még a fájl — a stat-gyorstár nélkül, mert a futás közben változhatott. */
    private static function megvan(string $ut): bool {
        clearstatcache(true, $ut);
        return is_file($ut);
    }

    /**
     * Az ideiglenes fájlt a helyére teszi (atomikus rename, a cél jogosultságával), de csak
     * ha a kép ($orszem) még megvan: a futás közben törölt képet nem hozzuk vissza, false.
     * A vizsgálat és az átnevezés között mikroszekundumos ablak marad.
     */
    private static function helyere(string $ideiglenes, string $cel, string $orszem): bool {
        if (!self::megvan($orszem)) {
            return false;
        }
        if (self::megvan($cel)) {
            @chmod($ideiglenes, fileperms($cel) & 0777);
        }
        if (!@rename($ideiglenes, $cel)) {
            throw new \Exception('nem sikerült a helyére tenni: ' . basename($cel));
        }
        return true;
    }

    /**
     * Egy `photos` sor nélküli fájl: jelentjük, és kérésre töröljük.
     *
     * Csak képet törlünk. Ami nem kép, az a photo-audit.php dolga: ott kell átnézni, mielőtt
     * eltűnik. A friss képet sem töröljük: a feltöltés előbb a fájlt teszi a helyére, a sort
     * csak a feldolgozás után menti, és ha a futás épp ekkor ér ide, a frissen feltöltött kép
     * árvának látszik.
     */
    private static function arva(string $ut, string $nev, bool $torolheto, bool $lista, array &$j): void {
        $j['arva']++;
        $kep = in_array(strtolower(pathinfo(self::sorNev($nev), PATHINFO_EXTENSION)), self::KEP_KITERJESZTESEK, true);
        $friss = $kep && (int) @filemtime($ut) > time() - self::ARVA_TURELMI_IDO;
        if (!$kep) {
            $j['arva_nem_kep']++;
        } elseif ($friss) {
            $j['arva_friss']++;
        }
        if ($lista) {
            $j['lista'][] = $ut . (!$kep ? ' (árva, nem kép — l. tools/photo-audit.php)'
                : ($friss ? ' (árva, de friss: most nem törlöm)' : ' (árva)'));
        }
        if (!$torolheto || !$kep || $friss) {
            return;
        }
        // Ha közben már más törölte, az is jó.
        if (@unlink($ut) || !self::megvan($ut)) {
            $j['arva_torolve']++;
        } else {
            $j['hibak'][$ut] = 'az árva fájl nem törölhető';
        }
    }

    /** #946: a fájlnév a `photos` sorban — a függő kép `.fuggo` toldaléka nélkül. */
    private static function sorNev(string $nev): string {
        return str_ends_with($nev, \Eloquent\Photo::FUGGO_UTOTAG)
            ? substr($nev, 0, -strlen(\Eloquent\Photo::FUGGO_UTOTAG))
            : $nev;
    }

    /** Egy könyvtár bejegyzései, rendezve, a . és .. nélkül. */
    private static function bejegyzesek(string $konyvtar): array {
        $bejegyzesek = @scandir($konyvtar);
        return $bejegyzesek === false ? [] : array_values(array_diff($bejegyzesek, ['.', '..']));
    }

    /**
     * A JPEG szegmensei a képadat elejéig: jelölő => tartalom.
     *
     * Az SOS (0xDA) vagy EOI (0xD9) jelölőt még kiadja `null` tartalommal, aztán megáll.
     * Sérült vagy csonka fájlnál csendben abbahagyja.
     */
    private static function jpegSzegmensek($fh): \Generator {
        if (fread($fh, 2) !== "\xFF\xD8") {
            return;
        }
        while (true) {
            if (fread($fh, 1) !== "\xFF") {
                return;
            }
            // A jelölő előtt tetszőleges számú 0xFF töltőbájt állhat.
            do {
                $b = fread($fh, 1);
            } while ($b === "\xFF");
            if ($b === false || $b === '') {
                return;
            }
            $jel = ord($b);
            if ($jel === 0xDA || $jel === 0xD9) {
                yield $jel => null;
                return;
            }
            if ($jel === 0x01 || ($jel >= 0xD0 && $jel <= 0xD7)) {
                continue;   // hossz nélküli jelölők
            }
            $h = fread($fh, 2);
            if ($h === false || strlen($h) < 2) {
                return;
            }
            $hossz = unpack('n', $h)[1];
            if ($hossz < 2) {
                return;
            }
            $adat = $hossz > 2 ? fread($fh, $hossz - 2) : '';
            if ($adat === false || strlen($adat) < $hossz - 2) {
                return;
            }
            yield $jel => $adat;
        }
    }

    private static function jpegVizsgalat($fh, array &$v): void {
        $kepadat = false;
        $elsoExif = true;

        foreach (self::jpegSzegmensek($fh) as $jel => $adat) {
            if ($adat === null) {
                $kepadat = $jel === 0xDA;
                break;
            }
            if ($jel === 0xE1 && strncmp($adat, "Exif\0\0", 6) === 0) {
                $v['exif'] = true;
                $tiff = self::tiffAdatok(substr($adat, 6));
                $v['gps'] = $v['gps'] || $tiff['gps'];
                if ($elsoExif) {
                    $v['orientation'] = $tiff['orientation'];
                    $elsoExif = false;
                }
            } elseif ($jel === 0xE1 && (str_starts_with($adat, "http://ns.adobe.com/xap/1.0/\0")
                    || str_starts_with($adat, "http://ns.adobe.com/xmp/extension/\0"))) {
                $v['xmp'] = true;
            } elseif ($jel === 0xE2 && str_starts_with($adat, "MPF\0")) {
                // Több kép egy fájlban: a hozzáfűzött képeknek saját EXIF-jük van.
                $v['mpf'] = true;
            } elseif ($jel === 0xED) {
                $v['iptc'] = true;
            } elseif ($jel === 0xFE) {
                if (!str_starts_with($adat, self::GD_MEGJEGYZES)) {
                    $v['megjegyzes'] = true;
                }
            } elseif ($jel >= 0xE0 && $jel <= 0xEF
                    && $jel !== 0xE0                                                   // JFIF
                    && !($jel === 0xE2 && str_starts_with($adat, "ICC_PROFILE\0"))     // színprofil
                    && !($jel === 0xEE && str_starts_with($adat, 'Adobe'))) {          // színtér
                // Minden más alkalmazás-szegmens (Ducky, FlashPix, gyártói blokkok): nem
                // tudjuk, mit hordoz, tehát nem hagyjuk kint.
                $v['egyeb'] = true;
            }
        }

        /*
         * A kép vége (EOI) után nem állhat adat. A telefonok ide fűzik a mozgóképet és a
         * hangot (Samsung SEFT, Google Motion Photo), ide kerül a polyglot-fájlok
         * hasznos terhe is. A GD által írt fájl mindig EOI-ra végződik.
         */
        if ($kepadat) {
            $meret = (int) (fstat($fh)['size'] ?? 0);
            $n = min(512, $meret);
            if ($n > 0 && fseek($fh, -$n, SEEK_END) === 0) {
                $farok = rtrim((string) fread($fh, $n), "\0");
                if (!str_ends_with($farok, "\xFF\xD9")) {
                    $v['utana'] = true;
                }
            }
        }
    }

    private static function pngVizsgalat($fh, array &$v): void {
        fseek($fh, 8);
        while (true) {
            $fej = fread($fh, 8);
            if ($fej === false || strlen($fej) < 8) {
                return;
            }
            $hossz = unpack('N', $fej)[1];
            $tipus = substr($fej, 4, 4);
            if (in_array($tipus, ['tEXt', 'zTXt', 'iTXt', 'eXIf'], true)) {
                $v['png_szoveg'] = true;
            }
            if ($tipus === 'IEND') {
                fseek($fh, 4, SEEK_CUR);   // CRC
                if (rtrim((string) stream_get_contents($fh, 4096), "\0") !== '') {
                    $v['utana'] = true;
                }
                return;
            }
            if (fseek($fh, $hossz + 4, SEEK_CUR) !== 0) {
                return;
            }
        }
    }

    /**
     * Az Exif-blokk TIFF-részéből az IFD0 tájolása, és hogy van-e GPS-koordináta.
     *
     * Minden eltolást ellenőrzünk olvasás előtt: a PHP unpack()-ja a tartományon kívüli
     * eltolásra kivételt dob, a fájl pedig a feltöltőé — bármi lehet benne.
     */
    private static function tiffAdatok(string $t): array {
        $nincs = ['orientation' => 1, 'gps' => false];
        $n = strlen($t);
        if ($n < 8) {
            return $nincs;
        }
        $bajtsorrend = substr($t, 0, 2);
        if ($bajtsorrend === 'II') {
            [$s, $l] = ['v', 'V'];
        } elseif ($bajtsorrend === 'MM') {
            [$s, $l] = ['n', 'N'];
        } else {
            return $nincs;
        }
        if (unpack($s, $t, 2)[1] !== 42) {
            return $nincs;
        }

        $tajolas = 1;
        $tajolasMegvan = false;
        $gps = false;
        foreach (self::ifdBejegyzesek($t, unpack($l, $t, 4)[1], $s) as $e) {
            $cimke = unpack($s, $t, $e)[1];
            $tipus = unpack($s, $t, $e + 2)[1];
            if ($cimke === 0x0112) {
                // Az első címke dönt, és csak az egyelemű SHORT érvényes: a böngésző is csak
                // ezt veszi figyelembe (a LONG-ot és a többeleműt nem), és a képnek úgy kell
                // állnia, ahogy a feltöltő látta.
                if (!$tajolasMegvan && $tipus === 3 && unpack($l, $t, $e + 4)[1] === 1) {
                    $ertek = unpack($s, $t, $e + 8)[1];
                    if ($ertek >= 1 && $ertek <= 8) {
                        $tajolas = $ertek;
                    }
                }
                $tajolasMegvan = true;
            } elseif ($cimke === 0x8825) {
                // A GPS-IFD önmagában még nem koordináta (a kikapcsolt helymeghatározásnál
                // is lehet benne verziószám); a szélesség vagy hosszúság a lényeg.
                foreach (self::ifdBejegyzesek($t, unpack($l, $t, $e + 8)[1], $s) as $g) {
                    if (in_array(unpack($s, $t, $g)[1], [0x0002, 0x0004], true)) {
                        $gps = true;
                    }
                }
            }
        }
        return ['orientation' => $tajolas, 'gps' => $gps];
    }

    /** Egy IFD bejegyzéseinek eltolásai — csak azok, amik teljes egészükben beleférnek. */
    private static function ifdBejegyzesek(string $t, int $ifd, string $s): array {
        $n = strlen($t);
        if ($ifd < 8 || $ifd + 2 > $n) {
            return [];
        }
        $eltolasok = [];
        $db = unpack($s, $t, $ifd)[1];
        for ($i = 0; $i < $db; $i++) {
            $e = $ifd + 2 + 12 * $i;
            if ($e + 12 > $n) {
                break;
            }
            $eltolasok[] = $e;
        }
        return $eltolasok;
    }
}
