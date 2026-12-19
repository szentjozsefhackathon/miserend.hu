<?php

namespace Eloquent;

class Confession extends \Illuminate\Database\Eloquent\Model {

    protected $fillable = array('church_id');

    /*
     * #285: a kézi kapcsolás naplóadata NEM nyilvános.
     *
     * A `confessor` (a gyóntató pap neve) és a `user_id` (ki kapcsolta) nem tartalom, hanem
     * napló. Ma egyetlen nyilvános kimenet sem adja ki a sort magát — ez arra az esetre
     * szól, ha valaki egyszer tömbként vagy JSON-ként tenné.
     */
    protected $hidden = array('confessor', 'user_id');

    // Disable automatic timestamps
    public $timestamps = false;

    public function getChurchAttribute($value) {
        return \Eloquent\Church::find($this->church_id);
    }    

}
