<?php

use PHPUnit\Framework\TestCase;

/**
 * #928: a mise jellemzői API-alakban, egy `mass_index` dokumentumból.
 *
 * A v5 `church` és a v5 `nearbymasses` ugyanebből a helperből adja a `ritus`, `nyelvek`,
 * `tipusok`, `megjegyzes` és `hossz_perc` mezőt. Itt a helper szerződését rögzítjük,
 * Elasticsearch nélkül: a típusokat, az üres értékeket és a régi indexalakot.
 */
class MassApiAttributesFromIndexTest extends TestCase {

    /** A jegy példája: a bazilika angol nyelvű csendes miséje a Mária-kápolnában. */
    public function testTheIssueExample(): void {
        $doc = (object) [
            'mass_id' => 98066,
            'title' => 'Szentmise',
            'rite' => 'ROMAN_CATHOLIC',
            'lang' => ['en'],
            'types' => ['SILENT'],
            'comment' => 'Mária-kápolnában',
            'duration_minutes' => 0,
        ];

        self::assertSame([
            'ritus' => 'ROMAN_CATHOLIC',
            'nyelvek' => ['en'],
            'tipusok' => ['SILENT'],
            'megjegyzes' => 'Mária-kápolnában',
            'hossz_perc' => 0,
            'kategoria' => 'MASS',
        ], \Eloquent\CalMass::apiAttributesFromIndex($doc));
    }

    /**
     * #938: a kategória elsősorban az indexelt mező, hogy a válasz azt mondja, amire a
     * kategóriaszűrő illeszkedett. Ha a dokumentumban nincs, a címből jön.
     */
    public function testTheCategoryComesFromTheIndexFirstThenFromTheTitle(): void {
        $kategoria = static fn(array $doc): ?string
            => \Eloquent\CalMass::apiAttributesFromIndex((object) $doc)['kategoria'];

        self::assertSame('ADORATION', $kategoria(['title' => 'Szentségimádás']));
        self::assertSame('ADORATION', $kategoria(['title' => 'Csendes szentségimádás a kápolnában']));
        self::assertSame('CONFESSION', $kategoria(['title' => 'MASS_TITLE.CONFESSION']));
        self::assertSame('ADORATION', $kategoria(['title' => 'Esti alkalom', 'category' => 'ADORATION']));
        self::assertSame('MASS', $kategoria(['title' => 'Szentmise', 'category' => '']));
        // Felismeretlen cím: nincs kategória, nem 'OTHER' (#157).
        self::assertNull($kategoria(['title' => 'Képviselőtestületi ülés']));
    }

    /**
     * #334 előtt a `lang` sztringként került az indexbe, azóta listaként. Az éles index
     * újraépítéséig mindkét alak előfordul, a válasz viszont ugyanaz.
     */
    public function testBothIndexShapesOfTheLanguageGiveTheSameList(): void {
        $regi = \Eloquent\CalMass::apiAttributesFromIndex((object) ['lang' => 'sk,la']);
        $uj = \Eloquent\CalMass::apiAttributesFromIndex((object) ['lang' => ['sk', 'la']]);

        self::assertSame(['sk', 'la'], $regi['nyelvek']);
        self::assertSame(['sk', 'la'], $uj['nyelvek']);
        self::assertSame(['hu'], \Eloquent\CalMass::apiAttributesFromIndex((object) ['lang' => 'hu'])['nyelvek']);
    }

    /** Hiányzó mezőből üres érték lesz, nem null és nem figyelmeztetés. */
    public function testMissingFieldsGiveEmptyValuesOfTheRightType(): void {
        self::assertSame([
            'ritus' => '',
            'nyelvek' => [],
            'tipusok' => [],
            'megjegyzes' => '',
            'hossz_perc' => 0,
            'kategoria' => null,
        ], \Eloquent\CalMass::apiAttributesFromIndex((object) []));

        self::assertSame([
            'ritus' => '',
            'nyelvek' => [],
            'tipusok' => [],
            'megjegyzes' => '',
            'hossz_perc' => 0,
            'kategoria' => null,
        ], \Eloquent\CalMass::apiAttributesFromIndex((object) [
            'rite' => null, 'lang' => null, 'types' => null, 'comment' => null, 'duration_minutes' => null,
            'title' => null, 'category' => null,
        ]));
    }

    public function testTheDurationIsAnInteger(): void {
        self::assertSame(90, \Eloquent\CalMass::apiAttributesFromIndex((object) ['duration_minutes' => 90])['hossz_perc']);
        self::assertSame(45, \Eloquent\CalMass::apiAttributesFromIndex((object) ['duration_minutes' => '45'])['hossz_perc']);
    }

    /**
     * A listák JSON-ban is listák maradnak. Hézagos index (`hu,,en` szétbontása, vagy
     * objektumként érkező típusok) mellett sem lehet belőlük JSON-objektum: a kliens
     * tömböt vár.
     */
    public function testTheListsStayJsonArrays(): void {
        $jellemzok = \Eloquent\CalMass::apiAttributesFromIndex((object) [
            'lang' => 'hu,,en',
            'types' => (object) ['1' => 'SILENT', '3' => 'GUITAR'],
        ]);

        self::assertSame(['hu', 'en'], $jellemzok['nyelvek']);
        self::assertSame(['SILENT', 'GUITAR'], $jellemzok['tipusok']);
        self::assertStringStartsWith('[', json_encode($jellemzok['nyelvek']));
        self::assertStringStartsWith('[', json_encode($jellemzok['tipusok']));
    }
}
