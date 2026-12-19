<?php

namespace Api;

/**
 * #285: gyóntatás kézi kapcsolása — a mobilapp végpontja.
 *
 * A `confessions` táblába eddig csak a LoRaWAN-végpont írt, emberi átkapcsolásra nem volt
 * út. vlacko0930 Flutter-appja (szentjozsefhackathon/GyontatasApp) ezt hívja.
 *
 * A kézi sor három dologban más, mint az érzékelőé:
 *   - a telefon nem jelez 10 percenként, ezért a sor saját érvényességet kap (`until`) —
 *     a templom olvasó oldala ezt nézi a tolerancia helyett (Church::confessionExpiry());
 *   - minden telefon ugyanaz az eszköz a templomban: `local_id = 0` (borazslo és
 *     vlacko0930 megállapodása a jegyben, 2025-07-19);
 *   - tudjuk, ki kapcsolta (`user_id`) — érzékelőnél ez NULL, tehát ez jelöli a kézi
 *     forrást is. Külön `device_mode` oszlop nincs: borazslo a #867-ben azt kérte, hogy
 *     a forrásról importkor döntsünk, oszlop nélkül (#866).
 */
class Confession extends Api {

    public $title = 'Gyóntatás kézi kapcsolása (mobilapp)';
    public $requiredVersion = ['>=', 4]; // API v4-től érhető el

    /**
     * #285: `until` nélkül ennyi ideig él a bekapcsolás.
     *
     * Rövid, mert a telefon nem jelez újra: ha a pap elfelejti kikapcsolni, vagy lemerül
     * a telefonja, a templomoldal legfeljebb ennyi ideig hirdeti, hogy „Most van
     * gyóntatás a helyszínen!".
     */
    const ALAP_ERVENYESSEG_PERC = 60;

    /** #285: ennél későbbi `until`-t erre vágunk vissza. */
    const MAX_ERVENYESSEG_PERC = 360;

    /** #285: a telefonok közös helyi azonosítója — a lorák pozitív egészek. */
    const MOBIL_LOCAL_ID = 0;

    public $fields = [
        'token' => [
            'required' => true,
            'validation' => 'string',
            'description' => 'Egy érvényes token (l. <a href="#login">login</a>).'
        ],
        'church_id' => [
            'required' => true,
            'validation' => ['integer' => ['minimum' => 1]],
            'description' => 'A misézőhely azonosítója.',
            'example' => 1
        ],
        'status' => [
            'required' => true,
            'validation' => ['enum' => ['ON', 'OFF']],
            'description' => '<code>ON</code>: most van gyóntatás. <code>OFF</code>: vége.',
            'example' => 'ON'
        ],
        'until' => [
            'validation' => 'string',
            'description' => 'Meddig tart a gyóntatás. ISO 8601 időpont, KÖTELEZŐ időzónával: '
                . '<code>2026-08-23T18:00:00+02:00</code> vagy <code>2026-08-23T16:00:00Z</code> '
                . '(Flutterben: <code>until.toUtc().toIso8601String()</code>). Csak <code>ON</code> mellett. '
                . 'Ha hiányzik: ' . self::ALAP_ERVENYESSEG_PERC . ' perc. Legfeljebb '
                . (self::MAX_ERVENYESSEG_PERC / 60) . ' óra, a későbbit erre vágjuk vissza.'
        ],
        'confessor' => [
            'validation' => ['string' => ['maxLength' => 100]],
            'description' => 'A gyóntató pap neve. Eltároljuk, de NEM nyilvános: se a templomoldalon, '
                . 'se az API-ban nem jelenik meg.'
        ]
    ];

    public function docs() {

        $alap = self::ALAP_ERVENYESSEG_PERC;
        $max = self::MAX_ERVENYESSEG_PERC / 60;

        $docs = [];

        $docs['description'] = <<<HTML
        <p>A templom gondnoka a telefonjáról jelezheti, hogy most van gyóntatás (<code>ON</code>), vagy hogy vége (<code>OFF</code>). Ugyanazt az állapotot állítja, amit a templomoldal „Most van gyóntatás a helyszínen!” jelzése és a <a href="#church">church</a> végpont <code>gyontatas</code> mezője mutat.</p>
        <h4>Azonosítás és jogosultság</h4>
        <p>A <a href="#login">login</a> végponttól kapott token kell hozzá. A token tulajdonosának szerkesztési joga kell legyen a templomhoz: elfogadott gondnokság a templomra vagy egy fölötte álló plébániára, illetve egyházmegyei felelős vagy adminisztrátor. A közvetlenül gondnokolt templomok listáját a <a href="#user">user</a> végpont adja; a plébánia alá tartozó templomok nincsenek benne, de azokat is lehet kapcsolni.</p>
        <h4>Érvényesség</h4>
        <p>A bekapcsolás nem tart örökké. <code>until</code> nélkül {$alap} percig él, és legfeljebb {$max} órára kérhető. Ha tovább tart a gyóntatás, küldj újra <code>ON</code>-t. Minden <code>ON</code> felülírja az előző véget, akkor is, ha korábbira állítja (<code>until</code> nélkül most + {$alap} percre). Az <code>OFF</code> azonnal lezárja.</p>
        <p>Minden telefon egyetlen eszköznek számít a templomban: a pap telefonja és a sekrestye tabletje ugyanazt a kapcsolót állítja.</p>
        <p>A <code>confessor</code> mezőt (a gyóntató pap neve) eltároljuk, de nem tesszük közzé.</p>
        HTML;

        $docs['response'] = <<<HTML
        <ul>
            <li>„error”: <strong>0</strong>, ha nincs hiba. <strong>1</strong>, ha van valami hiba.</li>
            <li>„status”: a templom gyóntatási állapota a kapcsolás után (<code>ON</code> / <code>OFF</code>), ahogy a templomoldal is mutatja.</li>
            <li>„until”: <code>ON</code> esetén a ténylegesen érvényes vég (ISO 8601, időzónával), az alapérték vagy a visszavágás után. <code>OFF</code> esetén <code>null</code>.</li>
            <li>„text” (opcionális): „error:1” esetén a hiba szöveges leírása.</li>
        </ul>
        HTML;

        return $docs;
    }

