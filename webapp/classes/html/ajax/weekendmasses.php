<?php

namespace Html\Ajax;

/**
 * Egy templom hétvégi miséi. A térkép akkor kéri, amikor a látogató megnyitja a templomot.
 */
class WeekendMasses extends Ajax {

    public function __construct() {
        $id = \Request::get('id');
        // A nem nyilvános templom miséi itt sem látszhatnak.
        if (!is_string($id) || !ctype_digit($id)
                || !\Eloquent\Church::where('id', (int) $id)->where('ok', 'i')->exists()) {
            echo json_encode(['saturday' => [], 'sunday' => []]);
            return;
        }

        echo json_encode(\Eloquent\Church::weekendMassesForChurches([(int) $id])[(int) $id]);
    }
}
