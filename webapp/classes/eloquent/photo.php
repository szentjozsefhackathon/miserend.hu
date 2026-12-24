<?php

namespace Eloquent;

class Photo extends \Illuminate\Database\Eloquent\Model {

    protected $table = 'photos';
    public $timestamps = true; // Enable automatic timestamp handling
    
    protected $fillable = ['church_id', 'filename', 'title', 'weight', 'flag', 'height', 'width'];
    
    protected $urlToPhotos = '/kepek/templomok';
    protected $appends = array('pathToPhoto', 'url', 'smallUrl');

    public function church() {
        return $this->belongsTo('\Eloquent\Church');
    }

    public function scopeOrdered($query) {

        return $query->orderBy('flag')
                        ->orderByRaw("CASE WHEN height/width > 1 THEN 1 ELSE 0 END desc")
                        ->orderBy("weight")
                        ->orderBy("id");
    }

    public function scopeBig($query) {
        return $query->where(function ($query) {
                    $query->where('width', '>', 100)
                            ->where('height', '>=', 600);
                });
    }

    /*
     * Álló kép: magasabb, mint széles. A `where('height', '>', 'width')` a „width"-et
     * szövegként kötötte be, az adatbázis 0-ra alakította, és a feltétel `height > 0`
     * lett: minden méretes kép „álló" volt. Oszlopot oszloppal a whereColumn() vet össze.
     */
    public function scopeVertical($query) {
        return $query->whereColumn('height', '>', 'width');
    }

    public function getUrlAttribute($value) {
        return $this->urlToPhotos . "/" . $this->church_id . "/" . $this->filename;
    }

    public function getPathToPhotosAttribute($value) {
        return PATH . 'kepek/templomok';
    }

    public function getSmallUrlAttribute($value) {
        return $this->urlToPhotos . "/" . $this->church_id . "/kicsi/" . $this->filename;
    }

    /**
     * #947: a törölt kép fájljai is tűnjenek el.
     *
     * Eddig itt `unset($file)` állt `unlink()` helyett: a sor törlődött, a nagy kép és a
     * bélyegkép viszont a lemezen maradt, és a régi URL-jén továbbra is bárki letölthette.
     * A szerkesztő közben azt írja, hogy a törlés „visszavonhatatlan".
     *
     * A fájlt csak akkor töröljük, ha más sor nem hivatkozik rá: a régi adatban három
     * templom+fájlnév pár van, amire két sor mutat.
     *
     * Az összevetés bájtra pontos. A `filename` oszlop illesztése (utf8mb4_unicode_ci) a kis-
     * és nagybetűt, az ékezetet nem különbözteti meg, a lemez viszont igen: a régi adatban öt
     * templom+fájlnév pár csak a betű méretében tér el (pl. `veroce2.jpg` és `veroce2.JPG`),
     * és ezek külön fájlok. Az illesztés szerint a törölt kép fájlja „használatban" maradt.
     */
    public function delete() {
        $fajlnev = (string) ($this->attributes['filename'] ?? '');
        $torolve = parent::delete();

        // A basename-összevetés a régi, kézzel bevitt soroknak szól: a fájlnév ne
        // vezethessen ki a templom könyvtárából.
        if ($torolve && $fajlnev !== '' && $fajlnev === basename($fajlnev)
                && !self::where('church_id', $this->church_id)->whereRaw('BINARY `filename` = ?', [$fajlnev])->exists()) {
            $konyvtar = $this->pathToPhotos . "/" . $this->church_id;
            foreach ([$konyvtar . "/" . $fajlnev, $konyvtar . "/kicsi/" . $fajlnev] as $fajl) {
                if (is_file($fajl) && !@\unlink($fajl)) {
                    error_log('[miserend] a törölt kép fájlja nem törölhető: ' . $fajl);
                }
            }
        }

        return $torolve;
    }

