CREATE TABLE IF NOT EXISTS `{{prefix}}miniapp_login_credential` (
  `user_id` int(10) unsigned NOT NULL,
  `account` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `password_hash` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uk_miniapp_login_account` (`account`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
