<?php

use Carbon\CarbonImmutable;

/**
 * A misék konkrét időpontjai egy időszakra, sima sorokként. A kibontás szabálya ugyanaz, mint
 * a kereső indexénél: CalMass::generateMassPeriodInstancesForYears() és SimpleRRule.
 */
class MassDates {

    /**
     * @param int[] $churchIds
     * @param CarbonImmutable $from  ettől (beleértve)
     * @param CarbonImmutable $until eddig (nem beleértve)
     * @return iterable<array{church_id:int, mass_id:int, start_utc:string, duration:int}>
     */
    public static function forChurches(array $churchIds, CarbonImmutable $from, CarbonImmutable $until): iterable {
        if ($until <= $from) {
            return;
        }
        $years = range($from->setTimezone('Europe/Budapest')->year, $until->subSecond()->setTimezone('Europe/Budapest')->year);

        // Templomonként, hogy sok templomnál se kelljen mindent a memóriában tartani.
        foreach ($churchIds as $churchId) {
            $masses = \Eloquent\CalMass::where('church_id', $churchId)->orderBy('id')->get()->all();
            if (!$masses) {
                continue;
            }
            foreach (\Eloquent\CalMass::generateMassPeriodInstancesForYears($masses, [], $years) as $mass) {
                if (empty($mass['rrule'])) {
                    continue;
                }
                foreach ((new \SimpleRRule($mass['rrule']))->getOccurrences() as $start) {
                    if ($start < $from || $start >= $until) {
                        continue;
                    }
                    yield [
                        'church_id' => (int) $mass['church_id'],
                        'mass_id'   => (int) $mass['mass_id'],
                        'start_utc' => $start->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'),
                        'duration'  => (int) $mass['duration_minutes'],
                    ];
                }
            }
            \Eloquent\CalMass::forgetPeriodCache();
        }
    }
}
