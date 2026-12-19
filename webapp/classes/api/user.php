<?php

namespace Api;

class User extends Api {

    public $title = 'Felhasználó adatainak lekérése';
    public $requiredVersion = ['>=',4]; // API v4-től érhető el
    
    public $fields = [
        'token' => [
            'required' => true,
            'validation' => 'string',
            'description' => 'Egy érvényes token'      
        ]
    ];

   public function docs() {

        $docs = [];
        
        $docs['description'] = <<<HTML
        <p>A megfelelő url-re JSON formátumban küldött token érvényessége esetén a rendszer JSON formátumban visszaküldi a felhasználó adatait.</p>        
        HTML;

        $docs['response'] = <<<HTML
        <ul>
        <li>„error": <strong>0</strong>, ha nincs hiba. <strong>1</strong>, ha van valami hiba.</li>
        <li>„username”: A felhasználó felhasználó neve. (Soha nem üres.)</li>
        <li>„nickname”: Becenév vagy megszólítás. (Lehetséges, hogy üres.)</li>
        <li>„name”: Teljes név. (Lehetséges, hogy üres.)</li>
        <li>„email”: A felhasználó email címe. (Elvileg nem lehet üres.)</li>
        <li>„favorites": A felhasználó kedvenc misézőhelyeinek azonosítóinak listája.</li>
        <li>„responsibilities": A felhasználó által közvetlenül gondozott misézőhelyek azonosítóinak listája.</li>
        <li>„manageable_churches” (v5-től): Minden misézőhely azonosítója, amelyet a felhasználó gondnokként szerkeszthet: a közvetlenül gondozottak és az alájuk rendelt templomok (a plébánia gondnoka a fíliákat is kezeli). A „responsibilities” minden eleme benne van. Az adminisztrátori és az egyházmegyei felelősi jog nem számít bele. Gondnokság nélkül üres lista.</li>
        <li>„text” (opcionális): „error:1” esetén a hiba szöveges leírása.</li>
        </ul>
        HTML;

        return $docs;
    }
    
    public function run() {
        parent::run();
        $this->getInputJson();
        // #862: típusbiztos keresés — l. Token::findByName().
        $token = \Eloquent\Token::findByName($this->input['token'] ?? null);
        if(!$token or !$token->isValid) {
            throw new \Exception("Invalid token.");
        }    
        
        /*
         * #832: a felhasználó itt LOKÁLIS, nem globális.
         *
         * A `global $user` a munkamenet felhasználóját írta felül az egész kérésre —
         * pedig itt csak a token tulajdonosának adatai kellenek, és utána már senki
         * nem nyúl hozzá. Végigmentem az API-útvonalon: sem a `Html\Api`, sem a
         * `Html\Html`, sem a hívott `User`-metódusok nem olvassák a globált.
         *
         * A távolba ható értékadás azért veszélyes, mert némán megváltoztatja, KI a
         * felhasználó a kérés hátralévő részében — és ha valaha kerül ide egy
         * jogosultság-vizsgálat, az nem a bejelentkezettet fogja nézni.
         */
        $user = new \User($token->uid);
        
        $data = array(
            'username' => $user->username,
            'nickname' => $user->nickname,
            'name' => $user->name,
            'email' => $user->email,
            'favorites' => [],
            'responsibilities' => []
        );


        $user->getFavorites();
        // #ISSUE: kedvenc nélkül a `getFavorites()` nem állítja be a tulajdonságot.
        foreach ($user->favorites ?? [] as $favorite)
            $data['favorites'][] = $favorite['tid'];


        $user->getResponsabilities();
        $responsibilities = [];        
        if (isset($user->responsibilities['church']['allowed']) && is_iterable($user->responsibilities['church']['allowed'])) {
            foreach ($user->responsibilities['church']['allowed'] as $church) {
            $responsibilities[] = $church->church_id;
            }
        }
        $data['responsibilities'] = $responsibilities;

        /*
         * #ISSUE: a v5-ben minden templom, amelyet a felhasználó GONDNOKKÉNT szerkeszthet.
         *
         * A #819 óta a gondnokság lefelé öröklődik (`checkWriteAccess()`): a plébánia
         * gondnoka a fíliákat is szerkesztheti. A `responsibilities` viszont csak a
         * közvetlen gondnokságot sorolja fel. A mobilapp (#285) ebből tudja, mit kezelhet a
         * felhasználó: a plébánosnak csak a plébániát kínálná fel.
         *
         * Új mező, nem a `responsibilities` bővítése: annak a jelentése a felületen is a
         * vállalt, közvetlen gondnokság (l. `User::responsibleChurchIds()`), és a v4
         * válasza nem változhat (#56). A lista a `responsibleChurchIds()`-ből jön, amire
         * az értesítők is épülnek; a lefelé bejárás a `checkWriteAccess()` felfelé
         * bejárásának tükörképe. Az admin- és az egyházmegyei jog nem gondnokság, nincs
         * benne.
         */
        if ($this->version >= 5) {
            $data['manageable_churches'] = $user->responsibleChurchIds();
        }

        $this->return['user'] = $data;
    }

}
