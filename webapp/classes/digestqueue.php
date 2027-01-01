<?php

use Illuminate\Database\Capsule\Manager as DB;

/**
 * #872: napi/heti összefoglaló az esemény-értesítőkből.
 *
 * A gond, amit borazslo leírt: egyre több és többféle értesítőnk van, és aki több
 * templomot gondnokol — a #819 óta a plébános a fíliáiét is —, azt elönti. Ha kikapcsolja
 * az értesítést, csak rosszabb lesz, mert onnantól semmit nem tud.
 *
 * A számok az éles adatbázisból (borazslo mérése, 30 nap): a legterheltebb címek 157-162
 * levelet kaptak, a legrosszabb napokon 21-et EGYETLEN nap alatt. 41 felhasználó már ki
 * is kapcsolta az értesítést.
 *
 * MI TARTOZIK IDE. Csak a három esemény-értesítő: új észrevétel, új javaslat, új kép.
 * Az emlékeztetők (`user_pleaseupdate`, `holder_bucsu_reminder`,
 * `holder_holiday_reminder`) MÁR egy levél felhasználónként, az összes érintett
 * templommal, és ritkítva is vannak — azokkal nincs teendő.
 *
 * MIT HALASZTUNK. Nem a kész levelet tesszük félre, hanem az ESEMÉNYT. Így a digest
 * egyetlen, templomonként csoportosított levél lesz, nem N kész levél egymás alá fűzve
 * (N köszöntéssel és N aláírással).
 *
 * A `notifications = 0` erősebb mindennél: az továbbra is „ne írj nekem".
 */
class DigestQueue {

    const AZONNAL = 'instant';
    const NAPI = 'daily';
    const HETI = 'weekly';

    const GYAKORISAGOK = [self::AZONNAL, self::NAPI, self::HETI];

    /** A heti összefoglaló napja (1 = hétfő), és a legvégső határidő napokban. */
    const HETI_NAP = 1;
    const HETI_HATARIDO_NAP = 7;

    /**
     * Egy összefoglaló legfeljebb ennyi tételt sorol fel, a legújabbakat. A többit egy
     * „…és még N korábbi tétel" sor foglalja össze.
     *
     * A szokásos forgalom nem éri el (a legterheltebb cím is napi 21 értesítőnél állt
     * meg). Felgyűlt sornál és tömeges eseménynél (pl. sok kép egyszerre) számít.
     */
    const MAX_TETEL = 100;

    /**
     * A levéltörzs felső határa bájtban.
     *
     * Az `emails.body` TEXT, tehát legfeljebb 65 535 bájt. Ennél nagyobb törzsnél a
     * sorba tétel „Data too long for column 'body'" hibával elszállt, a tételek nem
     * kaptak `sent_at`-et, és másnap még nagyobb levéllel ugyanez történt. A tartalék a
     * `send()` debug-módjáé, ami a törzs végére írja az eredeti címzettet.
     */
    const MAX_TORZS_BAJT = 60000;

