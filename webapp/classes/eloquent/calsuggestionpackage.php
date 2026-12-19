<?php
namespace Eloquent;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Capsule\Manager as DB;

class CalSuggestionPackage extends CalModel
{
    /**
     * Egy javaslat-levél legfeljebb ennyi javasolt változást sorol fel, a beküldés
     * sorrendjében. A többit egy „…és még N" sor foglalja össze, a csomag jóváhagyó
     * oldalára mutató linkkel.
     *
     * A szokásos csomag 1-5 változás. Egy teljes miserend felvitele vagy egy időszak
     * miséinek átmásolása viszont egyszerre több tucat új misét küld be.
     */
    const MAX_TETEL = 20;

    /**
     * A levéltörzs felső határa bájtban (ugyanaz, mint a DigestQueue-é).
     *
     * Az `emails.body` TEXT, tehát legfeljebb 65 535 bájt. Egy új mise mezőnként egy
     * sort kap a levélben: kézzel felvitt misénél ~1,5 KB, időszak-másolásnál (a teljes
     * mise-objektum megy át) ~3 KB. 22-39 új misétől a levél nem fért el, a mentése
     * „Data too long for column 'body'" kivétellel elszállt. A tartalék a `send()`
     * debug-módjáé, ami a törzs végére írja az eredeti címzettet.
     */
    const MAX_TORZS_BAJT = 60000;

    protected $table = 'cal_suggestion_packages';

    protected array $excludeFromArray = ['updated_at'];
    
    

    protected $fillable = [
        'church_id',
        'sender_name',
        'sender_email',
        'sender_user_id',
        'sender_message',
        'state',
    ];

    public function suggestions(): HasMany
    {
        return $this->hasMany(CalSuggestion::class, 'package_id');
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(\Eloquent\Church::class, 'church_id');
    }

    /**
     * Legacy user accessor: returns an instance of \User for sender_user_id if available.
     * Usage: $pkg->senderUser or in Twig: sgpack.senderUser
     * Note: \User is not an Eloquent model, it is the legacy user class in classes/user.php
     *
     * @return \User|null
     */
    public function getSenderUserAttribute()
    {
        if (isset($this->sender_user_id) && $this->sender_user_id) {
            return new \User($this->sender_user_id);
        }
        return null;
    }

    /**
     * Ki kezelte (fogadta el / utasította el) a javaslatot.
     *
     * Eddig CSAK az állapot tárolódott, a kezelő nem — az adminfelületen ezért nem
     * lehetett látni a nevét. Nem elveszett az adat, hanem sosem keletkezett.
     */
    protected $appends = ['handledByName'];

    public function getHandledByNameAttribute(): ?string
    {
        if (empty($this->handled_by_user_id)) {
            return null;
        }

        $kezelo = new \User($this->handled_by_user_id);

        return \Html\Ajax\Calendar\Suggestions::displayName($kezelo);
    }

