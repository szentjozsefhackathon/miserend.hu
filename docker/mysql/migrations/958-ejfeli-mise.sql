-- #958: a 24:00-ra mentett éjféli misék átírása a következő nap 00:00-jára.
--
-- A régi `misek` tábla `ido` mezője TIME volt, abba a '24:00:00' belefért. Az átállás
-- (`webapp/classes/html/calendar/migrate.php`, azóta törölve) ezt szó szerint fűzte az
-- időszak kezdetéhez: `2026-12-24T24:00:00`, a nap pedig a régi `tol` mezőből jött
-- (`bymonthday [24]`). A #958 előtti kód ezt dec. 24. 00:00-nak veszi (a 23-áról 24-ére
-- virradó éjjel), a szerkesztő naptára sehova sem teszi. A helyesen rögzített éjféli
-- mise alakja: 00:00, `bymonthday [25]`.
--
-- Csak az egyértelmű sorokat írja át, ugyanazokat, mint a `CalMass::midnight24ToNextDay()`:
--   1. Karácsony-szabály (havi, `bymonth` 12, egyetlen `bymonthday` 24 vagy 25, más
--      szabálymező nincs): a kezdés és a dtstart a következő nap 00:00, a nap +1;
--   2. időszak nélküli egyszeri alkalom (nincs szabály, vagy napi, `count` 1): csak a
--      dátum lép.
-- A heti, a „hónap n. napja" és a páros-páratlan heti 24:00-ás sort NEM írja át (az
-- eltolás ott nem ugyanazt a napot adja); ha ilyen van, a lenti ellenőrzés kilistázza.
--
-- Az `updated_at` frissül, így az ES-újraindexelés a következő futáskor átveszi.
-- Többször futtatható: második futásra nincs mit átírnia.
--
-- FUTTATÁS (a kódtól független, akár a deploy előtt is). Jelszókérés nélkül, mert
-- csővel a jelszókérés a fájl első sorát olvasná be:
--   docker exec -i <mysql-konténer> sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/958-ejfeli-mise.sql

-- 1) Karácsony-szabály.
UPDATE `cal_masses`
SET `start_date` = CONCAT(DATE_FORMAT(DATE_ADD(LEFT(`start_date`, 10), INTERVAL 1 DAY), '%Y-%m-%d'), 'T00:00:00'),
    `rrule` = JSON_SET(`rrule`,
        '$.dtstart', CONCAT(DATE_FORMAT(DATE_ADD(LEFT(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.dtstart')), 10), INTERVAL 1 DAY), '%Y-%m-%d'), 'T00:00:00'),
        '$.bymonthday', JSON_ARRAY(CAST(JSON_EXTRACT(`rrule`, '$.bymonthday[0]') AS UNSIGNED) + 1)),
    `updated_at` = CURDATE()
WHERE `period_id` IS NOT NULL
  AND `start_date` REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ]24:00(:00)?$'
  AND JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.dtstart')) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ]24:00(:00)?$'
  AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'monthly'
  AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonth')) IN ('INTEGER', 'ARRAY')
  AND JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.bymonth')) IN ('12', '[12]')
  AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonthday')) = 'ARRAY'
  AND JSON_LENGTH(`rrule`, '$.bymonthday') = 1
  AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonthday[0]')) = 'INTEGER'
  AND JSON_EXTRACT(`rrule`, '$.bymonthday[0]') IN (24, 25)
  -- freq, dtstart, bymonth, bymonthday, és legfeljebb még until: más mező nincs
  AND JSON_LENGTH(`rrule`) = 4 + JSON_CONTAINS_PATH(`rrule`, 'one', '$.until');

-- 2) Időszak nélküli egyszeri alkalom.
UPDATE `cal_masses`
SET `start_date` = CONCAT(DATE_FORMAT(DATE_ADD(LEFT(`start_date`, 10), INTERVAL 1 DAY), '%Y-%m-%d'), 'T00:00:00'),
    `rrule` = IF(`rrule` IS NULL, NULL, JSON_SET(`rrule`,
        '$.dtstart', CONCAT(DATE_FORMAT(DATE_ADD(LEFT(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.dtstart')), 10), INTERVAL 1 DAY), '%Y-%m-%d'), 'T00:00:00'))),
    `updated_at` = CURDATE()
WHERE `period_id` IS NULL
  AND `start_date` REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ]24:00(:00)?$'
  AND (`rrule` IS NULL OR (
        JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.dtstart')) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ]24:00(:00)?$'
    AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'daily'
    AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.count')) = 'INTEGER'
    AND JSON_EXTRACT(`rrule`, '$.count') = 1
    -- freq, dtstart, count, és legfeljebb még until
    AND JSON_LENGTH(`rrule`) = 3 + JSON_CONTAINS_PATH(`rrule`, 'one', '$.until')
  ));

-- 3) Ellenőrzés: ami 24 órás maradt, azt kézzel kell eldönteni. Üres listát várunk.
SELECT `id`, `church_id`, `period_id`, `start_date`, `rrule`
FROM `cal_masses`
WHERE `start_date` REGEXP '[T ]24:'
   OR JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.dtstart')) REGEXP '[T ]24:'
   OR JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.until')) REGEXP '[T ]24:';
