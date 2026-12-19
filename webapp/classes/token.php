<?php

class Token {
       
    static function create($forUserId, $type) {
        global $config;
                
        if(isset($_COOKIE['token'])) {
                \Eloquent\Token::deleteByName($_COOKIE['token']);
        }

        $timeout = date('Y-m-d H:i:s', strtotime("+" . $config['token'][$type]));        
        $token = Eloquent\Token::create([
            'name' => md5(uniqid(mt_rand(), true)),
            'type' => $type,
            'uid' => $forUserId,
            'timeout' => $timeout
            ]);        
        $token->save();

        setcookie('token', $token->name, self::cookieOptions(strtotime($timeout)));
        $_COOKIE['token'] = $token->name;

        return $token->name;
    }

   
    static function delete() {
        if(isset($_COOKIE['token'])) {
            \Eloquent\Token::deleteByName($_COOKIE['token']);
            setcookie('token', "", self::cookieOptions(strtotime("-1 year")));
            unset($_COOKIE['token']);
        }
    }

    /**
     * A belépési süti beállításai, a létrehozáshoz és a törléshez is.
     *
     * #523: HTTPS-en Secure süti (Caddy reverse-proxy mögött X-Forwarded-Proto alapján is);
     * http://localhost dev-en marad false, hogy ne törje a belépést.
     *
     * SameSite=Lax: keresztoldali POST-hoz, beágyazott képhez, iframe-hez nem megy el, a
     * felső szintű GET-navigációhoz (link, levélből nyitott oldal) igen. Eddig nem volt
     * megadva: a Chrome ilyenkor is Lax-ként kezeli, de a friss sütit két percig
     * keresztoldali POST-tal is elküldi; a Firefox és a Safari nem szűrt. Strict nem lehet:
     * akkor a levélből nyitott link kijelentkezve nyitná meg az oldalt. Az állapotváltó
     * végpontokat ettől függetlenül a CSRF-token védi (l. Csrf).
     */
    static function cookieOptions(int $expires): array {
        return [
            'expires' => $expires,
            'path' => '/',
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }
     
    // #523: a kérés HTTPS-e. Caddy/nginx reverse-proxy mögött a backend http-t lát,
    // ezért az X-Forwarded-Proto fejlécet is nézzük. http://localhost dev-en false marad.
    static function isHttps() {
        return (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || (($_SERVER['SERVER_PORT'] ?? '') == '443');
    }

    static function cleanOut() {
        \Eloquent\Token::where('timeout','<',date('Y-m-d H:i:s'))->delete();
    }
        
    
}