    public function validateInput() {
        if (!isset($this->input['until'])) {
            return;
        }
        if ($this->input['status'] !== 'ON') {
            throw new \Exception("Field 'until' is only allowed when status is ON.");
        }
        if (self::idopont($this->input['until']) === null) {
            throw new \Exception("Field 'until' should be an ISO 8601 date-time with time zone, e.g. 2026-08-23T18:00:00+02:00.");
        }
    }

    public function run() {
        parent::run();
        $this->getInputJson();

        // #862: típusbiztos keresés — l. Token::findByName().
        $token = \Eloquent\Token::findByName($this->input['token'] ?? null);
        if (!$token or !$token->isValid) {
            throw new \Exception("Invalid token.");
        }

        // #832: a token tulajdonosa LOKÁLIS felhasználó, nem a munkamenet globálisa.
        $user = new \User($token->uid);

        $church = \Eloquent\Church::find((int) $this->input['church_id']);
        if (!$church) {
            throw new \Exception("Unknown church.");
        }

        /*
         * #285: ugyanaz a jog, mint a templom szerkesztéséhez — elfogadott gondnokság a
         * templomra vagy (#819) bármely ős-templomára, egyházmegyei felelős, admin.
         * Ez tágabb annál, amit borazslo a jegyben írt: „Én egyelőre megadnám minden
         * gondnoknak a jogot, hogy indítson gyóntatást és lezárjon azt."
         */
        if (!$church->checkWriteAccess($user)) {
            throw new \Exception("No permission to switch confession at this church.");
        }

        $most = time();
        $until = $this->input['status'] === 'ON' ? $this->ervenyesVege($most) : null;

        $confession = new \Eloquent\Confession();
        $confession->deduplicationId = self::uuid();
        $confession->church_id = (int) $church->id;
        $confession->local_id = self::MOBIL_LOCAL_ID;
        $confession->status = $this->input['status'];
        // A szerver órája, nem a telefoné. Kifejezetten PHP-ból: az oszlop MySQL-alapértéke
        // a munkamenet-zóna órája volna, nem a budapesti falióra (#890).
        $confession->timestamp = date('Y-m-d H:i:s', $most);
        $confession->until = $until === null ? null : date('Y-m-d H:i:s', $until);
        $confession->user_id = (int) $user->uid;
        $confession->confessor = $this->gyontato();
        // A nyers kérés, a token és a gyóntató neve nélkül.
        $confession->fulldata = json_encode(array_diff_key($this->input, ['token' => true, 'confessor' => true]));
        $confession->save();

        $this->return['status'] = $church->confessionStatus;
        $this->return['until'] = $until === null ? null : date('c', $until);
    }

    /** #285: a bekapcsolás tényleges vége (unix-idő): alapérték, vagy a kért, visszavágva. */
    private function ervenyesVege(int $most): int {
        if (!isset($this->input['until'])) {
            return $most + self::ALAP_ERVENYESSEG_PERC * 60;
        }

        $kert = self::idopont($this->input['until']);
        if ($kert <= $most) {
            throw new \Exception("Field 'until' must be in the future.");
        }

        return min($kert, $most + self::MAX_ERVENYESSEG_PERC * 60);
    }

    /**
     * #285: ISO 8601 időpont unix-időként, vagy null.
     *
     * Az időzóna KÖTELEZŐ: a telefon bármelyik zónában járhat, és egy zóna nélküli „18:00"
     * nem mondja meg, melyik 18:00. A napot és az órát visszaellenőrizzük (#393): a PHP a
     * 2026-02-30-at szó nélkül március 2-re fordítaná.
     */
    private static function idopont($ertek): ?int {
        if (!is_string($ertek) || !preg_match(
            '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/', $ertek, $m)) {
            return null;
        }

        try {
            $ido = new \DateTimeImmutable($ertek);
        } catch (\Exception $e) {
            return null;
        }

        if ($ido->format('Y-m-d') !== $m[1] || $ido->format('H:i') !== $m[2]) {
            return null;
        }

        return $ido->getTimestamp();
    }

    private function gyontato(): ?string {
        $nev = trim((string) ($this->input['confessor'] ?? ''));
        return $nev === '' ? null : $nev;
    }

    /** UUID v4 a `deduplicationId`-nek — a telefon nem küld ilyet. */
    private static function uuid(): string {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

}
