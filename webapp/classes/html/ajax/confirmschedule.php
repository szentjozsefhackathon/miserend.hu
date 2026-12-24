<?php

namespace Html\Ajax;

/**
 * „Jók az időpontok" gomb, és a „Nem jók" alatt a „Csak jelzem" (`answer=wrong`).
 * JavaScript nélkül sima űrlap: visszavisz a templom oldalára.
 */
class ConfirmSchedule extends Ajax {

    public $format;

    public function __construct() {
        \Csrf::guard();

        $church = \Eloquent\Church::find(\Request::IntegerRequired('tid'));
        if (!$church || !$church->readAccess) {
            throw new \Exception('Nincs ilyen templom.');
        }
        $answer = \Request::Text('answer') === \VisitorConfirmation::WRONG ? \VisitorConfirmation::WRONG : \VisitorConfirmation::GOOD;

        // Amit a látogató lát (`day`: a lap napja), annak az utolsó változás utáninak kell lennie.
        $state = \VisitorConfirmation::forChurch($church);
        $day = min((string) \Request::Text('day'), date('Y-m-d'));
        $current = $state && !$state['imported'] && $day > $state['changed'];
        // A `website` mezőt ember nem látja. Aki kitölti, ugyanezt a választ kapja.
        $saved = true;
        if ($current && \Request::get('website') === '') {
            $saved = \VisitorConfirmation::add((int) $church->id, $answer);
        }

        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            header('Location: /templom/' . $church->id, true, 303);
            exit;
        }
        $thanks = $answer === \VisitorConfirmation::WRONG ? 'Köszönjük, szólunk a többi látogatónak.' : 'Köszönjük a megerősítést.';
        if (!$saved) {
            $thanks = 'Ma már nem tudunk több jelzést fogadni. Kérjük, írd meg észrevételként, mi változott.';
        }
        $state = \VisitorConfirmation::forChurch($church);
        $this->format = 'json';
        $this->content = json_encode([
            'message' => $current ? $thanks : 'Az oldal közben frissült. Töltsd újra, és nézd meg még egyszer az időpontokat.',
            'good' => $state['good'] ?? '',
            'wrong' => $state['wrong'] ?? '',
        ]);
    }
}