    /**
     * Halasszuk-e ennek a címzettnek az értesítést?
     *
     * @return bool  true, ha a sor bekerült a várólistába — ilyenkor a hívó NE küldjön
     *               azonnali levelet. false esetén marad a régi, azonnali kiküldés.
     */
    public static function halaszt($cimzett, string $tipus, ?int $churchId, string $cim, string $url): bool {
        $uid = (int) ($cimzett->uid ?? 0);
        $email = trim((string) ($cimzett->email ?? ''));

        // Akit nem tudunk azonosítani, azt nem tudjuk összegezni sem: menjen azonnal,
        // ahogy eddig. (Inkább kapjon levelet, mint hogy elvesszen az értesítés.)
        if ($uid <= 0 || $email === '') {
            return false;
        }

        if (self::gyakorisag($cimzett) === self::AZONNAL) {
            return false;
        }

        DB::table('notification_digest_items')->insert([
            'uid' => $uid,
            'email' => $email,
            'type' => $tipus,
            'church_id' => $churchId,
            // A cím a levélben egy sor lesz; a hosszú észrevétel-szövegek levágva.
            'title' => mb_substr(trim(strip_tags($cim)), 0, 250),
            'url' => mb_substr($url, 0, 250),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return true;
    }

    /**
     * A címzett gyakorisága. Ismeretlen érték esetén a napi — az a beállított
     * alapértelmezés, és sosem vezet elveszett értesítéshez, csak késleltetetthez.
     */
    public static function gyakorisag($cimzett): string {
        $ertek = $cimzett->notification_frequency ?? null;

        return in_array($ertek, self::GYAKORISAGOK, true) ? $ertek : self::NAPI;
    }

    /**
     * Cron: kiküldi az esedékes összefoglalókat.
     *
     * Naponta fut. A napi gyakoriságúak minden futásnál sorra kerülnek, ha van mit
     * küldeni; a hetiek a hét megadott napján — VAGY ha a legrégebbi tételük már
     * túllépte a hét napot. Ez utóbbi azért kell, hogy egy kimaradt hétfői futás miatt
     * ne csússzon a következő hétre az egész.
     *
     * @return int a kiküldött összefoglalók száma
     * @throws \RuntimeException ha valamelyik címzetté nem ment ki (a többieké igen)
     */
    public static function sendDue(): int {
        $varakozok = DB::table('notification_digest_items')
            ->select('uid')
            ->selectRaw('MIN(created_at) AS legregebbi')
            ->whereNull('sent_at')
            ->groupBy('uid')
            ->orderBy('uid')
            ->get();

        $kuldott = 0;
        $hibas = [];
        foreach ($varakozok as $sor) {
            $uid = (int) $sor->uid;
            /*
             * Egy címzett hibája nem állíthatja meg a többiekét.
             *
             * Eddig egyetlen kivétel kiugrott a ciklusból: a sorban utána jövők semmit
             * nem kaptak, és mivel a sorrend uid szerinti, másnap ugyanők maradtak ki.
             * A hibás címzett tételei várnak a következő futásra.
             */
            try {
                if (self::kikuldheto($uid, $sor->legregebbi) && static::kuldEgynek($uid)) {
                    $kuldott++;
                }
            } catch (\Throwable $e) {
                logThrowable('Összefoglaló (uid ' . $uid . ')', $e);
                $hibas[] = $uid;
            }
        }

        // A végén viszont jelezzük: így a cron-futtató bukottnak könyveli el, és a /health
        // is mutatja. Különben egy tartós hiba csak a (nem tartós) docker logs-ban látszana.
        if ($hibas !== []) {
            throw new \RuntimeException(sprintf(
                '%d címzett összefoglalója nem ment ki (uid: %s), a többi %d kiment. Az ok: docker logs | grep "Összefoglaló (uid"',
                count($hibas), implode(', ', $hibas), $kuldott
            ));
        }

        return $kuldott;
    }

    private static function kikuldheto(int $uid, $legregebbi): bool {
        $user = DB::table('user')->where('uid', $uid)->first();
        if (!$user) {
            return false;
        }

        // Ha időközben kikapcsolta az értesítést, a várólistája nem megy ki.
        if ((int) ($user->notifications ?? 0) !== 1) {
            return false;
        }

        $gyakorisag = self::gyakorisag($user);
        if ($gyakorisag === self::AZONNAL) {
            // Menet közben állt át azonnalira: a felgyűlt tételeket még kiküldjük
            // egyben, mert azok már nem mennek ki külön levélben.
            return true;
        }
        if ($gyakorisag === self::NAPI) {
            return true;
        }

        return self::hetiEsedekes((int) date('N'), $legregebbi);
    }

    /**
     * Esedékes-e a HETI összefoglaló?
     *
     * A hét megadott napján igen. Emellett akkor is, ha a legrégebbi tétel már túllépte
     * a hét napot — enélkül egyetlen kimaradt hétfői futás miatt a következő hétre
     * csúszna az egész, és a gondnok két hétig nem tudna a hozzá érkezett észrevételről.
     *
     * Kívülről is hívható, mert a „ma milyen nap van" nélkül nem lenne tesztelhető.
     */
    public static function hetiEsedekes(int $maiNap, $legregebbi): bool {
        if ($maiNap === self::HETI_NAP) {
            return true;
        }

        return strtotime((string) $legregebbi) < strtotime('-' . self::HETI_HATARIDO_NAP . ' days');
    }

    /**
     * Egy címzett összefoglalója.
     *
     * Védett, nem privát: a teszt egy alosztállyal szimulálja egy címzett hibáját.
     */
    protected static function kuldEgynek(int $uid): bool {
        // A legújabb elöl: ha nem fér el minden, a régebbiek maradnak ki a felsorolásból.
        $tetelek = DB::table('notification_digest_items')
            ->where('uid', $uid)
            ->whereNull('sent_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->all();

        if ($tetelek === []) {
            return false;
        }

        $user = new \User($uid);
        if (!$user->uid) {
            return false;
        }

        $user->digestCount = count($tetelek);
        $nevek = [];

        /*
         * Legfeljebb MAX_TETEL tételt sorolunk fel. Ha a törzs így is nagyobb a
         * MAX_TORZS_BAJT-nál (hosszú, ékezetes, sok escape-elt karaktert tartalmazó
         * címek), arányosan kevesebbet. Felsorolt tétel nélkül a törzs pár sor, tehát a
         * ciklus mindig véget ér.
         */
        $db = min(count($tetelek), self::MAX_TETEL);
        while (true) {
            $user->digestChurches = self::templomonkent(array_slice($tetelek, 0, $db), $nevek);
            $user->digestKimaradt = count($tetelek) - $db;

            $mail = new \Eloquent\Email();
            $mail->render('user_digest', $user);

            $meret = strlen((string) $mail->body);
            if ($meret <= self::MAX_TORZS_BAJT || $db === 0) {
                break;
            }
            $db = min($db - 1, (int) floor($db * self::MAX_TORZS_BAJT / $meret));
        }

        $mail->to = $user->email;
        $mail->addToQueue();

        /*
         * A felsorolt ÉS az összefoglalt tételek is kimentek, különben a sor a végtelenségig
         * nőne. Pontosan a betöltötteket jelöljük: ami közben érkezett, a következő levélbe
         * kerül. Darabolva, mert egy prepared statement legfeljebb 65 535 paramétert visz.
         */
        $most = date('Y-m-d H:i:s');
        foreach (array_chunk(array_column($tetelek, 'id'), 1000) as $darab) {
            DB::table('notification_digest_items')->whereIn('id', $darab)->update(['sent_at' => $most]);
        }

        return true;
    }

    /**
     * Templomonként csoportosítva — a gondnok így egyben látja, melyik templomával mi
     * történt, nem eseménytípusonként szétszórva. Templomon belül időrendben.
     *
     * @param object[] $tetelek a legújabb elöl
     * @param array    $nevek   templom-id => név; az újrarenderelés ne kérdezze le újra
     */
    private static function templomonkent(array $tetelek, array &$nevek): array {
        $templomok = [];
        foreach (array_reverse($tetelek) as $tetel) {
            $kulcs = (int) $tetel->church_id;
            if (!isset($templomok[$kulcs])) {
                if (!array_key_exists($kulcs, $nevek)) {
                    $templom = $kulcs > 0 ? \Eloquent\Church::find($kulcs) : null;
                    $nevek[$kulcs] = $templom ? $templom->fullName : 'Egyéb';
                }
                $templomok[$kulcs] = [
                    'nev' => $nevek[$kulcs],
                    'id' => $kulcs,
                    'tetelek' => [],
                ];
            }
            $templomok[$kulcs]['tetelek'][] = $tetel;
        }

        return array_values($templomok);
    }
}
