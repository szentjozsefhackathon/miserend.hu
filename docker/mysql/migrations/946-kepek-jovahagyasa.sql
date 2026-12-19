-- #946: a feltöltött képek jóváhagyása — ÉLES migráció.
--
--
-- !!! ELŐTTE MENTÉS, a checkouton kívülre (ami benne marad, az image-be kerül):
--    docker exec miserend-prod-mysql-1 sh -c 'mariadb-dump -uroot -p"$MYSQL_ROOT_PASSWORD" miserend photos' \
--      | gzip > ~/backup-PRE-946-photos.sql.gz
--
-- Futtatás — a KÓD TELEPÍTÉSE ELŐTT (az új kód olvassa a `status` oszlopot):
--    docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--      < docker/mysql/migrations/946-kepek-jovahagyasa.sql
--
-- Csak hozzáad, újrafuttatható, az alkalmazás futhat közben (a régi kód az új oszlopokat
-- nem olvassa). A meglévő képek jóváhagyottak lesznek.
--
-- Visszaállás a régi kódra: az új feltöltések ne legyenek függők (a régi kód nem tölti ki
-- a `status`-t), és az új kód előtt ezt a fájlt újra kell futtatni — l. docs/deploy-lepesek.md:
--    ALTER TABLE `photos` ALTER COLUMN `status` SET DEFAULT 'approved';

USE `miserend`;

/*
 * Az oszlop NULL-ozható, de nyilvános CSAK az 'approved': a NULL is rejtett marad.
 *
 * Két lépésben: a hozzáadáskor az alapérték 'approved', így a meglévő sorok azt kapják;
 * utána 'pending' lesz. Az a beszúrás, amelyik az oszlopot elfelejti, így rejtett képet
 * ad, nem nyilvánosat.
 *
 * A `reviewed_at` DATETIME, nem TIMESTAMP: a PHP budapesti faliórát ír bele, és a DATETIME
 * ezt a munkamenet időzónájától függetlenül változatlanul adja vissza (l. #890).
 */
ALTER TABLE `photos`
  ADD COLUMN IF NOT EXISTS `status` ENUM('pending','approved') NULL DEFAULT 'approved' AFTER `flag`,
  ADD COLUMN IF NOT EXISTS `uploaded_by_user_id` int(11) NULL DEFAULT NULL AFTER `status`,
  ADD COLUMN IF NOT EXISTS `reviewed_by_user_id` int(11) NULL DEFAULT NULL AFTER `uploaded_by_user_id`,
  ADD COLUMN IF NOT EXISTS `reviewed_at` datetime NULL DEFAULT NULL AFTER `reviewed_by_user_id`,
  ADD INDEX IF NOT EXISTS `status_church` (`status`, `church_id`);

ALTER TABLE `photos` ALTER COLUMN `status` SET DEFAULT 'pending';
