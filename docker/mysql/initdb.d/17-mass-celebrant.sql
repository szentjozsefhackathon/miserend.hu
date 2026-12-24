-- #921: ki tartja a misét — a celebráns (vagy az alkalom vezetőjének) neve.
--
-- Az éles migrációt lásd: docker/mysql/migrations/921-mise-celebrans.sql
--
-- Opcionális szabad szöveg, legfeljebb 100 karakter. NULL = nincs megadva, tehát a
-- meglévő misék érintetlenek maradnak.
--
-- Személyes adat. Csak a templom szerkesztője tölti ki, az érintett hozzájárulásával
-- (a mező alatti figyelmeztetés és az adatkezelési tájékoztató mondja ki), és a név csak
-- a templom saját naptárában látszik. A misekeresőbe, a mobil API-ba és az exportokba
-- (sqlite, iCal, Horarios de Misa, nyomtatvány) nem kerül: a modell `$hidden`-je őrzi.

USE `miserend`;

ALTER TABLE `cal_masses`
  ADD COLUMN IF NOT EXISTS `celebrant` VARCHAR(100) DEFAULT NULL AFTER `location_name`;
