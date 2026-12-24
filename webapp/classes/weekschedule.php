<?php

use Carbon\Carbon;

/**
 * Egy templom alkalmai napokra bontva. Ebből dolgozik a nyomtatható lap (#36) és a
 * templomoldal szerveroldali listája, így a kettő nem mondhat mást.
 */
class WeekSchedule {

    /** Meddig soroljuk előre az alkalmi miséket. */
    public const ALKALMI_NAPOK = 90;

    /** A templomoldalon legfeljebb ennyi ünnepi vagy alkalmi nap jelenik meg. */
    private const ALKALMI_DATUMOK = 10;
    /** Ennél hosszabb megjegyzést (karakter) nem ismétlünk. */
    private const HOSSZU_MEGJEGYZES = 60;

    public const HONAPOK = [
        1 => 'január', 2 => 'február', 3 => 'március', 4 => 'április',
        5 => 'május', 6 => 'június', 7 => 'július', 8 => 'augusztus',
        9 => 'szeptember', 10 => 'október', 11 => 'november', 12 => 'december',
    ];

    /** Vasárnappal kezdünk: a miserendet is így olvassák. */
    public const NAPOK = [
        0 => 'Vasárnap',
        1 => 'Hétfő',
        2 => 'Kedd',
        3 => 'Szerda',
        4 => 'Csütörtök',
        5 => 'Péntek',
        6 => 'Szombat',
    ];

