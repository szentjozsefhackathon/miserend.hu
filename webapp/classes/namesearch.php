<?php

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Templomok keresése beírt szövegre (név, másik név, település, utca, terület) a NameIndex
 * tábláiból (NAME_SEARCH=sql).
 */
class NameSearch {

    /** Ennél több templomot nem adunk vissza: az Elasticsearch egy lapon ennyit enged. */
    private const LIMIT = 10000;

    /** Ennyi beírt betűt és szót veszünk figyelembe: a többi csak lassítana. */
    private const MAX_LENGTH = 300;
    private const MAX_WORDS = 15;

    /** A „Kulcsszó" felirat vége, ha nincs olyan találat, ahol minden beírt szó megvan. */
    public const PARTIAL_NOTE = ' (minden szóra nincs találat, ezek a legközelebbiek)';

    /**
     * Hétköznapi szavak, amelyek nem mondják meg, melyik templom kell. Nélkülük keresünk, mert
     * a „Győr mise" különben csak a Misézőhely nevű helyeket adná, a „Szeged este" a Kecskéstelepet,
     * a „Debrecen katolikus" a görögkatolikus templomokat.
     */
    private const EVERYDAY_WORDS = [
        'mise', 'misek', 'miset', 'szentmise', 'szentmisek', 'miserend', 'miserendje', 'miserendek',
        'miseidopont', 'miseidopontok', 'idopont', 'idopontok', 'ora', 'orakor',
        'ma', 'mai', 'holnap', 'holnapi', 'reggel', 'reggeli', 'delelott', 'delelotti', 'delutan', 'delutani', 'este', 'esti',
        'hetfo', 'hetfoi', 'kedd', 'keddi', 'szerda', 'szerdai', 'csutortok', 'csutortoki', 'pentek', 'penteki',
        'szombat', 'szombati', 'vasarnap', 'vasarnapi', 'hetkoznap', 'hetkoznapi', 'hetvege', 'hetvegen', 'hetvegi',
        'katolikus', 'a', 'az', 'hol', 'mikor', 'van', 'lesz',
    ];

    /** Mennyit ér a találat aszerint, hogy hol van a szó. */
    private const FIELD_SCORE = [
        NameIndex::TOWN       => 4,
        NameIndex::NAME       => 3,
        NameIndex::OTHER_NAME => 2.5,
        NameIndex::STREET     => 2,
    ];

    /**
     * És aszerint, hogy mennyire ugyanaz a szó. A lépések akkorák, hogy az utcában álló
     * ugyanaz a szó is előrébb legyen, mint a település, amelyik csak így kezdődik.
     */
    private const SAME = 1.0;
    private const BEGINNING = 0.45;
    private const PART = 0.2;
    private const TYPING_ERROR = 0.09;
    /** Ugyanaz a szó, és egy hely neve: részleges találatnál ez dönt. */
    private const PLACE = 2.0;