    /*/
     * Ha nincs a kép méretéről adat, akkor kitaláljuk és elmentjük.
     * @return boolean
     */
    function updateSize() {
        $file = "kepek/templomok/" . $this->church_id . "/" . $this->filename;

        if (file_exists($file)) {
            if (preg_match('/(jpg|jpeg)$/i', $file)) {
                $src_img = @\imagecreatefromjpeg($file);
                if ($src_img !== false) {
                    $this->height = @\imagesy($src_img);  # original height
                    $this->width = @\imagesx($src_img);  # original width
                    \imagedestroy($src_img); // Free memory
                    if ($this->height != '' AND $this->width != '') {
                        $this->save();
                        return true;
                    } else {
                        echo "A képnek nincs mérete: ". $file . "<br>\n";
                    }
                } else {
                    echo "A kép nem olvasható: " . $file . "<br>\n";
                }
            } else {            
                    echo "A kép nem jpg: " . $file . "<br>\n";
            }
        } else {            
                echo "Hiányzó kép: " . $file . "<br>\n";
        }
        return false;        
    }
    
    function uploadFile($inputFile) {
        // Check for upload errors, but be more flexible for API uploads
        if (isset($inputFile["error"]) && $inputFile["error"] != UPLOAD_ERR_OK) {
            $error_messages = [
                UPLOAD_ERR_INI_SIZE => 'The uploaded file exceeds the upload_max_filesize directive in php.ini.',
                UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the MAX_FILE_SIZE directive.',
                UPLOAD_ERR_PARTIAL => 'The uploaded file was only partially uploaded.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder.',
                UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
                UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.'
            ];
            $error_msg = isset($error_messages[$inputFile["error"]]) ? 
                $error_messages[$inputFile["error"]] : 
                "Unknown upload error: " . $inputFile["error"];
            throw new \Exception($error_msg);
        }
        if (!isset($this->church_id)) {
            throw new \Exception("There is no `church_id` yet.");
        }
        if (!isset($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            throw new \Exception('Missing AJAX header. Invalid request.');
        }
        
        // Debug: log file information for troubleshooting
        error_log("Photo upload debug: " . json_encode([
            'name' => $inputFile['name'] ?? 'N/A',
            'size' => $inputFile['size'] ?? 'N/A',
            'type' => $inputFile['type'] ?? 'N/A',
            'error' => $inputFile['error'] ?? 'N/A',
            'tmp_name_exists' => isset($inputFile['tmp_name']) ? file_exists($inputFile['tmp_name']) : false
        ]));
        
        // Get dynamic file size limit
        $maxFileSize = $this->getMaxFileSize();
        if ($inputFile["size"] > $maxFileSize) {
            $maxSizeMB = round($maxFileSize / 1024 / 1024, 2);
            $actualSizeMB = round($inputFile["size"] / 1024 / 1024, 2);
            throw new \Exception("File size is too big! Maximum allowed: {$maxSizeMB} MB, uploaded: {$actualSizeMB} MB");
        }
        /*
         * #709: a típust a FÁJL TARTALMÁBÓL állapítjuk meg, nem abból, amit a
         * kliens állít magáról.
         *
         * Eddig két hiba ért össze, és távoli kódfuttatás lett belőle:
         *   1. az ellenőrzés az $inputFile['type']-ot nézte, ami a kliens által
         *      küldött Content-Type — bármit be lehet írni oda;
         *   2. a kiterjesztés a kliens FÁJLNEVÉBŐL jött, változtatás nélkül,
         *      tehát a .php megmaradt.
         * A fájl így a web által kiszolgált kepek/ könyvtárba került .php néven,
         * ahol az Apache lefuttatta. Kimértem: a feltöltött PHP tényleg lefutott.
         *
         * Mostantól a getimagesize() dönt (a MOZGATÁS ELŐTT), és a kiterjesztést
         * is a felismert képtípusból képezzük — a kliens fájlnevéből semmit nem
         * veszünk át.
         *
         * FIGYELEM: a getimagesize() önmagában nem elég. Egy „polyglot" fájl
         * lehet érvényes GIF-fejlécű ÉS futtatható PHP egyszerre. Ezért a
         * kiszolgálás oldalán is van védelem (webapp/kepek/.htaccess és a vhost):
         * a képkönyvtárból csak kép-kiterjesztésű fájl adható ki. A kettő együtt
         * véd; egyik sem hagyható el.
         */
        $safeExtension = self::safeExtensionFor($inputFile['tmp_name']);
        // Még a MOZGATÁS előtt: a memóriakorlát túllépése végzetes hiba, nem kivétel, tehát a
        // lenti takarítás nem futna le, és az eredeti (GPS-szel együtt) nyilvánosan kint maradna.
        self::biztositMemoriat($inputFile['tmp_name']);

        /*
         * #893: a templom könyvtárát ÉS a `kicsi/` alkönyvtárát külön-külön kell
         * megkövetelni, még a fájl mozgatása előtt.
         *
         * Eddig a `kicsi/` csak akkor jött létre, ha a templom könyvtára is épp akkor
         * született. Ha a könyvtár már megvolt, de a `kicsi/` nem, a feltöltés SIKERT
         * jelentett: a nagy kép és az adatbázis-sor elkészült, a bélyegkép viszont nem.
         * Kimértem — a válasz „Elmentettük", a naplóban meg
         * `imagepng(.../kicsi/...): Failed to open stream: No such file or directory`.
         * A templom oldalán ilyenkor törött kép áll, és senki nem tud róla.
         */
        $konyvtar = $this->pathToPhotos . "/" . $this->church_id;
        self::keszenAllKonyvtar($konyvtar);
        self::keszenAllKonyvtar($konyvtar . "/kicsi");
        // #709: a kiterjesztés a FELISMERT képtípusból jön, nem a kliens fájlnevéből.
        $Random_Number = rand(0, 9999999999); //Random number to be added to name.
        $this->filename = $Random_Number . $safeExtension; //new file name
                
        // Handle both regular uploads and API uploads (temporary files)
        $target_path = $konyvtar . "/" . $this->filename;
        $move_success = false;
        
        // Check if this is a real uploaded file or a temporary file (from API)
        if (\is_uploaded_file($inputFile['tmp_name'])) {
            // This is a real uploaded file, use move_uploaded_file
            $move_success = \move_uploaded_file($inputFile['tmp_name'], $target_path);
        } else {
            // This is a temporary file (from API), use rename or copy
            $move_success = \rename($inputFile['tmp_name'], $target_path);
        }
        
        if (!$move_success) {
            $exception = "Could not move the file to its new place.";
            if(!file_exists($inputFile['tmp_name'])) 
                $exception .= " Because ".$inputFile['tmp_name']." does not exists";
            if(file_exists($target_path))
                    $exception .= " Because ".$target_path." already exists.";
            if(!is_writable(dirname($target_path)))
                    $exception .= " Because ".dirname($target_path)." is not writable.";
            // #860: itt egy `\printr($inputFile)` állt, ami a nyers $_FILES bejegyzést —
            // benne a szerver ideiglenes útvonalával — a válaszba echózta. A konkrét okot
            // az $exception fentebb amúgy is tartalmazza, ez csak szivárgás volt.
            throw new \Exception($exception);
        }

        $kimenet = $target_path;
        $kimenet1 = $konyvtar . "/kicsi/" . $this->filename;

        /*
         * #709: ha a feldolgozás elhasal, NE maradjon ott a fájl.
         *
         * A getimagesize() átenged olyat is, amit a GD utána már nem tud
         * megnyitni — tipikusan a „polyglot" fájlokat, amik érvényes képfejlécet
         * hordoznak, de mögötte más van. Eddig ilyenkor a kicsinyítés dobott egy
         * belső GD-hibát, a fájl viszont már kint volt a lemezen, adatbázis-sor
         * nélkül. Kimértem: pontosan ez történt.
         *
         * Kép-kiterjesztéssel ez önmagában nem futtatható, de akkor sem hagyjuk
         * ott: takarítunk, és érthető hibát adunk.
         */
        try {
            $info = \getimagesize($kimenet);
            if ($info === false) {
                throw new \Exception("A feltöltött fájl mégsem olvasható képként.");
            }

            /*
             * #945: a telefon az álló képet fekvő pixelekkel és egy EXIF-tájolásjelzővel
             * menti. A getimagesize() a nyers (fekvő) méretet adja; az adatbázisba az
             * eredeti méret kerül, de már a látható tájolás szerint.
             */
            $tajolas = $info[2] === IMAGETYPE_JPEG ? self::exifOrientation($kimenet) : 1;
            [$this->width, $this->height] = $tajolas >= 5 ? [$info[1], $info[0]] : [$info[0], $info[1]];

            /*
             * #945/#947: a nagy képet is MINDIG újrakódoljuk, nem csak 1200×800 fölött.
             *
             * Eddig a kisebb kép bájtra pontosan került ki a nyilvános címére, minden
             * metaadatával (gépmodell, készítés ideje, MakerNote, XMP, akár GPS). Az
             * újrakódolás közben a tájolást is alkalmazzuk, és a GD semmilyen metaadatot
             * nem ír vissza. Kicsinyíteni továbbra is csak 1200 fölött kell.
             *
             * A bélyegkép már a megtisztított, álló nagy képből készül — azon nincs
             * tájolásjelző, tehát nem forgatjuk kétszer.
             */
            $this->kicsinyites($kimenet, $kimenet, 1200);
            $this->kicsinyites($kimenet, $kimenet1, 120);

            // Save the photo record to the database
            $this->save();
        } catch (\Throwable $e) {
            @\unlink($kimenet);
            @\unlink($kimenet1);
            /*
             * #893: a valódi okot eddig elnyelte ez az ág — a `$e` felhasználatlan volt.
             * A felhasználónak adott mondat („sérült vagy nem valódi képfájl") csak az
             * esetek egy részére igaz: ha a bélyegkép azért nem készült el, mert nem
             * lehetett kiírni, akkor a képére fogtuk a szerver hibáját. A napló mostantól
             * megmondja, melyikről van szó.
             */
            error_log('[miserend] képfeldolgozás elhasalt (templom: ' . $this->church_id . ', fájl: '
                . basename($kimenet) . '): ' . $e->getMessage());
            throw new \Exception("A képet nem sikerült feldolgozni, ezért nem mentettük el. "
                . "Valószínűleg sérült vagy nem valódi képfájl.");
        }
    }
    
    private function getMaxFileSize() {
        // Helper function to convert PHP ini values to bytes
        $convertToBytes = function($val) {
            $val = trim($val);
            $last = strtolower($val[strlen($val)-1]);
            $val = (int) $val;
            switch($last) {
                case 'g':
                    $val *= 1024;
                case 'm':
                    $val *= 1024;
                case 'k':
                    $val *= 1024;
            }
            return $val;
        };
        
        // Get PHP upload limits
        $upload_max_bytes = $convertToBytes(ini_get('upload_max_filesize'));
        $post_max_bytes = $convertToBytes(ini_get('post_max_size'));
        
        // The effective limit is the smallest of PHP limits
        $php_limit = min($upload_max_bytes, $post_max_bytes);
        
        // Return the smallest limit
        return $php_limit;
    }

    /**
     * #709: milyen kiterjesztéssel menthető el biztonságosan ez a fájl?
     *
     * A döntés KIZÁRÓLAG a fájl tartalmán alapul — se a kliens fájlnevét, se az
     * általa küldött Content-Type-ot nem vesszük figyelembe. Ez a védelem lelke:
     * a támadás pontosan azon múlt, hogy a `.php` kiterjesztés a kliens
     * fájlnevéből átjött, a típusellenőrzés pedig a kliens állítását hitte el.
     *
     * Külön, statikus függvény, mert így adatbázis és képkönyvtár nélkül,
     * önmagában tesztelhető — a biztonsági állítások ne múljanak azon, hogy a
     * futtató környezetben írható-e a kepek/ könyvtár.
     *
     * @return string a pontot is tartalmazó kiterjesztés, pl. ".jpg"
     * @throws \Exception ha a fájl nem kép, vagy nem engedett formátum
     */
    static function safeExtensionFor(string $path): string {
        $imageInfo = @\getimagesize($path);
        if ($imageInfo === false) {
            throw new \Exception("A feltöltött fájl nem kép.");
        }

        $allowedTypes = [
            IMAGETYPE_JPEG => '.jpg',
            IMAGETYPE_PNG  => '.png',
            IMAGETYPE_GIF  => '.gif',
        ];

        if (!isset($allowedTypes[$imageInfo[2]])) {
            throw new \Exception("Nem támogatott képformátum. Csak JPEG, PNG és GIF tölthető fel.");
        }

        return $allowedTypes[$imageInfo[2]];
    }

    /** Eddig emeljük a memóriakorlátot egy nagy kép kedvéért; az API-kérések ugyanennyit kapnak. */
    const FELTOLTES_MEMORIA = '256M';

    /**
     * Ennyi memória kell a feltöltött kép feldolgozásához: a GD képpontonként 4 bájton tartja
     * a forrást, mellette a legfeljebb 1200 pontos cél és az elforgatott példánya él.
     */
    static function memoriaIgeny(int $szelesseg, int $magassag): int {
        return (int) ($szelesseg * $magassag * 4 * 1.05) + 2 * 1200 * 1200 * 4 + 8 * 1024 * 1024;
    }

    /** Megemeli a korlátot, ha kell. @throws \Exception ha a kép a megemeltbe sem fér bele */
    private static function biztositMemoriat(string $fajl): void {
        [$szelesseg, $magassag] = \getimagesize($fajl);
        $kell = memory_get_usage(true) + self::memoriaIgeny($szelesseg, $magassag);
        $korlat = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($korlat <= 0 || $kell <= $korlat) {
            return;
        }
        if ($kell > max($korlat, ini_parse_quantity(self::FELTOLTES_MEMORIA))) {
            throw new \Exception("A kép túl nagy felbontású ({$szelesseg}×{$magassag} képpont). "
                . 'Kérjük, kicsinyítsd le, és töltsd fel újra.');
        }
        ini_set('memory_limit', self::FELTOLTES_MEMORIA);
    }

    /**
     * #709 mellékága: ez a függvény FIXEN imagecreatefromjpeg()-et hívott.
     *
     * Vagyis a dokumentáltan engedett négy formátumból csak a JPEG működött: a
     * GIF- és PNG-feltöltés idáig eljutott, majd itt elhasalt egy belső
     * GD-hibával. Meg is látszik az adaton: 29314 jpg mellett 9 gif és 0 png.
     *
     * Mostantól a forrás TÉNYLEGES típusa dönti el az olvasót, és ugyanabban a
     * formátumban írunk vissza — különben JPEG-tartalom kerülne .gif nevű
     * fájlba. A PNG átlátszóságát megtartjuk.
     *
     * #945: a JPEG EXIF-tájolását alkalmazzuk. A GD a jelzőt nem olvassa, és
     * metaadatot sem ír vissza, ezért eddig minden újrakódolás véglegesen oldalra
     * fordította az álló telefonos képet. Előbb kicsinyítünk, utána forgatunk: így
     * a memóriaigény a mai szinten marad (12 MP-nél kimérve 62 MB, fordított
     * sorrendben 102 MB a 128 MB-os korláthoz).
     *
     * #947: a kimenet friss GD-kódolás: nincs rajta EXIF, GPS, XMP, IPTC, színprofil
     * vagy idegen megjegyzés. A JPEG minősége eddig a GD alapértéke (75) volt; mivel
     * mostantól a kis képek is átmennek rajta, 85-öt adunk meg.
     */
    static function kicsinyites($forras, $kimenet, $max, int $minoseg = 85) {

        if (!isset($max))
            $max = 120;# maximum size of 1 side of the picture.

        $info = @\getimagesize($forras);
        if ($info === false) {
            throw new \Exception("A kép nem olvasható: " . basename($forras));
        }

        // A jelzőt a dekódolás ELŐTT olvassuk ki — a $forras és a $kimenet lehet ugyanaz.
        $tajolas = $info[2] === IMAGETYPE_JPEG ? self::exifOrientation($forras) : 1;

        switch ($info[2]) {
            case IMAGETYPE_JPEG: $src_img = @\imagecreatefromjpeg($forras); break;
            case IMAGETYPE_PNG:  $src_img = @\imagecreatefrompng($forras);  break;
            case IMAGETYPE_GIF:  $src_img = @\imagecreatefromgif($forras);  break;
            default:
                throw new \Exception("Nem támogatott képformátum a kicsinyítéshez.");
        }

        if (!$src_img) {
            throw new \Exception("A képet nem sikerült megnyitni: " . basename($forras));
        }

        $oh = \imagesy($src_img);  # original height
        $ow = \imagesx($src_img);  # original width

        $new_h = $oh;
        $new_w = $ow;

        if ($oh > $max || $ow > $max) {
            $r = $oh / $ow;
            $new_h = ($oh > $ow) ? $max : $max * $r;
            $new_w = $new_h / $r;
        }

        // A tört méretet eddig a PHP csonkolta, „elveszíti a pontosságot" figyelmeztetéssel.
        // Ugyanígy csonkolunk, csak kimondva — és a nagyon keskeny kép se legyen 0 széles.
        $new_w = max(1, (int) $new_w);
        $new_h = max(1, (int) $new_h);

        // note TrueColor does 256 and not.. 8
        $dst_img = \imagecreatetruecolor($new_w, $new_h);

        // PNG/GIF: az átlátszóság elveszne, ha nem jelezzük külön a GD-nek.
        if ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_GIF) {
            \imagealphablending($dst_img, false);
            \imagesavealpha($dst_img, true);
        }

        \imagecopyresampled($dst_img, $src_img, 0, 0, 0, 0, $new_w, $new_h, \imagesx($src_img), \imagesy($src_img));
        // A forrást a forgatás előtt elengedjük, így egyszerre legfeljebb két kép él.
        // (PHP 8 óta az unset() szabadít fel; az imagedestroy() hatástalan.)
        unset($src_img);

        $dst_img = self::applyOrientation($dst_img, $tajolas);

        // Ugyanabban a formátumban írunk vissza, amilyen a forrás volt.
        //
        // #893: a GD `false`-szal jelzi, ha nem tudott írni (nincs meg a könyvtár, nem
        // írható, betelt a lemez). Eddig ez a visszatérési érték elveszett, ezért a hívó
        // sikeresnek látta a kicsinyítést akkor is, ha egyetlen bájt sem került ki.
        switch ($info[2]) {
            case IMAGETYPE_PNG: $sikerult = \imagepng($dst_img, "$kimenet");  break;
            case IMAGETYPE_GIF: $sikerult = \imagegif($dst_img, "$kimenet");  break;
            default:            $sikerult = \imagejpeg($dst_img, "$kimenet", $minoseg); break;
        }

        // Free up memory
        \imagedestroy($dst_img);

        if ($sikerult !== true) {
            throw new \Exception("A képet nem sikerült kiírni: " . basename($kimenet));
        }
    }

