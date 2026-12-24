<?php

use Carbon\Carbon;

/**
 * A templomoldal miserend-dobozának adatai: az idei és a jövő év minden alkalma.
 *
 * A két év együtt megy ki az oldallal (templomonként tömörítve 1-2 kB), ezért a lapozás, a szűrés és
 * az ugrás egy napra a böngészőben történik (`js/miserend-doboz.js`), újabb kérés nélkül.
 * Az időpontok ugyanonnan jönnek, mint a nyomtatható lapon és a szerveroldali listán
 * (`WeekSchedule::occurrencesByDate()`), tehát a három nem mondhat mást.
 */
class ScheduleBox {

    private const FAJTAK = [
        'ADORATION' => 'imadas',
        'CONFESSION' => 'gyontatas',
        'OTHER' => 'egyeb',
    ];

    private const NAP_RAGOK = [
        // [mikor?, mettől?, meddig?, a hónap hányadik ...?]
        'MO' => ['hétfőn', 'hétfőtől', 'hétfőig', 'hétfőjén'],
        'TU' => ['kedden', 'keddtől', 'keddig', 'keddjén'],
        'WE' => ['szerdán', 'szerdától', 'szerdáig', 'szerdáján'],
        'TH' => ['csütörtökön', 'csütörtöktől', 'csütörtökig', 'csütörtökén'],
        'FR' => ['pénteken', 'péntektől', 'péntekig', 'péntekén'],
        'SA' => ['szombaton', 'szombattól', 'szombatig', 'szombatján'],
        'SU' => ['vasárnap', 'vasárnaptól', 'vasárnapig', 'vasárnapján'],
    ];

    private const SORSZAMOK = [1 => 'első', 2 => 'második', 3 => 'harmadik', 4 => 'negyedik', 5 => 'ötödik', -1 => 'utolsó'];

    private const KARACSONY = [24 => 'szenteste', 25 => 'karácsonykor', 26 => 'karácsony másnapján'];

    private const HUSVET = [
        'TH' => 'nagycsütörtökön', 'FR' => 'nagypénteken', 'SA' => 'a húsvéti vigílián',
        'SU' => 'húsvétvasárnap', 'MO' => 'húsvéthétfőn',
    ];

    /**
     * Megmutathatja-e a doboz ennek a templomnak a miserendjét?
     *
     * Két fajta misét a szerver ma másképp bont ki, mint a naptár, ezért ott a naptár marad:
     * - #974: a páros és páratlan heti szabályokat a kettő ellentétes hétre teszi;
     * - az importált naptárak ismétlődő sorainál (nincs időszakuk) a kibontás csak az első évet
     *   adja, és a lemondott napokat is kiírja.
     */
    public static function canShow(\Eloquent\Church $church): bool {
        return !\Eloquent\CalMass::where('church_id', $church->id)->get()
            ->contains(static fn($mise) => !empty($mise->rrule['byweekno']) || $mise->isImportedSeries());
    }

    /** Az idei év elejétől a jövő év végéig, ahogy a doboz lapozható. */
    public static function calendar(\Eloquent\Church $church, Carbon $ma): array {
        $elso = $ma->copy()->startOfYear();
        $vege = $elso->copy()->addYears(2);
        return \WeekSchedule::occurrencesByDate($church, $elso, (int) round($elso->diffInDays($vege)));
    }

    /**
     * @param array $naptar a `calendar()` eredménye
     * @return array{templom:int, domain:string, ma:string, elso:string, utolso:string, alkalmak:array, napok:string, unnepek:object}
     */
    public static function data(\Eloquent\Church $church, Carbon $ma, array $naptar): array {
        $sajatRitus = strtoupper((string) $church->denomination);
        $misek = \Eloquent\CalMass::with('period')->where('church_id', $church->id)->get()->keyBy('id');
        $fajtak = new \MassDefinitions();

        $elso = $ma->copy()->startOfYear();
        $utolso = $ma->copy()->addYear()->endOfYear()->startOfDay();

        $alkalmak = []; // a különböző alkalmak, mindegyik egyszer
        $sorszam = [];
        $napok = [];    // naponként az alkalmak sorszámai
        $napokSzama = (int) round($elso->diffInDays($utolso));
        for ($i = 0; $i <= $napokSzama; $i++) {
            $nap = gmdate('Y-m-d', gmmktime(0, 0, 0, 1, 1 + $i, $elso->year));
            $sorok = [];
            foreach (self::withoutDuplicates($naptar[$nap] ?? [], $sajatRitus) as $a) {
                $kulcs = $a['mise'] . '|' . $a['ido'] . '|' . (int) $a['heti'];
                if (!isset($sorszam[$kulcs])) {
                    $sorszam[$kulcs] = count($alkalmak);
                    $alkalmak[] = self::line($a, $misek[$a['mise']], $sajatRitus, $fajtak);
                }
                $sorok[] = $sorszam[$kulcs];
            }
            $napok[] = implode(',', $sorok);
        }

        return [
            'templom'  => (int) $church->id,
            'domain'   => DOMAIN,
            'ma'       => $ma->toDateString(),
            'elso'     => $elso->toDateString(),
            'utolso'   => $utolso->toDateString(),
            'alkalmak' => $alkalmak,
            'napok'    => implode('.', $napok),
            'unnepek'  => (object) self::feasts($elso, $utolso),
        ];
    }

