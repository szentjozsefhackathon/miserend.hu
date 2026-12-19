-- #ISSUE: az egyszeri alkalomnak nincs időszaka, se kizárása.
--
-- A szerkesztő egyszeri alkalomra nem küld időszakot és kizárást, a mentés pedig csak a
-- beküldött mezőket írta felül. Az ismétlődőből egyszerire átírt mise így megtartotta a
-- régi `period_id`-t és `experiod`-ot: a naptár és a szerver az időszak-példányok első
-- napjára tette, a saját napján sehol nem jelent meg. A javítás óta a mentés nullázza
-- ezeket (`CalMass::withoutPeriodIfOneOff()`); ez a fájl a már elrontott sorokat teszi
-- rendbe.
--
-- Egyszeri alkalom az, amit a `CalMass::isOneOffRule()` annak lát: nincs szabály (NULL,
-- JSON null, üres), vagy napi szabály `count: 1`-gyel. Az évente egyszeri (`yearly`,
-- `count: 1`) nem az, ahhoz nem nyúl. A dátumhoz és a szabályhoz sem nyúl: a mise napja
-- a `start_date` / `dtstart`, az időszak eleje nem.
--
-- Az 1. lista a javítandó sorok előnézete. Ahol az `idoszak_elejen` 1, ott a mise napja
-- egy időszak-példány első napja: ott a régi szerkesztő újramentése odatolhatta, az
-- eredeti nap az adatból nem derül ki. Ezeket érdemes kézzel megnézni.
--
-- Az `updated_at` a mai budapesti nap lesz, így a következő `updateMasses` teljes
-- újraindexelést indít (l. 958-ejfeli-mise.sql). Többször futtatható: második futásra
-- nincs mit átírnia.
--
-- FUTTATÁS (a kódtól független, akár a deploy előtt is):
--   docker exec -i <mysql-konténer> sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/ISSUE-egyszeri-alkalom-idoszak.sql

-- 1) Előnézet: ezeket a sorokat írja át a 2. lépés.
SELECT m.`id`, m.`church_id`, m.`period_id`, m.`start_date`, m.`experiod`, m.`manual_experiod`,
       EXISTS (SELECT 1 FROM `cal_generated_periods` g
               WHERE g.`period_id` = m.`period_id` AND g.`start_date` = LEFT(m.`start_date`, 10)) AS idoszak_elejen
FROM `cal_masses` m
WHERE (m.`period_id` IS NOT NULL OR m.`experiod` IS NOT NULL OR m.`manual_experiod` IS NOT NULL)
  AND (m.`rrule` IS NULL
       OR JSON_TYPE(m.`rrule`) NOT IN ('OBJECT', 'ARRAY')
       OR JSON_LENGTH(m.`rrule`) = 0
       OR (JSON_VALUE(m.`rrule`, '$.freq') = 'daily' AND JSON_VALUE(m.`rrule`, '$.count') = 1))
ORDER BY m.`id`;

-- 2) Az időszak és a kizárások nullázása.
UPDATE `cal_masses`
SET `period_id` = NULL,
    `experiod` = NULL,
    `manual_experiod` = NULL,
    `updated_at` = COALESCE(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'Europe/Budapest')), CURDATE())
WHERE (`period_id` IS NOT NULL OR `experiod` IS NOT NULL OR `manual_experiod` IS NOT NULL)
  AND (`rrule` IS NULL
       OR JSON_TYPE(`rrule`) NOT IN ('OBJECT', 'ARRAY')
       OR JSON_LENGTH(`rrule`) = 0
       OR (JSON_VALUE(`rrule`, '$.freq') = 'daily' AND JSON_VALUE(`rrule`, '$.count') = 1));