    /**
     * Nap → alkalmak. A szabályokat ugyanazzal a motorral bontjuk ki, amivel a naptár;
     * a `SimpleRRule` a kizárt napokat (`exdate`) is figyelembe veszi, tehát ami itt
     * megjelenik, az tényleg meg is történik.
     *
     * @param int $napokSzama a kezdőnap után ennyi nappal (éjfélkor) ér véget
     * @return array<string, array<int, array{mise:int, ido:string, cim:string, heti:bool, kezdet:string, ritus:string, nyelvek:array, megjegyzes:string, hely:?array}>>
     */
    public static function occurrencesByDate(\Eloquent\Church $church, Carbon $mostantol, int $napokSzama): array {
        $masses = \Eloquent\CalMass::where('church_id', $church->id)->get()->all();
        if (!$masses) {
            return [];
        }

        // A generált sor megjegyzése importnál „extra " előtagot kap, ezért a miséé kell.
        $misek = [];
        foreach ($masses as $mise) {
            $misek[$mise->id] = $mise;
        }

        $hatar = $mostantol->copy()->addDays($napokSzama);
        // Legfeljebb a következő évig: a templomoldalnak sokszor az idei év is elég.
        $evek = range((int) $mostantol->year, min((int) $hatar->year, (int) $mostantol->year + 1));
        $sorok = \Eloquent\CalMass::generateMassPeriodInstancesForYears($masses, [], $evek);

        $naptar = [];

        foreach ($sorok as $sor) {
            if (empty($sor['rrule'])) {
                continue;
            }
            // Csak a kért napokat bontjuk ki, a teljes évek több száz alkalma fölösleges munka.
            $rrule = $sor['rrule'];
            if (!empty($rrule['until']) && Carbon::parse($rrule['until'])->lt($mostantol)) {
                continue;
            }
            if (empty($rrule['until']) || Carbon::parse($rrule['until'])->gt($hatar)) {
                $rrule['until'] = $hatar->toIso8601String();
            }
            $heti = ($sor['rrule']['freq'] ?? '') === 'weekly';
            $mise = $misek[$sor['mass_id']];
            // #431: térképre csak a CalMass szabálya szerinti saját helyszín kerül. A koordináta
            // nélküli helynévnek is látszania kell, különben a templomba küldenénk a látogatót.
            $koordinatas = $mise->hasOwnLocation();
            $helyNev = trim(html_entity_decode(strip_tags((string) ($sor['location_name'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $hely = ($koordinatas || $helyNev !== '') ? [
                'nev' => $helyNev,
                'lat' => $koordinatas ? (float) $sor['location_lat'] : null,
                'lon' => $koordinatas ? (float) $sor['location_lon'] : null,
            ] : null;

            foreach ((new \SimpleRRule($rrule))->getOccurrences() as $alkalom) {
                if ($alkalom < $mostantol || $alkalom > $hatar) {
                    continue;
                }
                $kezdet = $alkalom->format('Y-m-d\TH:i:s');
                $naptar[substr($kezdet, 0, 10)][] = [
                    'mise'       => (int) $sor['mass_id'],
                    'ido'        => substr($kezdet, 11, 5),
                    'cim'        => (string) ($sor['title'] ?? 'Szentmise'),
                    'heti'       => $heti,
                    // Helyi idő, eltolás nélkül: a templomok időzónáját nem tároljuk, a romániai és
                    // kárpátaljai templomnál a budapesti eltolás egy órát tévedne.
                    'kezdet'     => $kezdet,
                    'ritus'      => (string) ($sor['rite'] ?? ''),
                    'nyelvek'    => (array) ($sor['lang'] ?? []),
                    'megjegyzes' => (string) $mise->comment,
                    'hely'       => $hely,
                ];
            }
        }

        foreach ($naptar as $nap => $alkalmak) {
            usort($alkalmak, static fn($a, $b) => strcmp($a['ido'], $b['ido']));
            $naptar[$nap] = $alkalmak;
        }

        return $naptar;
    }

    /**
     * A templomoldal listája: a következő hét nap minden alkalma, utána 90 napig azok a
     * napok, amelyeken nem heti alkalom is van, a nap minden alkalmával. Ha a hét nap üres,
     * a `kovetkezo` a jövő év végéig talált első alkalom.
     *
     * @param ?array $naptar az `occurrencesByDate()` eredménye, ha a hívónak már megvan
     * @return array{napok:array, alkalmiak:array, tobbAlkalom:bool, kovetkezo:?array, ures:bool}
     */
    public static function churchPageList(\Eloquent\Church $church, Carbon $ma, ?array $naptar = null): array {
        // +1: a 90. nap még egészében benne van.
        $naptar ??= self::occurrencesByDate($church, $ma, self::ALKALMI_NAPOK + 1);
        $sajatRitus = strtoupper((string) $church->denomination);

        $napok = [];
        $alkalmiak = [];
        $tobbAlkalom = false;
        for ($i = 0; $i <= self::ALKALMI_NAPOK; $i++) {
            $nap = $ma->copy()->addDays($i);
            $alkalmak = $naptar[$nap->toDateString()] ?? [];

            if ($i < 7) {
                $napok[] = self::day($nap, $alkalmak, $sajatRitus, $i);
                continue;
            }
            if (!array_filter($alkalmak, static fn($a) => !$a['heti'])) {
                continue;
            }
            if (count($alkalmiak) === self::ALKALMI_DATUMOK) {
                $tobbAlkalom = true;
                break;
            }
            $alkalmiak[] = self::day($nap, $alkalmak, $sajatRitus, $i);
        }

        $alkalmiak = self::withoutRepeatedComments($napok, $alkalmiak);
        $uresHet = !array_filter(array_column($napok, 'alkalmak'));
        $kovetkezo = $uresHet ? self::nextOccurrence($church, $naptar, $ma, $sajatRitus) : null;

        return [
            'napok'       => $napok,
            'alkalmiak'   => $alkalmiak,
            'tobbAlkalom' => $tobbAlkalom,
            'kovetkezo'   => $kovetkezo,
            'ures'        => $uresHet && !$kovetkezo,
        ];
    }

    /**
     * A hét nap utáni első alkalom a jövő év végéig. Csak üres hétnél hívjuk: a hosszabb
     * kibontás a többi templom oldalát nem lassíthatja.
     */
    private static function nextOccurrence(\Eloquent\Church $church, array $naptar, Carbon $ma, string $sajatRitus): ?array {
        $tol = $ma->copy()->addDays(7)->toDateString();
        $ig = ($ma->year + 1) . '-12-31';
        $kesobbi = static fn(array $naptar) => array_filter(
            array_keys($naptar),
            static fn($datum) => $datum >= $tol && $datum <= $ig
        );

        $datumok = $kesobbi($naptar);
        if (!$datumok) {
            $vege = Carbon::create($ma->year + 2, 1, 1, 0, 0, 0, $ma->timezone);
            $naptar = self::occurrencesByDate($church, $ma, (int) round($ma->diffInDays($vege)));
            $datumok = $kesobbi($naptar);
        }
        if (!$datumok) {
            return null;
        }

        $datum = min($datumok);
        // Ha van a napon ismert időpontú alkalom, azt írjuk ki.
        $alkalmak = array_map(static fn($a) => self::event($a, $sajatRitus), $naptar[$datum]);
        $ismertek = array_values(array_filter($alkalmak, static fn($a) => !$a['ismeretlen']));

        $nap = Carbon::parse($datum, $ma->timezone);
        // Egy évnél távolabbi napnál a hónap és a nap félreérthető lenne.
        $ev = $nap->gte($ma->copy()->addYear()) ? $nap->year . '. ' : '';

        return [
            'datum'   => $datum,
            'felirat' => mb_strtolower(self::NAPOK[(int) $nap->dayOfWeek])
                . ' (' . $ev . self::HONAPOK[(int) $nap->month] . ' ' . $nap->day . '.)',
            'alkalom' => $ismertek[0] ?? $alkalmak[0],
        ];
    }

    /**
     * A hosszú megjegyzés az ünnepi és alkalmi napoknál csak akkor marad, ha följebb még nem
     * szerepelt. Enélkül telefonon több képernyőn át ugyanaz a szöveg ismétlődne.
     */
    private static function withoutRepeatedComments(array $napok, array $alkalmiak): array {
        $latott = [];
        foreach (array_merge(...array_column($napok, 'alkalmak')) as $a) {
            $latott[$a['megjegyzes']] = true;
        }
        foreach ($alkalmiak as &$nap) {
            foreach ($nap['alkalmak'] as &$a) {
                $szoveg = $a['megjegyzes'];
                if (isset($latott[$szoveg]) && mb_strlen($szoveg) > self::HOSSZU_MEGJEGYZES) {
                    $a['megjegyzes'] = '';
                }
                $latott[$szoveg] = true;
            }
            unset($a);
        }
        unset($nap);

        return $alkalmiak;
    }

    /** Egy nap felirata és alkalmai, kiírható alakban. */
    private static function day(Carbon $nap, array $alkalmak, string $sajatRitus, int $hanyadik): array {
        $nev = self::NAPOK[(int) $nap->dayOfWeek];
        if ($hanyadik < 2) {
            $nev = ($hanyadik === 0 ? 'Ma, ' : 'Holnap, ') . mb_strtolower($nev);
        }

        // Ha a heti és az ünnepi miserendben is szerepel ugyanaz az alkalom, egyszer írjuk ki.
        $kiirva = [];
        foreach ($alkalmak as $a) {
            $sor = self::event($a, $sajatRitus);
            $kiirva[serialize($sor)] = $sor;
        }

        return [
            'datum'    => $nap->toDateString(),
            'felirat'  => $nev . ' (' . self::HONAPOK[(int) $nap->month] . ' ' . $nap->day . '.)',
            'alkalmak' => array_values($kiirva),
        ];
    }

    /** Egy alkalom kiírható alakban; a templomoldal doboza (ScheduleBox) is ezt használja. */
    public static function event(array $a, string $sajatRitus): array {
        // A cím lehet kulcs is (MASS_TITLE.ADORATION), a t() a szabad szöveget meghagyja.
        $cim = trim($a['cim']) === '' ? 'Szentmise' : t($a['cim']);

        $nyelv = '';
        if ($a['nyelvek'] && $a['nyelvek'] !== ['hu']) {
            $nyelv = implode('-', array_map(static fn($l) => t('LANGUAGES.' . $l, $l), $a['nyelvek'])) . ' nyelven';
        }

        $ritus = strtoupper($a['ritus']);
        $ritus = ($ritus === '' || $ritus === $sajatRitus) ? '' : t($ritus);

        $megjegyzes = $a['megjegyzes'] === \ExternalCalendarImporter::IMPORT_MARKER ? '' : $a['megjegyzes'];
        $megjegyzes = preg_replace('#<br\s*/?>#i', ' ', $megjegyzes);
        $megjegyzes = trim(html_entity_decode(strip_tags($megjegyzes), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $hely = $a['hely'];
        if ($hely) {
            $hely['terkep'] = $hely['lat'] === null ? null
                : 'https://www.openstreetmap.org/?mlat=' . $hely['lat'] . '&mlon=' . $hely['lon']
                    . '#map=16/' . $hely['lat'] . '/' . $hely['lon'];
        }

        // A 0:00-s heti alkalom időpontja nem ismert; a nem heti (éjféli mise) valódi.
        $ismeretlen = $a['heti'] && $a['ido'] === '00:00';

        return [
            'ido'        => $ismeretlen ? 'időpont ismeretlen' : (int) substr($a['ido'], 0, 2) . substr($a['ido'], 2),
            'ismeretlen' => $ismeretlen,
            'kezdet'     => $a['kezdet'],
            'cim'        => $cim,
            'nyelv'      => $nyelv,
            'ritus'      => $ritus,
            'megjegyzes' => $megjegyzes,
            'hely'       => $hely,
        ];
    }
}
