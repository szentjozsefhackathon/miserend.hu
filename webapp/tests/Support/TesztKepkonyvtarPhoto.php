<?php

/**
 * A képkönyvtár helyét felülíró Photo — a valódi `kepek/` fához a tesztek nem nyúlnak.
 *
 * #893 óta a PhotoUploadDirectoryTest-ben élt; a #945/#947 tesztjei is ezt használják,
 * ezért van itt. A tests/bootstrap.php-hoz szándékosan nem kötöm: a tesztfájlok
 * require_once-szal töltik be.
 */
final class TesztKepkonyvtarPhoto extends \Eloquent\Photo {
    public static string $gyoker = '';

    public function getPathToPhotosAttribute($value) {
        return self::$gyoker;
    }
}
