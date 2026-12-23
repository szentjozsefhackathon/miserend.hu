-- „Jók az időpontok" és „Nem jók": templomonként az utolsó ilyen látogatói jelzés napja.
--
-- A látogatóról semmit sem tárolunk. A templom adatait (`frissites`) nem érinti.
--
-- Csak hozzáad, újrafuttatható. Amíg a tábla hiányzik, a templomoldalon nincs gomb.
--
-- FUTTATÁS:
--   docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/latogatoi-megerosites.sql

CREATE TABLE IF NOT EXISTS `visitor_confirmations` (
  `church_id` int(11) NOT NULL,
  `good_on` date DEFAULT NULL,
  `wrong_on` date DEFAULT NULL,
  PRIMARY KEY (`church_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
