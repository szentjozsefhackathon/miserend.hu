<?php

use PHPUnit\Framework\TestCase;

/**
 * A belépési süti (`token`) SameSite nélkül ment ki.
 *
 * A Chrome ilyenkor Lax-ként kezeli, de a friss sütit két percig keresztoldali POST-tal is
 * elküldi; a Firefox és a Safari alapból nem szűr, ott egy idegen oldal automatikusan
 * elküldött űrlapja is a bejelentkezett felhasználó nevében kér. Az állapotváltó
 * végpontokat a CSRF-token védi, a SameSite=Lax az alá tett háló.
 *
 * Strict nem lehet: akkor a levélből nyitott link (pl. a heti önkéntes-levél /user/edit
 * linkje) kijelentkezve nyitná meg az oldalt.
 */
final class TokenCookieTest extends TestCase {

    public function testTheLoginCookieIsSameSiteLax(): void {
        $lejarat = strtotime('+2 weeks');

        $beallitasok = \Token::cookieOptions($lejarat);

        $this->assertSame('Lax', $beallitasok['samesite']);
        $this->assertTrue($beallitasok['httponly']);
        $this->assertSame('/', $beallitasok['path']);
        $this->assertSame($lejarat, $beallitasok['expires']);
        $this->assertSame(\Token::isHttps(), $beallitasok['secure']);
        // Domain nélkül: a süti csak ennek a hosztnak megy, ahogy eddig ("" volt).
        $this->assertArrayNotHasKey('domain', $beallitasok);
    }
}