    /**
     * #945: a JPEG EXIF-tájolása (1..8); 1, ha nincs vagy nem értelmezhető.
     *
     * Mindig a saját olvasó dönt (\PhotoMetadata::orientation()), az `exif` bővítmény nem: a
     * kettő a hibás címkéken (LONG típus, kételemű vagy kétszer szereplő címke) eltér, és a
     * saját olvasó úgy dönt, ahogy a böngésző. Ha élesben a bővítmény forgatna, a fejlesztői
     * és a CI-környezetben pedig a saját olvasó, a tesztek nem azt mérnék, ami élesben fut.
     * A tisztító is ezzel az olvasóval jelöli meg a forgatandó képet.
     */
    static function exifOrientation(string $ut): int {
        return \PhotoMetadata::orientation($ut);
    }

    /**
     * #945: az EXIF-tájolás alkalmazása a képre, hogy a pixelek álljanak úgy, ahogy a
     * képet látni kell. A GD imagerotate() szöge az óramutatóval ELLENTÉTES.
     *
     *   2: tükrözés vízszintesen      6: 90° jobbra
     *   3: 180°                       7: 90° balra + tükrözés
     *   4: tükrözés függőlegesen      8: 90° balra
     *   5: 90° jobbra + tükrözés      egyéb: változatlan
     */
    static function applyOrientation(\GdImage $kep, int $tajolas): \GdImage {
        switch ($tajolas) {
            case 2: \imageflip($kep, IMG_FLIP_HORIZONTAL); return $kep;
            case 3: return self::forgat($kep, 180);
            case 4: \imageflip($kep, IMG_FLIP_VERTICAL); return $kep;
            case 5: $kep = self::forgat($kep, 270); \imageflip($kep, IMG_FLIP_HORIZONTAL); return $kep;
            case 6: return self::forgat($kep, 270);
            case 7: $kep = self::forgat($kep, 90); \imageflip($kep, IMG_FLIP_HORIZONTAL); return $kep;
            case 8: return self::forgat($kep, 90);
            default: return $kep;
        }
    }

