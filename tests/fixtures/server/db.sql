DROP TABLE IF EXISTS `pages`;
CREATE TABLE `pages` (`uid` int(11) NOT NULL);
INSERT INTO `pages` VALUES (1);
DROP TABLE IF EXISTS `fe_users`;
CREATE TABLE `fe_users` (
  `uid` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(255) NOT NULL DEFAULT '',
  `password` varchar(100) NOT NULL DEFAULT '',
  `email` varchar(255) NOT NULL DEFAULT '',
  `last_name` varchar(50) NOT NULL DEFAULT '',
  `mfa` mediumblob DEFAULT NULL,
  PRIMARY KEY (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `fe_users` VALUES (7,'erika','$argon2i$secret','erika.mustermann@example.org','Mustermann',NULL),(9,'max','$argon2i$secret2','max@example.org','O\'Brien, (Max)','{\"totp\":1}');
