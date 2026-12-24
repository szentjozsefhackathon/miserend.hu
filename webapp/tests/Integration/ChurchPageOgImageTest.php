<?php

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

/**
 * A valódi templomoldal (Html\Church\Church) og:image-e.
 *
 * A `ChurchOgImageTest` csak a segédfüggvényeket méri. Ez a teszt a lapot magát építi
 * fel, tehát elbukik, ha a konstruktor megint rossz mezőt olvas, vagy nem a kiválasztott
 * képet teszi ki.
 *
 * Tranzakcióban fut, saját templom-sorral. A lap külső szolgáltatásokat is hív
 * (liturgikus naptár, Overpass): ezeket a teszt idejére kikapcsolom. A lap régi kódja
 * dinamikus property-ket hoz létre (PHP 8.2 óta elavult); ezek nem ide tartoznak, ezért
 * az elavulási jelzéseket itt nem gyűjtöm.
 */
#[IgnoreDeprecations]
final class ChurchPageOgImageTest extends TestCase {

    private int $churchId;

    /** @var array<int, int>|null */
    private $eredetiTids;

    /** @var string|false */
    private $eredetiOffline;

    protected function setUp(): void {
        parent::setUp();
        DB::beginTransaction();

        // A lap a load.php globálisát olvassa, a tesztek viszont nem azt töltik be.
        $this->eredetiTids = $GLOBALS['_tidsToWorkWith'] ?? null;
        $GLOBALS['_tidsToWorkWith'] = [];

        $this->eredetiOffline = getenv('EXTERNAL_APIS_OFFLINE');
        putenv('EXTERNAL_APIS_OFFLINE=1');

        $this->churchId = (int) DB::table('templomok')->insertGetId([
            'nev' => 'og:image teszt', 'ok' => 'i', 'lat' => 47.0, 'lon' => 19.0,
            'cim' => '', 'plebania' => '', 'leiras' => '', 'megjegyzes' => '',
            'misemegj' => '', 'bucsu' => '', 'kontakt' => '', 'kontaktmail' => '',
            'adminmegj' => '', 'log' => '', 'letrehozta' => '', 'modositotta' => '',
            'moddatum' => '0000-00-00 00:00:00', 'frissites' => date('Y-m-d'),
            // Így a lap nem próbálja meg pótolni a területi adatot.
            'boundaries_checked_at' => date('Y-m-d H:i:s'),
        ]);
    }

    protected function tearDown(): void {
        DB::rollBack();

        if ($this->eredetiOffline === false) {
            putenv('EXTERNAL_APIS_OFFLINE');
        } else {
            putenv('EXTERNAL_APIS_OFFLINE=' . $this->eredetiOffline);
        }
        if ($this->eredetiTids === null) {
            unset($GLOBALS['_tidsToWorkWith']);
        } else {
            $GLOBALS['_tidsToWorkWith'] = $this->eredetiTids;
        }

        parent::tearDown();
    }

    public function testAzOgImageATemplomKepereMutat(): void {
        $this->kep('homlokzat.jpg', 1200, 800);

        $lap = new \Html\Church\Church([$this->churchId]);

        self::assertSame(
            [DOMAIN . '/kepek/templomok/' . $this->churchId . '/homlokzat.jpg'],
            $this->ogImages($lap)
        );
    }

    /**
     * A lap az álló képet veszi előre. A régi álló kép 200 pontnál keskenyebb, ezt a
     * Facebook nem fogadja el előnézetnek: a mellette lévő nagy kép kerül az og:image-be.
     */
    public function testAKeskenyElsoKepHelyettAzElegNagyKerulBe(): void {
        $this->kep('regi-allo.jpg', 197, 300);
        $this->kep('homlokzat.jpg', 1200, 800);

        $lap = new \Html\Church\Church([$this->churchId]);

        self::assertSame('regi-allo.jpg', $lap->photos[0]->filename, 'a lap első képe a keskeny álló kép');
        self::assertSame(
            [DOMAIN . '/kepek/templomok/' . $this->churchId . '/homlokzat.jpg'],
            $this->ogImages($lap)
        );
    }

    public function testKepNelkulNincsOgImage(): void {
        $lap = new \Html\Church\Church([$this->churchId]);

        self::assertSame([], $this->ogImages($lap));
    }

    private function kep(string $fajlnev, int $szelesseg, int $magassag): void {
        $sor = [
            'church_id' => $this->churchId,
            'filename' => $fajlnev,
            'title' => '',
            'flag' => 'i',
            'weight' => 0,
            'width' => $szelesseg,
            'height' => $magassag,
        ];
        // A képjóváhagyással (#946) a lapon csak a jóváhagyott kép látszik, és a `status`
        // alapértéke 'pending'. Előtte nincs ilyen oszlop.
        if (DB::schema()->hasColumn('photos', 'status')) {
            $sor['status'] = 'approved';
        }
        DB::table('photos')->insert($sor);
    }

    /** @return string[] a lap og:image címkéinek tartalma */
    private function ogImages(\Html\Church\Church $lap): array {
        preg_match_all("#<meta property='og:image' content='([^']*)'>#", (string) $lap->extraMeta, $talalatok);
        return $talalatok[1];
    }
}
