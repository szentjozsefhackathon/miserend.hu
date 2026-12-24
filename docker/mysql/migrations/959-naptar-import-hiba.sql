-- #959: a külső naptár legutóbbi importhibája, naptáronként.
--
-- A naptár-import cronja élesben szeptember 17. óta sikertelen, de hogy MELYIK naptár
-- miatt, az sem a /health-en, sem ebben a táblában nem látszott (csak egy kézi futás
-- kimenetében): itt csak a sikeres import ideje (`last_import_at`) állt. Mostantól a
-- hiba szövege és ideje is ide kerül, a következő sikeres import pedig törli, tehát a
-- kitöltött `last_error` mindig a LEGUTÓBBI próbálkozásról szól. A /health ebből
-- listázza a hibás naptárakat.
--
-- A `last_error_at` szándékosan DATETIME, nem TIMESTAMP: a munkamenet-időzóna nem
-- konvertálja, így a #890 időzóna-javításának nem kell tudnia róla.
--
-- Csak hozzáad: két NULL-ozható oszlop, a meglévő sorok NULL-t kapnak. A kóddal együtt,
-- vagy előtte kell lefutnia: enélkül minden naptár mentése `Unknown column` hibával
-- elhasal, és a cron piros marad.
--
-- Futtatás:
--    docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--      < docker/mysql/migrations/959-naptar-import-hiba.sql

USE `miserend`;

ALTER TABLE `external_calendars`
  ADD COLUMN IF NOT EXISTS `last_error` TEXT NULL DEFAULT NULL AFTER `last_import_at`,
  ADD COLUMN IF NOT EXISTS `last_error_at` DATETIME NULL DEFAULT NULL AFTER `last_error`;
