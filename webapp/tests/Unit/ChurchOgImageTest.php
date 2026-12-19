<?php

use PHPUnit\Framework\TestCase;

/**
 * A templomoldal og:image-e a templom első képére mutat, abszolút címmel.
 *
 * Eddig egy nem létező `fajlnev` mezőt olvasott: az Eloquent erre null-t ad, így a cím
 * a képkönyvtár lett (`/kepek/templomok/<id>/`), relatív címmel, ráadásul `name`
 * attribútummal, holott az Open Graph `property`-t ír elő. A megosztott templomoldal
 * előnézetében nem volt kép.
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

    private function kep(int $templom, string $fajlnev): \Eloquent\Photo {
        $kep = new \Eloquent\Photo();
        $kep->church_id = $templom;
        $kep->filename = $fajlnev;
        return $kep;
    }
}