    /**
     * Az a templom találat, amelyiknél minden beírt szó megvan, bármelyik mezőben. A beírt
     * terület (megye, kerület) szavai az ottani templomoknál is megvannak. Ha nincs ilyen
     * templom, a legközelebbiek jönnek, l. closest().
     *
     * @param bool $typing még gépelik (javaslatok): az utolsó szó lehet egy hosszabb szó eleje
     * @return array{churches: array<int, float>, words: array<string, int[]>, partial: bool} a
     *         találatok pontszámmal, szavanként minden templom, ahol az a (szükséges) szó megvan,
     *         és hogy hiányzik-e valamelyik szó a találatokból
     * @throws \Illuminate\Database\QueryException
     */
    public static function find(string $text, bool $typing = false): array {
        $text = self::withoutEverydayWords(mb_substr(mb_scrub($text), 0, self::MAX_LENGTH), $typing);
        $words = array_slice(NameIndex::words($text), 0, self::MAX_WORDS);
        $needed = self::neededWords($words);

        ['churches' => $inRegion, 'words' => $regionWords, 'match' => $regionMatch] = self::typedRegion($text);

        $scores = [];
        $matched = [];
        $byWord = [];
        $best = [];
        foreach ($words as $i => $word) {
            $isLast = $i === count($words) - 1;
            ['scores' => $churches, 'best' => $same, 'match' => $match] = self::churchesWithWord($word, $isLast, $isLast && $typing);
            foreach ($churches as $id => $score) {
                $scores[$id] = ($scores[$id] ?? 0) + $score * self::rarity(count($churches));
            }
            if (!in_array($word, $needed, true)) {
                continue;
            }
            if (in_array($word, $regionWords, true)) {
                $churches += array_fill_keys($inRegion, 0);
                if ($match < min($regionMatch, self::SAME)) {
                    $same = [];
                }
                if ($regionMatch >= $match) {
                    $same = [...$same, ...$inRegion];
                    $match = $regionMatch;
                }
            }
            foreach ($churches as $id => $score) {
                $matched[$id] = ($matched[$id] ?? 0) + 1;
            }
            $byWord[$word] = array_keys($churches);
            if ($same !== []) {
                $best[] = ['churches' => array_unique($same), 'match' => $match];
            }
        }
        // A csak így kezdődő terület nem ér pontot: a „Dóm" ne Dombóvárt hozza a szegedi dóm elé.
        $regionScore = $regionMatch === self::PLACE ? self::FIELD_SCORE[NameIndex::NAME] * self::rarity(count($inRegion)) : 0;
        foreach ($inRegion as $id) {
            $scores[$id] = ($scores[$id] ?? 0) + $regionScore;
        }

        $most = $matched ? max($matched) : 0;
        if ($most === 0) {
            return ['churches' => [], 'words' => $byWord, 'partial' => false];
        }
        $partial = $most < count($needed);
        $ids = $partial ? self::closest($best) : array_keys($matched, $most, true);
        $scores = array_intersect_key($scores, array_flip($ids));
        ksort($scores);
        arsort($scores);
        return ['churches' => array_slice($scores, 0, self::LIMIT, true), 'words' => $byWord, 'partial' => $partial];
    }

    /**
     * Nincs templom minden szóval: a legjobb egyezésű szó dönt, elöl a hely neve, és ha több
     * egyforma van, a legritkább. A „Szeged karácsony" a szegedi templomokat adja, a „Bosnyák tér" a
     * Bosnyák utcát, nem az összes teret. Közülük azok jönnek, ahol a legtöbb szó van meg
     * ugyanilyen jól. A gyengébb egyezés („karácsony": Nagykarácsony) csak a sorrendben számít.
     *
     * @param array<array{churches: int[], match: float}> $words szavanként a legjobban illő templomok
     * @return int[]
     */
    private static function closest(array $words): array {
        usort($words, fn($a, $b) => [$b['match'], count($a['churches'])] <=> [$a['match'], count($b['churches'])]);
        $matched = array_fill_keys($words[0]['churches'], 1);
        foreach (array_slice($words, 1) as $word) {
            if ($word['match'] >= min($words[0]['match'], self::SAME)) {
                foreach (array_intersect($word['churches'], $words[0]['churches']) as $id) {
                    $matched[$id]++;
                }
            }
        }
        return array_keys($matched, max($matched), true);
    }

    /** Ha csak ilyen szavakat írtak be, azokat keressük. Az éppen gépelt utolsó szó marad: a „mise" is lehet név eleje. */
    private static function withoutEverydayWords(string $text, bool $typing): string {
        $words = preg_split('/\s+/u', trim($text));
        // A „Római" egyedül a Római-part is lehet.
        $everyday = preg_match('/r[oó]mai\s+katolikus/iu', $text) ? [...self::EVERYDAY_WORDS, 'romai'] : self::EVERYDAY_WORDS;
        $last = $typing ? array_pop($words) : '';
        $words = array_filter($words, fn($word) => array_diff(NameIndex::words($word), $everyday) !== []);
        return trim(implode(' ', $words) . ' ' . $last) ?: $text;
    }

