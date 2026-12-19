-- #921: ki tartja a misét — a celebráns neve — ÉLES migráció.
--
-- !!! A KÓD ELŐTT futtasd. Enélkül a naptár mentése elszáll („Unknown column
--     'celebrant'"), amint egy szerkesztő kitölti az új mezőt.
--
-- Futtatás:
--    docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--      < docker/mysql/migrations/921-mise-celebrans.sql
--
-- Csak hozzáad: egy új, NULL-ozható oszlop. Meglévő sorhoz nem nyúl, újrafuttatható.

USE `miserend`;

ALTER TABLE `cal_masses`
  ADD COLUMN IF NOT EXISTS `celebrant` VARCHAR(100) DEFAULT NULL AFTER `location_name`;
