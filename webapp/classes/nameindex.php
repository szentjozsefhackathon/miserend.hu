<?php

use Illuminate\Database\Capsule\Manager as DB;

/**
 * A templomkereső szavai az adatbázisban: melyik szó melyik templomnál, melyik mezőben
 * szerepel. A `search_words` és a `search_word_churches` táblát csak ez az osztály írja,
 * a NameSearch pedig ezekből keres.
 */
class NameIndex {

    /** A `search_word_churches.field` értékei. */
    public const TOWN = 1;
    public const NAME = 2;
    public const OTHER_NAME = 3;
    public const STREET = 4;

    private const ROMAN_NUMBERS = ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII', 'XIII',
        'XIV', 'XV', 'XVI', 'XVII', 'XVIII', 'XIX', 'XX', 'XXI', 'XXII', 'XXIII'];

    private const CHUNK = 500;
    private const MAX_WORD_LENGTH = 60;

    /** Kellenek-e a táblák valamelyik keresőnek. Ha nem, mentéskor és a cronból sem frissülnek. */
    private static function inUse(): bool {
        return \ChurchSearch::enabled() || \MassSearch::enabled();
    }

    /** A 6 óránkénti munka: az OSM-ből jött neveket hozza be. */
    public static function cron(): void {
        if (self::inUse()) {
            self::refreshAll();
        }
    }

    /** Minden látható templom szavai újra, és takarítás. Átállás előtt a beállítástól függetlenül is futtatható. */
    public static function refreshAll(): void {
        foreach (self::visibleChurches()->pluck('id')->chunk(self::CHUNK) as $ids) {
            self::refresh($ids->all());
        }

        DB::table('search_word_churches')->whereNotIn('church_id', self::visibleChurches()->select('id'))->delete();
        DB::table('search_words')->whereNotIn('id', DB::table('search_word_churches')->select('word_id'))->delete();
    }

    /**
     * Ezeknek a templomoknak a szavai újra. A nem látható (letiltott, törölt) templom
     * szavai kikerülnek.
     *
     * @param int[] $churchIds
     */
    public static function refresh(array $churchIds): void {
        // Egy tranzakció, hogy a kereső közben se lássa szavak nélkül a templomot. A zár miatt két
        // egyszerre futó frissítésből a későbbi a friss neveket írja. Ha összeakadnak, újra próbálja.
        DB::connection()->transaction(static fn() => self::refreshLocked($churchIds), 3);
    }

    private static function refreshLocked(array $churchIds): void {
        DB::table('templomok')->whereIn('id', $churchIds)->lockForUpdate()->pluck('id');

        $links = [];
        $churches = self::visibleChurches()->with(['attributes', 'boundaries'])->whereIn('id', $churchIds)->get();
        foreach ($churches as $church) {
            foreach (self::churchTexts($church) as $field => $texts) {
                foreach (self::words(implode(' ', $texts)) as $word) {
                    $links[] = ['word' => $word, 'church_id' => $church->id, 'field' => $field];
                }
            }
        }

        $wordIds = self::wordIds(array_values(array_unique(array_column($links, 'word'))));
        $rows = [];
        foreach ($links as $link) {
            $rows[] = ['word_id' => $wordIds[$link['word']], 'church_id' => $link['church_id'], 'field' => $link['field']];
        }

        DB::table('search_word_churches')->whereIn('church_id', $churchIds)->delete();
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('search_word_churches')->insertOrIgnore($chunk);
        }
    }

    /**
     * Templom mentése után. A hiba nem állíthatja meg a mentést: naplózzuk, a refreshAll()
     * úgyis pótolja.
     *
     * @param int[] $churchIds
     */
    public static function refreshAfterSave(array $churchIds): void {
        if (!self::inUse()) {
            return;
        }
        try {
            self::refresh($churchIds);
        } catch (\Throwable $e) {
            error_log('[NameIndex] ' . implode(', ', $churchIds) . ': ' . $e->getMessage());
        }
    }

    /**
     * A szöveg szavai kisbetűvel, ékezet nélkül, mindegyik egyszer. A beírt szöveget is ez
     * bontja szét, így a két oldal biztosan egyforma. A „8/b" házszám egy szó (8b), az
     * „u." és az „u 8" utca, a „szt" szent, a „bp" Budapest.
     *
     * @return string[]
     */
    public static function words(string $text): array {
        $text = strtolower(\Illuminate\Support\Str::ascii(mb_scrub($text)));
        $text = preg_replace(
            ['~(\d)\s*/\s*([a-z])\b~', '~\bu(\.|(?=\s*\d))~', '~\bszt\b~', '~\bbp\b~'],
            ['$1$2', 'utca ', 'szent', 'budapest'],
            $text
        );
        $words = preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_map(fn($word) => substr($word, 0, self::MAX_WORD_LENGTH), $words)));
    }

    /** Ugyanazok a templomok, amelyek a keresőindexben is benne vannak. */
    private static function visibleChurches() {
        return \Eloquent\Church::where('ok', 'i');
    }

    /** @return array<int, string[]> mező => szövegek */
    private static function churchTexts(\Eloquent\Church $church): array {
        $town = [$church->locationCityName()];
        // A budapesti kerület arab számmal is, ahogy a Church::toAPIArray() teszi.
        if (preg_match('/^Budapest ([IVX]+)\. kerület$/', $town[0], $match)) {
            $town[] = array_search($match[1], self::ROMAN_NUMBERS) . '. kerület';
        }

        return [
            self::TOWN       => $town,
            self::NAME       => $church->names,
            self::OTHER_NAME => [...$church->alternative_names, (string) $church->ismertnev],
            self::STREET     => [(string) $church->cim],
        ];
    }

    /**
     * A szavak azonosítói; ami még nincs meg, azt felveszi.
     *
     * @param string[] $words
     * @return array<string, int> szó => azonosító
     */
    private static function wordIds(array $words): array {
        $known = DB::table('search_words')->whereIn('word', $words);

        $ids = (clone $known)->pluck('id', 'word')->all();
        $new = array_values(array_filter($words, fn($word) => !isset($ids[$word])));
        if ($new === []) {
            return $ids;
        }
        foreach (array_chunk($new, 1000) as $chunk) {
            DB::table('search_words')->insertOrIgnore(
                array_map(fn($word) => ['word' => $word, 'length' => strlen($word)], $chunk)
            );
        }
        // Zárral olvas, mert a sima olvasás nem látja, amit közben egy másik frissítés vett fel.
        return $known->sharedLock()->pluck('id', 'word')->all();
    }
}