    /**
     * #307: email-értesítés a beérkező javaslat-csomagról.
     *
     * Ugyanazt a 3 címzett-csoportot értesíti, mint a \Eloquent\Remark::emails():
     *   - miserend adminok (jogok LIKE '%miserend%')
     *   - egyházmegyei felelős (a templom egyházmegyéje alapján)
     *   - templom-feltöltésre jogosult felhasználók
     *
     * A `notifications=1` flag-et tiszteletben tartja minden felhasználónál.
     * Egy címet (e-mailt) csak egyszer értesít, akkor is ha több role-ben szerepel.
     *
     * @return bool false, ha nincs templom, vagy valamelyik címzettnek nem ment ki (a
     *              többieknek igen)
     */
    public function emails(): bool
    {
        $church = $this->church;
        if (!$church) {
            return false;
        }

        $emails = [];

        // Miserend admin-ok
        $admins = DB::table('user')
            ->where('jogok', 'LIKE', '%miserend%')
            ->where('notifications', 1)
            ->get();
        foreach ($admins as $admin) {
            $emails[$admin->email] = ['admin', $admin->email, $admin];
        }

        // Egyházmegyei felelős
        $responsabile = DB::table('egyhazmegye')
            ->select('user.*')
            ->where('egyhazmegye.id', $church->egyhazmegye)
            ->leftJoin('user', 'user.login', '=', 'egyhazmegye.felelos')
            ->where('notifications', 1)
            ->first();
        if ($responsabile && !empty($responsabile->email)) {
            $emails[$responsabile->email] = ['diocese', $responsabile->email, $responsabile];
        }

        // Templom felelősök — #819: a származtatott gondnokok is (l. notifiableHolders()).
        $churchHolders = $church->notifiableHolders();
        foreach ($churchHolders as $churchHolder) {
            if (!empty($churchHolder->email)) {
                $emails[$churchHolder->email] = ['responsible', $churchHolder->email, $churchHolder];
            }
        }

        $hibas = 0;
        foreach ($emails as $email) {
            /*
             * Egy címzett hibája nem állíthatja meg a többiekét.
             *
             * Eddig egyetlen kivétel (pl. a túl nagy levél mentése) kiugrott a ciklusból:
             * a sorban utána jövők se levelet, se összefoglaló-tételt nem kaptak, a
             * beküldő pedig sikert látott.
             */
            try {
                // #872: napi/heti összefoglalónál egy sor a várólistára, nem külön levél.
                if (\DigestQueue::halaszt(
                        $email[2],
                        'suggestion',
                        (int) $church->id,
                        'Miserend-javaslat érkezett',
                        '/templom/' . (int) $church->id . '/javaslatok')) {
                    continue;
                }

                $this->sendMail($email[0], $email[1], $email[2]);
            } catch (\Throwable $e) {
                logThrowable('Javaslat-értesítő (csomag #' . $this->id . ', uid ' . (int) ($email[2]->uid ?? 0) . ')', $e);
                $hibas++;
            }
        }

        return $hibas === 0;
    }

    /**
     * #307: egy konkrét címzettnek küldi el a 'suggestion_' + $type Twig-templatét.
     * A renderhez betöltjük a kapcsolódó suggestion-öket és a templomot,
     * hogy a template ezeket változókként érje el.
     */
    public function sendMail(string $type, string $to, $addressee = false): bool
    {
        if ($addressee) {
            $this->addressee = $addressee;
        } else {
            $this->addressee = false;
        }

        // A kapcsolódó adatokat eager-load-oljuk a render-hez
        $this->loadMissing('suggestions', 'church');

        $mail = $this->renderMail('suggestion_' . $type);
        $mail->send($to);

        return true;
    }

    /**
     * A levél, méretkorláttal: legfeljebb MAX_TETEL javaslatot sorol fel, és ha a törzs
     * így is nagyobb a MAX_TORZS_BAJT-nál (hosszú megjegyzés, sok kivett alkalom),
     * arányosan kevesebbet. A sablon a kimaradtakat megszámolja, és a jóváhagyó oldalra
     * linkel. Felsorolt javaslat nélkül a törzs pár sor, tehát a ciklus véget ér.
     */
    private function renderMail(string $sablon): Email
    {
        $adat = $this->toArray();
        $javaslatok = $adat['suggestions'] ?? [];
        $osszes = count($javaslatok);

        $db = min($osszes, self::MAX_TETEL);
        while (true) {
            $adat['suggestions'] = array_slice($javaslatok, 0, $db);
            $adat['suggestionsCount'] = $osszes;
            $adat['suggestionsKimaradt'] = $osszes - $db;

            $mail = new Email();
            $mail->render($sablon, $adat);

            $meret = strlen((string) $mail->body);
            if ($meret <= self::MAX_TORZS_BAJT || $db === 0) {
                return $mail;
            }
            $db = min($db - 1, (int) floor($db * self::MAX_TORZS_BAJT / $meret));
        }
    }
}
