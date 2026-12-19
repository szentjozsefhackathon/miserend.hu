-- #946: a feltöltött képek jóváhagyása.
--
-- Az éles migrációt lásd: docker/mysql/migrations/946-kepek-jovahagyasa.sql
--
-- A 02-schema.sql `photos` táblájához szándékosan nem nyúlok: a 05-data.sh seedje
-- pozíciós `INSERT INTO photos VALUES`-t használ, és oszlopszám-eltérésnél elhasalna.
-- Mivel ez a fájl a seed UTÁN fut, a betöltött képek jóváhagyottak lesznek.

USE `miserend`;

ALTER TABLE `photos`
  ADD COLUMN IF NOT EXISTS `status` ENUM('pending','approved') NULL DEFAULT 'approved' AFTER `flag`,
  ADD COLUMN IF NOT EXISTS `uploaded_by_user_id` int(11) NULL DEFAULT NULL AFTER `status`,
  ADD COLUMN IF NOT EXISTS `reviewed_by_user_id` int(11) NULL DEFAULT NULL AFTER `uploaded_by_user_id`,
  ADD COLUMN IF NOT EXISTS `reviewed_at` datetime NULL DEFAULT NULL AFTER `reviewed_by_user_id`,
  ADD INDEX IF NOT EXISTS `status_church` (`status`, `church_id`);

ALTER TABLE `photos` ALTER COLUMN `status` SET DEFAULT 'pending';
