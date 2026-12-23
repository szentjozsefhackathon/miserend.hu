-- Miseidőpontok táblája. A magyarázat: docker/mysql/migrations/mise-idopontok.sql
-- Üresen jön létre, a sorokat a MassDateTable::refreshAll() írja bele.

USE `miserend`;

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