    /**
     * Ha a heti és az ünnepi miserendben is szerepel ugyanaz az alkalom, egyszer kell. Az
     * ünnepi marad meg, mert abból tudjuk, hogy a nap az alkalmi napok közé tartozik.
     */
    private static function withoutDuplicates(array $alkalmak, string $sajatRitus): array {
        // Két azonos alkalom csak azonos időben lehet, ez pedig ritka.
        $idok = array_column($alkalmak, 'ido');
        if (count($idok) === count(array_unique($idok))) {
            return $alkalmak;
        }
        $marad = [];
        foreach ($alkalmak as $a) {
            $kulcs = serialize(\WeekSchedule::event($a, $sajatRitus));
            if (!isset($marad[$kulcs]) || ($marad[$kulcs]['heti'] && !$a['heti'])) {
                $marad[$kulcs] = $a;
            }
        }
        return array_values($marad);
    }

    /** Egy alkalom a doboznak; ami üres, az kimarad. */
    private static function line(array $a, \Eloquent\CalMass $mise, string $sajatRitus, \MassDefinitions $fajtak): array {
        $sor = \WeekSchedule::event($a, $sajatRitus);
        $idegen = array_values(array_diff($a['nyelvek'], ['hu']));
        return array_filter([
            'ido'        => $sor['ismeretlen'] ? '' : $sor['ido'],
            'cim'        => $sor['cim'],
            'fajta'      => self::FAJTAK[$fajtak->categoryForTitle($a['cim'])] ?? 'mise',
            'jelek'      => array_map(static fn($t) => [strtolower($t), mb_strtolower(t($t))], array_values((array) $mise->types)),
            'nyelv'      => $sor['nyelv'],
            'zaszlo'     => $sor['nyelv'] === '' ? '' : strtolower((string) ($idegen[0] ?? '')),
            'ritus'      => $sor['ritus'],
            'megjegyzes' => $sor['megjegyzes'],
            'hely'       => $sor['hely'] ? ($sor['hely']['nev'] ?: 'a templomtól eltérő helyen') : '',
            'terkep'     => $sor['hely']['terkep'] ?? '',
            'alkalmi'    => $a['heti'] ? 0 : 1,
            'ismetles'   => self::recurrence($mise),
            'hossz'      => self::duration($mise->duration),
        ]);
    }

    /** Mikor ismétlődik: „Advent, minden csütörtökön”, „Minden évben, szenteste”. */
    public static function recurrence(\Eloquent\CalMass $mise): string {
        $r = (array) $mise->rrule;
        $freq = strtolower((string) ($r['freq'] ?? ''));
        if ($freq === '' || $freq === 'daily') {
            return $freq === '' || (int) ($r['count'] ?? 0) === 1 ? 'Egyszeri alkalom' : '';
        }

        // Kéthetente, negyedévente: erre nincs mondatunk, a „minden vasárnap” pedig nem volna igaz.
        if ((int) ($r['interval'] ?? 1) > 1) {
            return '';
        }

        $napok = array_values(array_intersect(array_keys(self::NAP_RAGOK), (array) ($r['byweekday'] ?? [])));
        $honap = (int) (((array) ($r['bymonth'] ?? []))[0] ?? 0);
        $honapNapja = (int) (((array) ($r['bymonthday'] ?? []))[0] ?? 0);
        $idoszak = trim((string) ($mise->period->name ?? ''));
        $kulonleges = $mise->period->special_type ?? null;

        if ($honap && $honapNapja) {
            $mikor = $honap === 12 && isset(self::KARACSONY[$honapNapja])
                ? self::KARACSONY[$honapNapja]
                : \WeekSchedule::HONAPOK[$honap] . ' ' . $honapNapja . '.';
            return 'Minden évben, ' . $mikor;
        }
        if ($kulonleges === 'EASTER' && count($napok) === 1 && isset(self::HUSVET[$napok[0]])) {
            return 'Minden évben, ' . self::HUSVET[$napok[0]];
        }

        $mikor = '';
        if ($freq === 'yearly') {
            $mikor = 'minden évben';
            $idoszak = $idoszak === 'Egész évben' ? '' : $idoszak;
        } elseif ($freq === 'monthly' && $napok && isset(self::SORSZAMOK[(int) ($r['bysetpos'] ?? 0)])) {
            $mikor = 'minden hónap ' . self::SORSZAMOK[(int) $r['bysetpos']] . ' '
                . self::joined(array_map(static fn($n) => self::NAP_RAGOK[$n][3], $napok));
        } elseif ($freq === 'weekly' && $napok) {
            $mikor = self::weekdays($napok);
        }

        $szoveg = implode(', ', array_filter([$idoszak, $mikor]));
        return mb_strtoupper(mb_substr($szoveg, 0, 1)) . mb_substr($szoveg, 1);
    }

