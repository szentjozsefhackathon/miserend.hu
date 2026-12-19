-- #285: gyóntatás kézi kapcsolása a mobilappból — ÉLES migráció.
--
-- Futtatás, a KÓD ELŐTT (a templomoldal gyóntatás-szakaszai az `until`-t is lekérdezik,
-- nélküle elszállnak):
--    docker exec -i miserend-prod-mysql-1 mariadb -uuser -p"$MYSQL_PASSWORD" miserend \
--      < docker/mysql/migrations/285-gyontatas-kezi-kapcsolas.sql
--
-- Csak hozzáad, mindhárom oszlop NULL-ozható. A meglévő (érzékelős) sorok NULL-t kapnak,
-- és pontosan úgy viselkednek, mint eddig.

USE `miserend`;

/*
 * `until`     — meddig él a kézi ON. Az érzékelő 10 percenként újra jelez, ezért nála a
 *               tolerancia (Church::CONFESSION_TOLERANCE) dönt; a telefon nem jelez újra,
 *               ott a sor saját vége számít. Érzékelőnél NULL.
 *               DATETIME, nem TIMESTAMP: a PHP budapesti faliórát ír bele, és a DATETIME-ot
 *               a munkamenet-zóna (#890) nem konvertálja.
 * `user_id`   — ki kapcsolta. Ez jelöli a kézi forrást is: érzékelőnél NULL.
 * `confessor` — a gyóntató pap neve. Nem nyilvános: napló, nem tartalom.
 */
ALTER TABLE `confessions`
  ADD COLUMN IF NOT EXISTS `until` DATETIME NULL DEFAULT NULL AFTER `status`,
  ADD COLUMN IF NOT EXISTS `user_id` INT(11) NULL DEFAULT NULL AFTER `until`,
  ADD COLUMN IF NOT EXISTS `confessor` VARCHAR(100) NULL DEFAULT NULL AFTER `user_id`;
