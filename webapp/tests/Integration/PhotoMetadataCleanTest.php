<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/JpegFixture.php';

/**
 * #947: a már feltöltött képek metaadat-tisztítása (tools/photo-metadata-clean.php).
 *
 * Élesben kb. 7200 kép került ki bájtra pontosan, metaadatostul, és a törölt képek fájljai
 * is kint maradtak. A tisztító alapból csak számol; `alkalmaz`-zal újrakódol, forgat,
 * újragyártja a bélyegképet; az árva fájlokat csak külön kérésre törli.
 *
 * Ideiglenes képfán fut, a sorok tranzakcióban jönnek létre és tűnnek el.
 */
final class PhotoMetadataCleanTest extends TestCase {

    private string $gyoker;
    private int $churchId;
    private string $konyvtar;

    protected function setUp(): void {
        DB::beginTransaction();

        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'Képtisztítás teszt', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
        ]);

        $this->gyoker = sys_get_temp_dir() . '/miserend-tisztitas-' . bin2hex(random_bytes(6));
        $this->konyvtar = $this->gyoker . '/' . $this->churchId;
        mkdir($this->konyvtar . '/kicsi', 0775, true);

        // tiszta: GD-ből jött, mint az eddig is újrakódolt képek
        $this->kep('tiszta.jpg', JpegFixture::negyszinu(300, 200), [300, 200]);
        // metaadatos, de fekvő
        $this->kep('exif.jpg', JpegFixture::xmpIptcMegjegyzessel(JpegFixture::exiffel(JpegFixture::negyszinu(300, 200), 1, JpegFixture::JELZO, 'II', false)), [300, 200]);
        // álló telefonos kép GPS-szel, a bélyegképe oldalra fordult
        $this->kep('allo.jpg', JpegFixture::exiffel(JpegFixture::negyszinu(400, 200), 6), [400, 200]);
        // törölt kép, aminek a fájljai kint maradtak
        file_put_contents($this->konyvtar . '/arva.jpg', JpegFixture::negyszinu(40, 20));
        file_put_contents($this->konyvtar . '/kicsi/arva.jpg', JpegFixture::negyszinu(20, 10));
    }

    protected function tearDown(): void {
        DB::rollBack();
        $this->torol($this->gyoker);
    }

    /** Alapból SEMMIT nem ír: se fájlt, se sort. A számok viszont pontosak. */
    public function testTheDryRunChangesNothing(): void {
        $elotte = $this->ujjlenyomat();

        $j = \PhotoMetadata::tisztit($this->gyoker);

        self::assertSame($elotte, $this->ujjlenyomat());
        self::assertSame(2, $j['szennyezett']);
        self::assertSame(2, $j['jelzok']['exif']);
        self::assertSame(1, $j['jelzok']['gps']);
        self::assertSame(1, $j['jelzok']['xmp']);
        self::assertSame(1, $j['jelzok']['tajolas']);
        self::assertSame(2, $j['arva']);
        self::assertSame(0, $j['javitott']);
        self::assertTrue(\PhotoMetadata::vanTennivalo($j));
        self::assertSame([], $j['lista'], 'útvonalat csak kérésre ír ki');
    }

    /**
     * A LÉNYEG: `alkalmaz`-zal a metaadat eltűnik, az álló kép állni fog, a bélyegképe is,
     * a sorban álló méret felcserélődik — és a második futás már nem talál semmit.
     */
    public function testApplyCleansRotatesAndIsIdempotent(): void {
        $tiszta = hash_file('sha1', $this->konyvtar . '/tiszta.jpg');

        $j = \PhotoMetadata::tisztit($this->gyoker, ['alkalmaz' => true]);

        self::assertSame(2, $j['javitott']);
        self::assertSame(1, $j['elforgatott']);
        self::assertSame(1, $j['kicsi_ujra']);
        self::assertSame(1, $j['meretcsere']);
        self::assertSame([], $j['hibak']);

        self::assertSame($tiszta, hash_file('sha1', $this->konyvtar . '/tiszta.jpg'), 'a tiszta képhez nem nyúlunk');
        foreach (['exif.jpg', 'allo.jpg'] as $nev) {
            self::assertStringNotContainsString(JpegFixture::JELZO, file_get_contents($this->konyvtar . '/' . $nev), $nev);
        }
        self::assertSame([200, 400], array_slice(getimagesize($this->konyvtar . '/allo.jpg'), 0, 2));
        self::assertSame('BRWG', JpegFixture::sarkok($this->konyvtar . '/allo.jpg'));
        self::assertSame('BRWG', JpegFixture::sarkok($this->konyvtar . '/kicsi/allo.jpg'));
        self::assertSame([300, 200], array_slice(getimagesize($this->konyvtar . '/exif.jpg'), 0, 2));

        $sor = DB::table('photos')->where('church_id', $this->churchId)->where('filename', 'allo.jpg')->first();
        self::assertSame([200, 400], [(int) $sor->width, (int) $sor->height]);
        self::assertNull($sor->updated_at, 'a tisztítás nem módosítás: az updated_at marad');

        // Az árvákhoz külön kérés nélkül nem nyúl.
        self::assertFileExists($this->konyvtar . '/arva.jpg');

        $masodik = \PhotoMetadata::tisztit($this->gyoker, ['alkalmaz' => true]);
        self::assertSame(0, $masodik['szennyezett']);
        self::assertSame(0, $masodik['javitott']);
        self::assertSame([200, 400], [(int) DB::table('photos')->where('filename', 'allo.jpg')->where('church_id', $this->churchId)->value('width'),
            (int) DB::table('photos')->where('filename', 'allo.jpg')->where('church_id', $this->churchId)->value('height')],
            'a második futás nem cseréli vissza a méretet');
    }

    /** A `limit` a próbafutáshoz: legfeljebb ennyi fájlt kódol újra. */
    public function testTheLimitCapsTheRewrites(): void {
        $j = \PhotoMetadata::tisztit($this->gyoker, ['alkalmaz' => true, 'limit' => 1]);

        self::assertSame(1, $j['javitott']);
        self::assertSame(2, $j['szennyezett']);
        self::assertTrue(\PhotoMetadata::vanTennivalo($j));
    }

    /** Az árva fájlokat csak külön kérésre törli; a sorral bíró képekhez nem nyúl. */
    public function testOrphansAreDeletedOnlyOnRequest(): void {
        file_put_contents($this->konyvtar . '/nem-kep.txt', 'valami');

        $j = \PhotoMetadata::tisztit($this->gyoker, ['arvak_torlese' => true, 'lista' => true]);

        self::assertSame(3, $j['arva']);
        self::assertSame(2, $j['arva_torolve']);
        self::assertFileDoesNotExist($this->konyvtar . '/arva.jpg');
        self::assertFileDoesNotExist($this->konyvtar . '/kicsi/arva.jpg');
        self::assertFileExists($this->konyvtar . '/nem-kep.txt', 'ami nem kép, azt a photo-audit.php-nak kell átnéznie');
        self::assertFileExists($this->konyvtar . '/exif.jpg');
        self::assertFileExists($this->konyvtar . '/kicsi/allo.jpg');
        self::assertNotEmpty(preg_grep('#/arva\.jpg \(árva\)$#', $j['lista']));
    }

    /** A nem írható könyvtárat jelenti és kihagyja (#893), nem hasal el rajta. */
    public function testAnUnwritableDirectoryIsReportedAndSkipped(): void {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('rootként a jogosultságok nem korlátoznak semmit');
        }
        $elotte = hash_file('sha1', $this->konyvtar . '/exif.jpg');
        chmod($this->konyvtar, 0555);

        try {
            $j = \PhotoMetadata::tisztit($this->gyoker, ['alkalmaz' => true, 'arvak_torlese' => true]);
        } finally {
            chmod($this->konyvtar, 0775);
        }

        self::assertContains($this->konyvtar, $j['nem_irhato']);
        self::assertSame($elotte, hash_file('sha1', $this->konyvtar . '/exif.jpg'));
        self::assertFileExists($this->konyvtar . '/arva.jpg');
        self::assertTrue(\PhotoMetadata::vanTennivalo($j));
    }

    /**
     * A memóriakorlátba nem férő képet kihagyja és jelenti, a többit megtisztítja. A korlát
     * túllépése végzetes hiba lenne: a futás félbeszakadna, és a következő ugyanott halna el.
     */
    public function testAnImageTooLargeForTheMemoryLimitIsSkippedAndReported(): void {
        $this->kep('nagy.jpg', JpegFixture::exiffel(JpegFixture::negyszinu(1700, 1700, 60), 6), [1700, 1700]);
        $nagy = $this->konyvtar . '/nagy.jpg';
        $elotte = hash_file('sha1', $nagy);

        // A kép (2 × 11,6 MB) még elférne, a becslés (45 MB) szerint viszont nem: ha a védelem
        // hiányzik, a teszt elbukik, de nem viszi magával az egész futást.
        $eredeti = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 40 * 1024 * 1024));
        try {
            $j = \PhotoMetadata::tisztit($this->gyoker, ['alkalmaz' => true]);
        } finally {
            ini_set('memory_limit', $eredeti);
        }

        self::assertArrayHasKey($nagy, $j['hibak']);
        self::assertStringContainsString('memóriakorlát', $j['hibak'][$nagy]);
        self::assertSame($elotte, hash_file('sha1', $nagy));
        self::assertSame(2, $j['javitott'], 'a többi képet ettől még megtisztítja');
        self::assertTrue(\PhotoMetadata::vanTennivalo($j));
    }

    /**
     * #946: a jóváhagyásra váró kép fájljai `.fuggo` néven állnak. Nem árvák: a tisztítás
     * őket is megtisztítja és forgatja, a nevük marad (nem kerülnek a nyilvános címükre).
     * A sor nélküli `.fuggo` viszont árva kép.
     */
    public function testAPendingPhotosFilesAreCleanedUnderTheirPendingName(): void {
        $tartalom = JpegFixture::exiffel(JpegFixture::negyszinu(400, 200), 6);
        file_put_contents($this->konyvtar . '/fuggo.jpg.fuggo', $tartalom);
        imagejpeg(imagescale(imagecreatefromstring($tartalom), 60), $this->konyvtar . '/kicsi/fuggo.jpg.fuggo');
        DB::table('photos')->insert([
            'church_id' => $this->churchId, 'filename' => 'fuggo.jpg', 'title' => 'függő', 'status' => 'pending',
            'flag' => 'n', 'weight' => 0, 'width' => 400, 'height' => 200,
        ]);
        file_put_contents($this->konyvtar . '/elutasitott.jpg.fuggo', JpegFixture::negyszinu(40, 20));

        $j = \PhotoMetadata::tisztit($this->gyoker, ['alkalmaz' => true, 'arvak_torlese' => true]);

        self::assertSame([], $j['hibak']);
        self::assertSame(3, $j['javitott'], 'exif.jpg, allo.jpg és a függő kép');
        self::assertStringNotContainsString(JpegFixture::JELZO, file_get_contents($this->konyvtar . '/fuggo.jpg.fuggo'));
        self::assertSame('BRWG', JpegFixture::sarkok($this->konyvtar . '/fuggo.jpg.fuggo'));
        self::assertSame('BRWG', JpegFixture::sarkok($this->konyvtar . '/kicsi/fuggo.jpg.fuggo'));
        self::assertFileDoesNotExist($this->konyvtar . '/fuggo.jpg', 'nem kerülhet a nyilvános nevére');
        self::assertFileDoesNotExist($this->konyvtar . '/kicsi/fuggo.jpg');
        $sor = DB::table('photos')->where('church_id', $this->churchId)->where('filename', 'fuggo.jpg')->first();
        self::assertSame([200, 400], [(int) $sor->width, (int) $sor->height]);

        self::assertFileDoesNotExist($this->konyvtar . '/elutasitott.jpg.fuggo', 'a sor nélküli függő fájl árva');
        self::assertSame(3, $j['arva_torolve']);
    }

    private function kep(string $nev, string $tartalom, array $meret): void {
        file_put_contents($this->konyvtar . '/' . $nev, $tartalom);
        // A bélyegkép mindig GD-ből jött: metaadat nincs rajta, de a nyers irányt viszi.
        $kicsi = imagecreatefromstring($tartalom);
        imagejpeg(imagescale($kicsi, 60), $this->konyvtar . '/kicsi/' . $nev);
        DB::table('photos')->insert([
            'church_id' => $this->churchId, 'filename' => $nev, 'title' => $nev,
            'flag' => 'n', 'weight' => 0, 'width' => $meret[0], 'height' => $meret[1],
        ]);
    }

    private function ujjlenyomat(): array {
        $u = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->gyoker, FilesystemIterator::SKIP_DOTS)) as $f) {
            $u[$f->getPathname()] = hash_file('sha1', $f->getPathname());
        }
        ksort($u);
        $u['sorok'] = DB::table('photos')->where('church_id', $this->churchId)->orderBy('id')
            ->get(['filename', 'width', 'height'])->map(fn($sor) => (array) $sor)->all();
        return $u;
    }

    private function torol(string $ut): void {
        if (!is_dir($ut)) {
            return;
        }
        @chmod($ut, 0775);
        foreach (scandir($ut) as $bejegyzes) {
            if ($bejegyzes === '.' || $bejegyzes === '..') continue;
            $teljes = $ut . '/' . $bejegyzes;
            is_dir($teljes) ? $this->torol($teljes) : @unlink($teljes);
        }
        @rmdir($ut);
    }
}
