-- A templomkereső szótáblái (NAME_SEARCH=sql).
--
-- A `docker/mysql/migrations/nevkereso-tablak.sql` másolata a friss fejlesztői
-- adatbázisnak. A magyarázat a migráció fejlécében. A táblák itt üresek, feltölteni a
-- `NameIndex::refreshAll()` tudja.

USE `miserend`;

CREATE TABLE IF NOT EXISTS `search_words` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `word` varchar(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `length` tinyint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `word` (`word`),
  KEY `length` (`length`, `word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `search_word_churches` (
  `word_id` int unsigned NOT NULL,
  `church_id` int NOT NULL,
  `field` tinyint unsigned NOT NULL,
  PRIMARY KEY (`word_id`, `church_id`, `field`),
  KEY `church_id` (`church_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `boundaries`
  ADD KEY IF NOT EXISTS `name` (`name`),
  ADD KEY IF NOT EXISTS `alt_name` (`alt_name`);
