-- Miseidőpontok táblája: a misekeresés Elasticsearch nélkül (MASS_SEARCH=sql).
--
-- cal_mass_dates: minden mise minden időpontja egy sor (tavaly, idén, jövőre). Kiszámolt
-- adat, a cal_masses-ból bármikor újraírható (MassDateTable::refreshAll()).
-- cal_mass_dates_stale: templomok, amelyeknek a sorai frissítésre várnak
-- (MassDateTable::refreshStale()).
--
-- Csak hozzáad, meglévő adathoz nem nyúl. Újra futtatható. Amíg a MASS_SEARCH nem `sql`, semmi
-- nem olvassa és nem írja a táblákat. Átállás: docs/deploy-lepesek.md.
--
-- FUTTATÁS:
--   docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/mise-idopontok.sql

CREATE TABLE IF NOT EXISTS `cal_mass_dates` (
  `church_id` int(11) NOT NULL,
  `mass_id` int(11) NOT NULL,
  `start_utc` datetime NOT NULL,
  `duration` int(11) NOT NULL DEFAULT 0 COMMENT 'perc',
  PRIMARY KEY (`church_id`,`start_utc`,`mass_id`),
  KEY `start_church` (`start_utc`,`church_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cal_mass_dates_stale` (
  `church_id` int(11) NOT NULL,
  `marked_at` datetime NOT NULL,
  PRIMARY KEY (`church_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
