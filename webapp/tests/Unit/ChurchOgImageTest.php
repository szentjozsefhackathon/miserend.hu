<?php

use PHPUnit\Framework\TestCase;

/**
 * A templomoldal og:image-e a templom első, legalább 200×200-as képére mutat, abszolút
 * címmel.
 *
 * Eddig egy nem létező `fajlnev` mezőt olvasott: az Eloquent erre null-t ad, így a cím
 * a képkönyvtár lett (`/kepek/templomok/<id>/`), relatív címmel, ráadásul `name`
 * attribútummal, holott az Open Graph `property`-t ír elő. A megosztott templomoldal
 * előnézetében nem volt kép.
 *
 * A valódi templomoldalon a `ChurchPageOgImageTest` méri.
 */
final class ChurchOgImageTest extends TestCase {

    public function testItPointsAtThePhotoFile(): void {
        self::assertSame(
            DOMAIN . '/kepek/templomok/1234/5678901234.jpg',
            \Html\Church\Church::ogImage($this->kep(1234, '5678901234.jpg'))
        );
    }

    /** A megosztó oldal a saját szerveréről kéri le: relatív címmel nem találja meg. */
    public function testItIsAnAbsoluteUrl(): void {
        self::assertMatchesRegularExpression(
            '#^https?://[^/]+/#',
            \Html\Church\Church::ogImage($this->kep(1234, '5678901234.jpg'))
        );
    }

    /** A régi, kézzel feltöltött képek nevében szóköz, ékezet, zárójel is van. */
    public function testALegacyFilenameIsEncoded(): void {
        self::assertSame(
            DOMAIN . '/kepek/templomok/1234/Irgalmas%20J%C3%A9zus%20feh%C3%A9r%5B1%5D.jpg',
            \Html\Church\Church::ogImage($this->kep(1234, 'Irgalmas Jézus fehér[1].jpg'))
        );
    }

    /** Az og:-címke `property` attribútumot kap, a többi marad `name`. */
    public function testTheMetaTagUsesThePropertyAttribute(): void {
        $lap = new \Html\Html();
        $lap->addExtraMeta('og:image', 'https://miserend.hu/kepek/templomok/1234/5678901234.jpg');
        $lap->addExtraMeta('description', 'valami');

        self::assertStringContainsString(
            "<meta property='og:image' content='https://miserend.hu/kepek/templomok/1234/5678901234.jpg'>",
            $lap->extraMeta
        );
        self::assertStringContainsString("<meta name='description' content='valami'>", $lap->extraMeta);
    }

    /**
     * A Facebook a 200×200-nál kisebb képet nem fogadja el előnézetnek. Az oldal az álló
     * képeket veszi előre, és a régi álló képek gyakran keskenyebbek ennél (197×300).
     */
    public function testAKeskenyElsoKepHelyettAzElsoElegNagyotValasztja(): void {
        $kepek = [
            $this->kep(1234, 'regi-allo.jpg', 197, 300),
            $this->kep(1234, 'bejegyzes.jpg', 150, 150),
            $this->kep(1234, 'homlokzat.jpg', 800, 600),
            $this->kep(1234, 'oltar.jpg', 1200, 900),
        ];

        self::assertSame($kepek[2], \Html\Church\Church::ogImagePhoto($kepek));
    }

    /** A 200 pont még elég: a határ beleértendő. */
    public function testA200x200EppElegNagy(): void {
        $kepek = [$this->kep(1234, 'kicsi.jpg', 199, 400), $this->kep(1234, 'hatar.jpg', 200, 200)];

        self::assertSame($kepek[1], \Html\Church\Church::ogImagePhoto($kepek));
    }

    /** Ha egyik sem elég nagy, marad az első: kis kép is jobb, mint a semmi. */
    public function testHaNincsElegNagyKepAzElsoMarad(): void {
        $kepek = [$this->kep(1234, 'regi-allo.jpg', 197, 300), $this->kep(1234, 'bejegyzes.jpg', 150, 150)];

        self::assertSame($kepek[0], \Html\Church\Church::ogImagePhoto($kepek));
    }

    /** Az ismeretlen méretű kép nem ismerten elég nagy: az ismerten elég nagy megelőzi. */
    public function testAzIsmeretlenMeretuKepetAzIsmertenElegNagyMegelozi(): void {
        $kepek = [$this->kep(1234, 'meret-nelkul.jpg', null, null), $this->kep(1234, 'homlokzat.jpg', 800, 600)];

        self::assertSame($kepek[1], \Html\Church\Church::ogImagePhoto($kepek));
    }

    public function testKepNelkulNincsElonezetiKep(): void {
        self::assertNull(\Html\Church\Church::ogImagePhoto([]));
    }

    private function kep(int $templom, string $fajlnev, ?int $szelesseg = null, ?int $magassag = null): \Eloquent\Photo {
        $kep = new \Eloquent\Photo();
        $kep->church_id = $templom;
        $kep->filename = $fajlnev;
        $kep->width = $szelesseg;
        $kep->height = $magassag;
        return $kep;
    }
}
