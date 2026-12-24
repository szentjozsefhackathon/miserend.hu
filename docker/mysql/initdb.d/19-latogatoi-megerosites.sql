-- Látogatói megerősítések. A magyarázat: docker/mysql/migrations/latogatoi-megerosites.sql

USE `miserend`;

CREATE TABLE IF NOT EXISTS `visitor_confirmations` (
  `church_id` int(11) NOT NULL,
  `good_on` date DEFAULT NULL,
  `wrong_on` date DEFAULT NULL,
  PRIMARY KEY (`church_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
