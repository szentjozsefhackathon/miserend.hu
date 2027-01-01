<?php
// Csak parancssorból: webről a lekérdezés-sztring is $argv-be kerülne (register_argc_argv).
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
/**
 * #947: a már feltöltött képek metaadat-tisztítása.
 *
 * A #947 előtt az 1200×800-nál kisebb kép bájtra pontosan került ki a nyilvános címére,
 * minden metaadatával (gépmodell, készítés ideje, MakerNote, XMP, akár GPS). A törölt
 * képek fájljai pedig a lemezen és a régi URL-jükön maradtak. A feltöltés javítása az
 * újakat védi; ez a szkript a meglévőket nézi át.
 *
 * ALAPBÓL CSAK OLVAS, és csak számokat ír ki — koordinátát, nevet soha, útvonalat csak
 * `--list`-tel.
 *
 *   docker exec <app-konténer> php /miserend/webapp/tools/photo-metadata-clean.php
 *       [--apply] [--limit=N] [--delete-orphans] [--list]
 *
 *   (élesben a konténer: miserend-prod-miserend-1, fejlesztőin: miserend-miserend-1)
 *
 *   --apply           a metaadatos JPEG/PNG fájlokat újrakódolja (90-es minőséggel, az
 *                     EXIF-tájolás szerint elforgatva, átméretezés nélkül) és atomikusan a
 *                     helyükre teszi. A fájlnév nem változik: az URL-ek, az API és az
 *                     sqlite-export változatlan. Az álló képek bélyegképét újragyártja, és
 *                     a `photos` sor méretét felcseréli.
 *   --limit=N         legfeljebb N fájlt kódol újra (próbafutás).
 *   --delete-orphans  törli azokat a képfájlokat, amelyekhez nincs `photos` sor (a #947
 *                     előtt törölt képek). Az egy óránál fiatalabbat kihagyja: lehet, hogy
 *                     épp most töltik fel. Előtte nézd át a listát: `--list`.
 *   --list            fájlonként is kiírja a találatokat.
 *
 * Élő oldal mellett is futtatható: a friss árvát nem törli, és a futás közben törölt képet
 * nem hozza vissza.
 *
 * Előtte mentés kell — és a mentés ugyanazokat a metaadatokat tartalmazza, amiket
 * eltávolítunk, tehát az ellenőrzés után azt is törölni kell. A lépések:
 * docs/deploy-lepesek.md.
 *
 * A memóriakorlátba nem férő (régi, nagy) képeket kihagyja és a hibák közt jelenti:
 * azokhoz `php -d memory_limit=1G` kell.
 *
 * Kilépési kód: 0, ha a kért munka kész, 1, ha maradt belőle (vagy hiba volt), 2, ha nincs
 * meg a képkönyvtár. Kapcsoló nélkül: 1, ha van metaadatos vagy forgatandó fájl, vagy
 * törölhető árva kép. `--apply`: 1, ha maradt metaadatos vagy forgatandó fájl. `--delete-
 * orphans`: 1, ha maradt árva kép (a friss is). A nem kép árva (l. tools/photo-audit.php)
 * a kódot nem befolyásolja, a hiba és a nem írható könyvtár mindig 1.
 */

require __DIR__ . '/../load.php';

$opciok = getopt('', ['apply', 'delete-orphans', 'list', 'limit:']);
$alkalmaz = isset($opciok['apply']);
$arvak = isset($opciok['delete-orphans']);

$photo = new \Eloquent\Photo();
$gyoker = $photo->pathToPhotos;

if (!is_dir($gyoker)) {
    fwrite(STDERR, "Nincs meg a képkönyvtár: $gyoker\n");
    exit(2);
}

printf("Képkönyvtár: %s\n", $gyoker);
printf("Mód: %s%s%s\n\n", $alkalmaz ? 'TISZTÍTÁS' : 'csak olvasás',
    $arvak ? ', árva fájlok TÖRLÉSE' : '',
    isset($opciok['limit']) ? ', legfeljebb ' . (int) $opciok['limit'] . ' fájl' : '');

$j = \PhotoMetadata::tisztit($gyoker, [
    'alkalmaz' => $alkalmaz,
    'arvak_torlese' => $arvak,
    'limit' => $opciok['limit'] ?? null,
    'lista' => isset($opciok['list']),
]);

$tipusok = [];
foreach ($j['tipus'] as $tipus => $db) {
    if ($db > 0) {
        $tipusok[] = "$tipus $db";
    }
}
printf("Átnézett fájl:          %d\n", $j['fajl']);
printf("  típus szerint:        %s\n", $tipusok ? implode(', ', $tipusok) : '-');
printf("Metaadatos / forgatandó: %d\n", $j['szennyezett']);
foreach ($j['jelzok'] as $jelzo => $db) {
    if ($db > 0) {
        printf("  %-21s %d\n", $jelzo . ':', $db);
    }
}
printf("Árva fájl (nincs sora): %d (nem kép: %d, egy óránál fiatalabb: %d)\n",
    $j['arva'], $j['arva_nem_kep'], $j['arva_friss']);

if ($alkalmaz || $arvak) {
    printf("\nÚjrakódolva:            %d\n", $j['javitott']);
    printf("  elforgatva:           %d (bélyegkép újra: %d, sorban felcserélt méret: %d)\n",
        $j['elforgatott'], $j['kicsi_ujra'], $j['meretcsere']);
    printf("  közben törölték:      %d\n", $j['kozben_eltunt']);
    printf("Árva fájl törölve:      %d\n", $j['arva_torolve']);
}

if ($j['nem_irhato']) {
    printf("\nNEM ÍRHATÓ könyvtár (%d) — kihagytam, l. tools/photo-dir-check.php:\n", count($j['nem_irhato']));
    foreach ($j['nem_irhato'] as $konyvtar) {
        printf("  %s\n", $konyvtar);
    }
}
if ($j['hibak']) {
    printf("\nHIBA (%d):\n", count($j['hibak']));
    foreach ($j['hibak'] as $ut => $hiba) {
        printf("  %s\n      -> %s\n", $ut, $hiba);
    }
}
if ($j['lista']) {
    printf("\nTalálatok:\n");
    foreach ($j['lista'] as $sor) {
        printf("  %s\n", $sor);
    }
}

exit(\PhotoMetadata::vanTennivalo($j) ? 1 : 0);
