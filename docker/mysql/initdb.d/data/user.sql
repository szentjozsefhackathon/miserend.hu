/*M!999999\- enable the sandbox mode */ 
-- MariaDB dump 10.19-11.8.5-MariaDB, for debian-linux-gnu (x86_64)
--
-- Host: 127.0.0.1    Database: miserend
-- ------------------------------------------------------
-- Server version	12.1.2-MariaDB-ubu2404

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;

--
-- Dumping data for table `user`
--

LOCK TABLES `user` WRITE;
/*!40000 ALTER TABLE `user` DISABLE KEYS */;
set autocommit=0;
INSERT INTO `user` (`uid`, `login`, `jelszo`, `jogok`, `regdatum`, `lastlogin`, `lastactive`, `email`, `notifications`, `becenev`, `nev`, `volunteer`) VALUES
(2,'admin','$2b$10$O0oNL8l2UtTpcj2gOphdK.oXPZzltYF/lXiVzdkW4ozXq8yg6UfH6','miserend-user','2026-01-10 21:33:28','0000-00-00 00:00:00',NULL,'admin@nomail.dev',1,'Admin','Administrator',0),
(3,'esztergom','$2b$10$O0oNL8l2UtTpcj2gOphdK.oXPZzltYF/lXiVzdkW4ozXq8yg6UfH6','','2026-01-10 21:33:28','0000-00-00 00:00:00',NULL,'ehmfelelos@nomail.dev',1,'Esztergom','Egyházmegyei felelős',0),
(4,'templomgondnok','$2b$10$O0oNL8l2UtTpcj2gOphdK.oXPZzltYF/lXiVzdkW4ozXq8yg6UfH6','','2026-01-10 21:33:28','0000-00-00 00:00:00',NULL,'templomgondnok@nomail.dev',1,'Gondnok','Templom gondnok',0);
/*!40000 ALTER TABLE `user` ENABLE KEYS */;
UNLOCK TABLES;
commit;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

-- Dump completed on 2026-01-10 21:37:10