    private static function forgat(\GdImage $kep, int $fok): \GdImage {
        $elforgatott = \imagerotate($kep, $fok, 0);
        if ($elforgatott === false) {
            throw new \Exception("A képet nem sikerült elforgatni.");
        }
        return $elforgatott;
    }

    /**
     * #893: a képkönyvtár legyen meg és legyen írható — vagy derüljön ki, miért nem.
     *
     * A `webapp/kepek` az egyetlen hoszt-bind mount (`docker/compose.yml:180`), a
     * konténer pedig `www-data`-ként fut (`compose.yml:187`): a jogosultság a HOSZTON
     * dől el, és a kód nem tudja megjavítani — a `chown`-hoz tulajdonosnak kellene
     * lenni. Amit tehetünk, az kettő: a felhasználó kapjon érthető mondatot, a napló
     * pedig a tényeket. Enélkül a hiba egy angol félmondat egy gondnok észrevételében,
     * és minden vizsgálat nulláról indul.
     */
    private static function keszenAllKonyvtar(string $ut): void {
        /*
         * A stat-gyorstár ürítése nem óvatoskodás: a fejlesztői példányon kimértem, hogy
         * egy Apache-munkásfolyamat `is_dir()`-je IGAZ-at adott egy közben megszűnt
         * könyvtárra. A `mkdir` így el sem indult, a hiba pedig csak három lépéssel
         * később, a bélyegkép írásánál jött elő — pont abban a formában, amit ez a
         * javítás meg akar szüntetni.
         */
        \clearstatcache(true, $ut);

        // A harmadik feltétel nem felesleges: két párhuzamos feltöltés versenyezhet,
        // és a vesztes `mkdir`-je azért ad `false`-t, mert a könyvtár közben elkészült.
        if (!is_dir($ut) && !@mkdir($ut, 0775, true) && !is_dir($ut)) {
            error_log('[miserend] képkönyvtár: nem hozható létre — ' . self::konyvtarAllapot($ut));
            throw new \Exception("A képkönyvtár nem hozható létre a szerveren, ezért a kép most nem menthető. "
                . "Jeleztük az üzemeltetésnek.");
        }

        if (!is_writable($ut)) {
            error_log('[miserend] képkönyvtár: nem írható — ' . self::konyvtarAllapot($ut));
            throw new \Exception("A képkönyvtár nem írható a szerveren, ezért a kép most nem menthető. "
                . "Jeleztük az üzemeltetésnek; kérlek, próbáld meg később.");
        }
    }

    /**
     * #893: amit a naplóba írunk egy könyvtár-hibánál.
     *
     * Pontosan az, amiből eldönthető, hogy jogosultsági baj van-e vagy más: kié a
     * könyvtár, mi a módja, ki futtat minket, és a szülőbe bele lehet-e írni.
     */
    private static function konyvtarAllapot(string $ut): string {
        \clearstatcache(true, $ut);
        $szulo = \dirname($ut);

        return \json_encode([
            'ut'           => $ut,
            'letezik'      => \is_dir($ut),
            'jogosultsag'  => \is_dir($ut) ? \substr(\sprintf('%o', \fileperms($ut)), -4) : null,
            'tulajdonos'   => \is_dir($ut) ? (\fileowner($ut) . ':' . \filegroup($ut)) : null,
            'szulo'        => $szulo,
            'szulo_irhato' => \is_dir($szulo) ? \is_writable($szulo) : false,
            'futo_uid'     => \function_exists('posix_geteuid') ? \posix_geteuid() : null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

}