    /**
     * A házszám csak előrébb hozza a templomot, de nem kell meglennie. A kerület száma nem
     * házszám, és ha csak számot írtak be, azt keressük.
     *
     * @param string[] $words
     * @return string[]
     */
    private static function neededWords(array $words): array {
        $needed = [];
        foreach ($words as $i => $word) {
            if (!ctype_digit($word[0]) || str_starts_with($words[$i + 1] ?? '', 'ker')) {
                $needed[] = $word;
            }
        }
        return $needed ?: $words;
    }

    /** A ritka szó többet ér: a „templom" szinte mindenhol ott van. */
    private static function rarity(int $churchCount): float {
        return log(self::LIMIT / $churchCount);
    }

    /**
     * @return array{scores: array<int, float>, best: int[], match: float} templomonként a legjobb
     *         egyezés pontszáma, a legjobban illő templomok, és hogy azok mennyire illenek
     */
    private static function churchesWithWord(string $word, bool $isLast, bool $typing): array {
        ['words' => $similar, 'match' => $match] = self::similarWords($word, $isLast, $typing);
        $scores = [];
        $best = [];
        if ($similar !== []) {
            $rows = DB::table('search_word_churches')
                ->whereIntegerInRaw('word_id', array_keys($similar))
                ->get(['word_id', 'church_id', 'field']);
            $highest = max($similar);
            foreach ($rows as $row) {
                $score = $similar[$row->word_id] * self::FIELD_SCORE[$row->field];
                $scores[$row->church_id] = max($scores[$row->church_id] ?? 0, $score);
                if ($similar[$row->word_id] === $highest) {
                    $best[$row->church_id] = $row->church_id;
                }
            }
        }
        return ['scores' => $scores, 'best' => array_values($best), 'match' => $match];
    }

    /**
     * Az ismert szavak, amelyekre a beírt szó illik: ugyanaz, így kezdődik, benne van, és ha
     * ugyanaz nincs, akkor az elütöttek is.
     *
     * @return array{words: array<int, float>, match: float} szó-azonosító => pontszám, és a
     *         legjobb egyezés
     */
    private static function similarWords(string $word, bool $isLast, bool $typing): array {
        // Az egy-két betű csak önmagára illik, mert túl sok szóban van benne. Kivétel a két betűs
        // utolsó szó: azt lehet, hogy még gépelik, ezért annál a szó eleje is jó.
        $minLength = $isLast ? 2 : 3;
        $onlySame = self::isNumber($word) || strlen($word) < $minLength;
        $pattern = $onlySame ? $word : (strlen($word) === 2 ? "$word%" : "%$word%");

        $similar = [];
        $exists = false;
        foreach (DB::table('search_words')->where('word', 'like', $pattern)->pluck('word', 'id') as $id => $known) {
            if ($known === $word) {
                $similar[$id] = self::SAME;
                $exists = true;
            } else {
                $similar[$id] = str_starts_with($known, $word) ? self::BEGINNING : self::PART;
            }
        }

        // Aki egy település nevét írja be, arra kíváncsi: a „Győr" ne hozza a Szent György
        // templomokat, az „Érd" az erdőket. Gépelés közben nem, mert a „Magy" is település.
        $isTown = $exists && self::isMostlyTown((int) array_search(self::SAME, $similar, true));
        if ($isTown && !$typing) {
            $similar = array_filter($similar, fn($score) => $score === self::SAME);
        }
        if (!$exists && !$onlySame && strlen($word) >= 4) {
            $similar += array_fill_keys(self::misspelledWords($word), self::TYPING_ERROR);
        }
        return ['words' => $similar, 'match' => $isTown ? self::PLACE : ($similar ? max($similar) : 0.0)];
    }

    /** A szám és a római szám csak önmagára illik, különben a VII. kerület a VIII. is lenne. */
    private static function isNumber(string $word): bool {
        return ctype_digit($word[0]) || preg_match('/^[ivx]+$/', $word);
    }