    /** „minden nap”, „hétfőtől péntekig minden nap”, „minden kedden és pénteken”. */
    private static function weekdays(array $napok): string {
        $sorrend = array_flip(array_keys(self::NAP_RAGOK));
        $db = count($napok);
        if ($db === 7) {
            return 'minden nap';
        }
        if ($db > 2 && $sorrend[$napok[$db - 1]] - $sorrend[$napok[0]] === $db - 1) {
            return self::NAP_RAGOK[$napok[0]][1] . ' ' . self::NAP_RAGOK[$napok[$db - 1]][2] . ' minden nap';
        }
        return 'minden ' . self::joined(array_map(static fn($n) => self::NAP_RAGOK[$n][0], $napok));
    }

    private static function joined(array $szavak): string {
        $utolso = array_pop($szavak);
        return $szavak ? implode(', ', $szavak) . ' és ' . $utolso : $utolso;
    }

    private static function duration($hossz): string {
        $reszek = [];
        foreach (['days' => 'nap', 'hours' => 'óra', 'minutes' => 'perc'] as $kulcs => $egyseg) {
            if (!empty($hossz[$kulcs])) {
                $reszek[] = (int) $hossz[$kulcs] . ' ' . $egyseg;
            }
        }
        return implode(' ', $reszek);
    }

    /** Az ünnepnapok neve. Ha a forrás nem érhető el, a doboz enélkül is teljes. */
    private static function feasts(Carbon $elso, Carbon $utolso): array {
        try {
            return self::feastsOfYear($elso->year) + self::feastsOfYear($utolso->year);
        } catch (\Throwable $e) {
            error_log('Miserend-doboz: az ünnepek neve nem érhető el: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * A forrás évente 9 MB-os fájl, és a kiolvasása minden oldalletöltést 30-40 ms-mal
     * lassítana, ezért a néhány tucat nevet egy hétre külön is eltesszük.
     *
     * Az üres eredményt is eltesszük, egy órára: a jövő év fájlja sokáig nincs meg a forrásnál,
     * és enélkül addig minden megnyitás újra kérné.
     *
     * @return array<string, string> dátum => az ünnep neve
     */
    public static function feastsOfYear(int $ev, ?\ExternalApi\NapilelkibatyuApi $forras = null): array {
        $fajl = PATH . 'fajlok/tmp/unnepnevek_' . $ev . '.json';
        $regi = is_file($fajl) ? (array) json_decode((string) file_get_contents($fajl), true) : null;
        if ($regi !== null && filemtime($fajl) > strtotime($regi ? '-1 week' : '-1 hour')) {
            return $regi;
        }

        $forras ??= new \ExternalApi\NapilelkibatyuApi();
        $forras->quiet = true; // a hiányzó év várt eset, a látogatónak nem kell üzenet róla
        $unnepek = [];
        foreach ($forras->getLiturgicalDaysInRange("$ev-01-01", "$ev-12-31") as $datum => $nap) {
            if ($nap['level'] < 5 && trim((string) $nap['name']) !== '') {
                $nev = preg_replace('/ – Ünnepi mise$/u', '', trim($nap['name']));
                $unnepek[$datum] = mb_strtoupper(mb_substr($nev, 0, 1)) . mb_substr($nev, 1);
            }
        }
        // Ha a forrás épp nem elérhető, a régi nevek jobbak a semminél.
        $unnepek = $unnepek ?: ($regi ?? []);
        if (!\ExternalApi\ExternalApi::isOffline()) {
            @file_put_contents($fajl, json_encode($unnepek, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
        return $unnepek;
    }
}
