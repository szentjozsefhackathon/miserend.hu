-- #957: az 53. hét páratlan.
--
-- A 2026-os ISO-évnek 53 hete van: az 53. hét 2026. dec. 28. – 2027. jan. 3. A szerkesztő
-- eddig 1…51-et írt a páratlan, 2…52-t a páros hetekre, így ezen a héten se páros, se
-- páratlan heti alkalom nem volt. A javított szerkesztő az 53-at a páratlan listába teszi;
-- ez a migráció a már mentett páratlan listák végére fűzi. 52 hetes évben az 53 nem talál
-- semmire.
--
-- Csak a pontosan régi páratlan listát (1,3,…,51) fogja meg, a JSON tagolásától
-- függetlenül. Idempotens: a frissített lista már nem egyezik a régivel.
--
-- Az `updated_at`-et mai napra állítja. Enélkül az ES `mass_index` nem frissülne: az
-- `updateMasses()` csak akkor épít újra, ha a misék vagy az időszakok az utolsó
-- indexépítés napján vagy azóta változtak (`shouldFullReindex()`). A dátum a frissítést
-- jelöli, mást nem: a templom „frissítve" dátuma a `templomok.frissites`.
--
-- A függő javaslatokban (`cal_suggestions.changes`) is: elfogadáskor különben a régi
-- lista íródna vissza a misére.
--
-- FUTTATÁS (éles, a deploy után rögtön, napközben). A `-p` jelszókérés csővel a fájl első
-- sorát olvasná be jelszónak, ezért a konténer saját változójával:
--   docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/957-53-het.sql
-- Utána az ES- és az sqlite-frissítés, majd dec. 28. előtt az újraellenőrzés:
-- docs/deploy-lepesek.md, 957-es szakasz.

SET @regi_paratlan = _utf8mb4'[1,3,5,7,9,11,13,15,17,19,21,23,25,27,29,31,33,35,37,39,41,43,45,47,49,51]' COLLATE utf8mb4_bin;

START TRANSACTION;

UPDATE `cal_masses`
   SET `rrule` = JSON_ARRAY_APPEND(`rrule`, '$.byweekno', 53),
       `updated_at` = CURDATE()
 WHERE REPLACE(JSON_EXTRACT(`rrule`, '$.byweekno'), ' ', '') = @regi_paratlan;

UPDATE `cal_suggestions` s
  JOIN `cal_suggestion_packages` p ON p.`id` = s.`package_id`
   SET s.`changes` = JSON_ARRAY_APPEND(s.`changes`, '$.rrule.byweekno', 53)
 WHERE p.`state` = 'PENDING'
   AND REPLACE(JSON_EXTRACT(s.`changes`, '$.rrule.byweekno'), ' ', '') = @regi_paratlan;

COMMIT;

-- Ellenőrzés: 0-t kell adnia.
SELECT COUNT(*) AS maradt_regi_paratlan
  FROM `cal_masses`
 WHERE REPLACE(JSON_EXTRACT(`rrule`, '$.byweekno'), ' ', '') = @regi_paratlan;