    /** A „Kápolna" is település, de aki beírja, nem azt keresi: majdnem mindig név. */
    private static function isMostlyTown(int $wordId): bool {
        $churches = DB::table('search_word_churches')->where('word_id', $wordId)
            ->selectRaw('COUNT(DISTINCT church_id) AS total, SUM(field = ?) AS town', [NameIndex::TOWN])->first();
        return $churches->town * 10 >= $churches->total;
    }

    /**
     * Az ismert szavak, amelyeket így üthettek el: 8 betűtől két hiba is lehet. Ha van egy
     * hibával is megfelelő szó, a két hibával megfelelők nem kellenek.
     *
     * @return int[] szó-azonosítók
     */
    private static function misspelledWords(string $word): array {
        $length = strlen($word);
        $most = $length >= 8 ? 2 : 1;
        $known = DB::table('search_words')->whereBetween('length', [$length - $most, $length + $most])->pluck('word', 'id');

        $found = [1 => [], 2 => []];
        foreach ($known as $id => $other) {
            $errors = self::typingErrors($word, $other);
            if ($errors <= $most) {
                $found[max($errors, 1)][] = $id;
            }
        }
        return $found[1] ?: $found[2];
    }

    /** Hány elütés van a két szó között. Két felcserélt szomszédos betű egynek számít. */
    private static function typingErrors(string $a, string $b): int {
        $errors = levenshtein($a, $b);
        // A csere a levenshtein() szerint két hiba, ezért csak 2-3 hibánál lehet kevesebb.
        if ($errors === 2 || $errors === 3) {
            for ($i = 0; $i < strlen($a) - 1; $i++) {
                $swapped = $a;
                [$swapped[$i], $swapped[$i + 1]] = [$a[$i + 1], $a[$i]];
                $errors = min($errors, 1 + levenshtein($swapped, $b));
            }
        }
        return $errors;
    }

    /**
     * Beírt terület: az egész szöveg, vagy az eleje, ha még egy-két szó áll utána
     * („Pest megye rorate").
     *
     * @return array{churches: int[], words: string[], match: float} a terület templomai, szavai,
     *         és hogy ez a teljes neve-e vagy csak az eleje
     */
    private static function typedRegion(string $text): array {
        $parts = preg_split('/\s+/u', trim($text));
        for ($length = count($parts); $length > max(0, count($parts) - 3); $length--) {
            $region = implode(' ', array_slice($parts, 0, $length));
            $found = self::churchesInRegion($region);
            if ($found['churches'] !== []) {
                return $found + ['words' => NameIndex::words($region)];
            }
        }
        return ['churches' => [], 'words' => [], 'match' => 0.0];
    }

    /** @return array{churches: int[], match: float} */
    private static function churchesInRegion(string $text): array {
        $none = ['churches' => [], 'match' => 0.0];
        // A legtöbb szöveg nem terület. Ezt egy kérdés eldönti, a keresés háromszor kérdezne.
        $pattern = '%' . trim($text) . '%';
        if (!DB::table('boundaries')->where('name', 'like', $pattern)->orWhere('alt_name', 'like', $pattern)->exists()) {
            return $none;
        }
        $typed = NameIndex::words($text);
        $whole = [];
        $partly = [];
        foreach (\Eloquent\Boundary::whereIn('id', \Search::boundaryIdsForKeyword($text))->get(['id', 'name', 'alt_name']) as $boundary) {
            $missing = array_diff($typed, NameIndex::words($boundary->name . ' ' . $boundary->alt_name));
            if ($missing === []) {
                $whole[] = $boundary->id;
            } elseif (!array_filter($missing, self::isNumber(...))) {
                $partly[] = $boundary->id;
            }
        }
        // Az egész szó előbbre való: a „Budapest XI" nem a XII. és a XIII. kerület.
        $boundaryIds = $whole ?: $partly;
        if ($boundaryIds === []) {
            return $none;
        }
        $churches = \Eloquent\Church::where('ok', 'i')
            ->whereIn('id', DB::table('lookup_boundary_church')->whereIn('boundary_id', $boundaryIds)->select('church_id'))
            ->pluck('id')
            ->all();
        return ['churches' => $churches, 'match' => $whole ? self::PLACE : self::BEGINNING];
    }
}
