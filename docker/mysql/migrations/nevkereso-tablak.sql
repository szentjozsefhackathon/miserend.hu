-- A templomkereső szavai az adatbázisban (NAME_SEARCH=sql).
--
-- `search_words`: minden szó egyszer, ékezet nélkül, kisbetűvel. A `length` a hossza: az
-- elütött szónál csak a közel ugyanilyen hosszúakat nézzük át.
-- `search_word_churches`: melyik templomnál szerepel a szó, és hol. A `field` értékei a
-- `NameIndex` állandói: 1 település, 2 név, 3 más név, 4 utca.
--
-- `boundaries`: két index a nevekre, mert minden beírt szöveget a területek között is
-- megkeresünk.
--
-- A táblákat a `NameIndex` tölti a templomok adataiból, bármikor újraépíthetők. Meglévő
-- adatot nem módosít, újrafuttatható. Amíg a NAME_SEARCH és a
-- MASS_SEARCH is `elastic`, semmi nem olvassa és nem írja őket. Átállás: docs/deploy-lepesek.md.
--
-- FUTTATÁS:
--   docker exec -i miserend-prod-mysql-1 sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" miserend' \
--     < docker/mysql/migrations/nevkereso-tablak.sql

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
