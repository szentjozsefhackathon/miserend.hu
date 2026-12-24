<?php

namespace Html\Church;

/**
 * #946: a jóváhagyásra váró kép előnézete — csak annak, aki jóváhagyhatja.
 *
 * A függő kép fájlja `.fuggo` toldalékkal áll a képkönyvtárban, amit az Apache nem ad ki
 * (webapp/kepek/.htaccess). A szerkesztő és az admin-várólista ezen át mutatja meg:
 * írási jog kell a templomhoz, és a válasz nem kerülhet gyorsítótárba.
 *
 *   /templom/{templom}/fuggokep/{kép}[/kicsi]
 */
class FuggoKep extends \Html\Html {

    public function __construct($path) {
        global $user;

        $valasz = self::valasz(
            (int) ($path[0] ?? 0),
            (int) ($path[2] ?? 0),
            ($path[3] ?? '') === 'kicsi',
            $user
        );

        header('Cache-Control: private, no-store');
        if ($valasz['kod'] === 302) {
            header('Location: ' . $valasz['hely'], true, 302);
            exit;
        }
        if ($valasz['kod'] !== 200) {
            http_response_code($valasz['kod']);
            exit;
        }

        header('Content-Type: ' . $valasz['tipus']);
        header('Content-Length: ' . filesize($valasz['ut']));
        header('X-Content-Type-Options: nosniff');
        readfile($valasz['ut']);
        exit;
    }

    /**
     * Mit kell válaszolni? Külön a konstruktortól, hogy tesztelhető legyen.
     *
     * 404: nincs ilyen kép ennél a templomnál (a keresés a templomhoz kötött, mint a
     * szerkesztőben, #870), nincs írási joga, vagy hiányzik a fájlja. A jogosultság
     * hiánya is 404, nem 403: a 403 elárulná, hogy az azonosító mögött függő kép áll, és
     * az azonosítókat végigpróbálva bárki megtudhatná, hol vár kép jóváhagyásra.
     * 302: már jóváhagyták, a nyilvános címére küldjük. 200: a kép fájlja és a típusa.
     *
     * @param class-string<\Eloquent\Photo> $osztaly  a tesztek ideiglenes képkönyvtárához
     * @return array{kod:int, ut?:string, tipus?:string, hely?:string}
     */
    public static function valasz(int $tid, int $photoId, bool $kicsi, \User $user, string $osztaly = \Eloquent\Photo::class): array {
        $templom = \Eloquent\Church::find($tid);
        $photo = $templom ? $osztaly::where('church_id', $tid)->find($photoId) : null;
        if (!$photo) {
            return ['kod' => 404];
        }
        if (!$photo->isPending()) {
            return ['kod' => 302, 'hely' => $kicsi ? $photo->smallUrl : $photo->url];
        }
        if ((int) $user->uid <= 0 || !$templom->checkWriteAccess($user)) {
            return ['kod' => 404];
        }

        $ut = $photo->fajlUt($kicsi);
        $info = is_file($ut) ? @getimagesize($ut) : false;
        if ($info === false) {
            return ['kod' => 404];
        }
        return ['kod' => 200, 'ut' => $ut, 'tipus' => $info['mime']];
    }
}
