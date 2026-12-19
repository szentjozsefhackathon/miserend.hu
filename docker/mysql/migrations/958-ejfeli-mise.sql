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
-- Az `updated_at` a mai budapesti nap lesz, így a következő `updateMasses` teljes
-- újraindexelést indít. Nem a CURDATE(): az a munkamenet zónájában számol (a mariadb
-- parancssorban UTC), éjfél és 01:00 között a tegnapot adná, az index vízjele (PHP,
-- budapesti idő) pedig ezt régebbinek látná, és az újraindexelés elmaradna. Ha az
-- adatbázis nem ismeri a zónát (üres időzóna-táblák), marad a CURDATE(); ilyenkor ne
-- éjfél és 01:00 között fusson.
-- Többször futtatható: második futásra nincs mit átírnia.
--
-- A végén két ellenőrző lista jön (3. és 4.), mindkettőnek üresnek kell lennie. A 4. a
-- szenteste 00 órás misék listája: azokat a migráció nem írja át, l. ott.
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
    `updated_at` = COALESCE(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'Europe/Budapest')), CURDATE())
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
    `updated_at` = COALESCE(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'Europe/Budapest')), CURDATE())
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

-- 4) Ellenőrzés: szenteste 00 órás mise (karácsonyi szabály, 24-e, 00:xx). Ugyanúgy a
--    23-áról 24-ére virradó éjjel jelenik meg, mint a 24:00-ás sor, de a 3. lista nem
--    látja, és a migráció sem írja át. Így mentette ki a régi szerkesztő a 24:00-ás sort,
--    ha a listájából megnyitva újramentették, és ez lesz abból is, amit „Szenteste
--    00:00”-ra visznek fel. Üres listát várunk. A `mar_van_ejfeli` a templom ugyanabban
--    az időszakban már meglévő 25-ei 00 órás miséi. Javítás: docs/deploy-lepesek.md.
SELECT h.`id`, h.`church_id`, h.`period_id`, h.`title`, h.`comment`, h.`start_date`, h.`rrule`, h.`updated_at`,
       (SELECT GROUP_CONCAT(m.`id`) FROM `cal_masses` m
         WHERE m.`church_id` = h.`church_id` AND m.`period_id` = h.`period_id` AND m.`id` <> h.`id`
           AND JSON_CONTAINS(JSON_EXTRACT(m.`rrule`, '$.bymonthday'), '25')
           AND JSON_UNQUOTE(JSON_EXTRACT(m.`rrule`, '$.dtstart')) REGEXP '[T ]00:') AS `mar_van_ejfeli`
FROM `cal_masses` h
WHERE JSON_UNQUOTE(JSON_EXTRACT(h.`rrule`, '$.bymonth')) IN ('12', '[12]')
  AND JSON_CONTAINS(JSON_EXTRACT(h.`rrule`, '$.bymonthday'), '24')
  AND JSON_UNQUOTE(JSON_EXTRACT(h.`rrule`, '$.dtstart')) REGEXP '[T ]00:';
