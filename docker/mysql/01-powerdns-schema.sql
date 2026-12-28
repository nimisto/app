-- The PowerDNS database (schema of the MySQL backend, 4.8 and later) and the empty panel
-- database, whose schema the migrations create. Runs once, on an empty data volume.

CREATE DATABASE IF NOT EXISTS `powerdns` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE `powerdns`;

-- Standard PowerDNS Authoritative MySQL schema (4.8+)

CREATE TABLE IF NOT EXISTS `domains` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(255) NOT NULL,
  `master` VARCHAR(128) DEFAULT NULL,
  `last_check` INT DEFAULT NULL,
  `type` VARCHAR(8) NOT NULL DEFAULT 'MASTER',
  `notified_serial` INT UNSIGNED DEFAULT NULL,
  `account` VARCHAR(40) DEFAULT NULL,
  `options` TEXT DEFAULT NULL,
  `catalog` VARCHAR(255) DEFAULT NULL,
  UNIQUE KEY `name_index` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `records` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `domain_id` INT DEFAULT NULL,
  `name` VARCHAR(255) DEFAULT NULL,
  `type` VARCHAR(10) DEFAULT NULL,
  `content` TEXT DEFAULT NULL,
  `ttl` INT DEFAULT NULL,
  `prio` INT DEFAULT NULL,
  `disabled` TINYINT(1) DEFAULT 0,
  `ordername` VARCHAR(255) DEFAULT NULL,
  `auth` TINYINT(1) DEFAULT 1,
  KEY `domain_id` (`domain_id`),
  KEY `nametype_index` (`name`, `type`),
  KEY `rec_name_index` (`name`),
  KEY `orderindex` (`ordername`),
  CONSTRAINT `records_ibfk_1` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `supermasters` (
  `ip` VARCHAR(64) NOT NULL,
  `nameserver` VARCHAR(255) NOT NULL,
  `account` VARCHAR(40) CHARACTER SET utf8mb4 NOT NULL,
  PRIMARY KEY (`ip`, `nameserver`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `comments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `domain_id` INT NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `type` VARCHAR(10) NOT NULL,
  `modified_at` INT NOT NULL,
  `account` VARCHAR(40) CHARACTER SET utf8mb4 DEFAULT NULL,
  `comment` TEXT NOT NULL,
  KEY `comments_domain_id_idx` (`domain_id`),
  KEY `comments_name_type_idx` (`name`, `type`),
  KEY `comments_order_idx` (`domain_id`, `modified_at`),
  CONSTRAINT `comments_ibfk_1` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `domainmetadata` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `domain_id` INT NOT NULL,
  `kind` VARCHAR(32) DEFAULT NULL,
  `content` TEXT DEFAULT NULL,
  KEY `domainmetadata_idx` (`domain_id`, `kind`),
  CONSTRAINT `domainmetadata_ibfk_1` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cryptokeys` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `domain_id` INT NOT NULL,
  `flags` INT NOT NULL DEFAULT 0,
  `active` TINYINT(1) DEFAULT NULL,
  `published` TINYINT(1) DEFAULT 1,
  `content` TEXT DEFAULT NULL,
  KEY `domainidindex` (`domain_id`),
  CONSTRAINT `cryptokeys_ibfk_1` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tsigkeys` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(255) DEFAULT NULL,
  `algorithm` VARCHAR(50) DEFAULT NULL,
  `secret` VARCHAR(255) DEFAULT NULL,
  UNIQUE KEY `namealgoindex` (`name`, `algorithm`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE DATABASE IF NOT EXISTS `nimisto_panel` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

