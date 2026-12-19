-- #285: gyóntatás kézi kapcsolása a mobilappból — ÉLES migráció.
--
-- Futtatás, legkésőbb a mobilapp bekötése előtt:
--    docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--      < docker/mysql/migrations/285-gyontatas-kezi-kapcsolas.sql
--
-- Csak hozzáad, mindhárom oszlop NULL-ozható. A meglévő (érzékelős) sorok NULL-t kapnak,
-- és pontosan úgy viselkednek, mint eddig. Bármikor futhat: a régi kód nem látja az új
-- oszlopokat. Ha a kód megy ki előbb, csak az új végpont (POST /api/v4/confession) ad
-- hibát; a templomoldal, a naptár és az API az érzékelős sorokat ugyanúgy olvassa.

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
