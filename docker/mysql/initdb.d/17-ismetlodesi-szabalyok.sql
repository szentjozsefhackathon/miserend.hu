-- #ISSUE: a weboldal naptára és a szerver ugyanarra a szabályra más napot ad.
--
-- A `docker/mysql/migrations/ISSUE-ismetlodesi-szabalyok.sql` másolata a friss fejlesztői
-- adatbázisnak: a seed (`05-data.sh`) az élesből jön, abban még benne vannak a hibás
-- szabályok. Ez a fájl a seed UTÁN fut (névsorrend). A magyarázat a migráció fejlécében.

USE `miserend`;

-- 1) Éves szabály: a hét-nap le.
UPDATE `cal_masses`
   SET `rrule` = JSON_REMOVE(`rrule`, '$.byweekday'),
       `updated_at` = CURDATE()
 WHERE `external_calendar_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
   AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.byweekday');

-- 2) Időszak nélküli éves szabály: a záródátum le. A szerver ilyenkor is évente generál.
UPDATE `cal_masses`
   SET `rrule` = JSON_REMOVE(`rrule`, '$.until'),
       `updated_at` = CURDATE()
 WHERE `external_calendar_id` IS NULL
   AND `period_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'yearly'
   AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonth')) = 'ARRAY'
   AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bymonthday')) = 'ARRAY'
   AND JSON_CONTAINS_PATH(`rrule`, 'one', '$.until');

-- A 3a és a 3b egy tranzakció, mint a migrációban.
START TRANSACTION;

-- 3a) A hónap n. napjára szóló szabály második, harmadik… hét-napja külön misébe kerül,
--     minden más mezője az eredetié.
INSERT INTO `cal_masses`
  (`church_id`, `external_calendar_id`, `period_id`, `title`, `types`, `rite`, `start_date`,
   `duration`, `rrule`, `experiod`, `manual_experiod`, `exdate`, `lang`, `comment`,
   `location_lat`, `location_lon`, `location_name`, `created_at`, `updated_at`)
SELECT m.`church_id`, m.`external_calendar_id`, m.`period_id`, m.`title`, m.`types`, m.`rite`,
       m.`start_date`, m.`duration`, JSON_SET(m.`rrule`, '$.byweekday', JSON_ARRAY(d.`nap`)),
       m.`experiod`, m.`manual_experiod`, m.`exdate`, m.`lang`, m.`comment`,
       m.`location_lat`, m.`location_lon`, m.`location_name`, CURDATE(), CURDATE()
  FROM `cal_masses` m
  JOIN (
    SELECT DISTINCT h.`id`, j.`nap`
      FROM `cal_masses` h
      JOIN JSON_TABLE(h.`rrule`, '$.byweekday[*]' COLUMNS (`nap` VARCHAR(8) PATH '$')) AS j
     WHERE h.`external_calendar_id` IS NULL
       AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(h.`rrule`, '$.freq'))) = 'monthly'
       AND JSON_TYPE(JSON_EXTRACT(h.`rrule`, '$.bysetpos')) IN ('INTEGER', 'DOUBLE', 'STRING')
       AND j.`nap` <> JSON_UNQUOTE(JSON_EXTRACT(h.`rrule`, '$.byweekday[0]'))
  ) d ON d.`id` = m.`id`
 ORDER BY m.`id`, d.`nap`;

-- 3b) Az eredeti misében csak az első hét-nap marad.
UPDATE `cal_masses`
   SET `rrule` = JSON_SET(`rrule`, '$.byweekday',
                          JSON_ARRAY(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.byweekday[0]')))),
       `updated_at` = CURDATE()
 WHERE `external_calendar_id` IS NULL
   AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(`rrule`, '$.freq'))) = 'monthly'
   AND JSON_TYPE(JSON_EXTRACT(`rrule`, '$.bysetpos')) IN ('INTEGER', 'DOUBLE', 'STRING')
   AND JSON_LENGTH(JSON_EXTRACT(`rrule`, '$.byweekday')) > 1;

COMMIT;
