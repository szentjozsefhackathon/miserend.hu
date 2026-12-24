-- #959: a külső naptár legutóbbi importhibája, naptáronként.
--
-- Az éles migrációt lásd: docker/mysql/migrations/959-naptar-import-hiba.sql
--
-- A sikeres import törli, tehát a kitöltött `last_error` mindig a legutóbbi próbálkozásról
-- szól. A `last_error_at` DATETIME: a munkamenet-időzóna (#890) nem konvertálja.

USE `miserend`;

ALTER TABLE `external_calendars`
  ADD COLUMN IF NOT EXISTS `last_error` TEXT NULL DEFAULT NULL AFTER `last_import_at`,
  ADD COLUMN IF NOT EXISTS `last_error_at` DATETIME NULL DEFAULT NULL AFTER `last_error`;
