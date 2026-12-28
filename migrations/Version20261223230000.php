<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The baseline: the whole schema of the panel database and the default user
 * group. Later changes are migrations of their own.
 */
final class Version20261223230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the panel schema and the default user group';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE `dns_blacklist` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `domain_pattern` varchar(255) NOT NULL,
              `reason` varchar(255) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_dns_blacklist_pattern` (`domain_pattern`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `login_attempts` (
              `id` int NOT NULL AUTO_INCREMENT,
              `email` varchar(255) NOT NULL,
              `ip_address` varchar(45) NOT NULL,
              `user_agent` varchar(512) DEFAULT NULL,
              `success` tinyint(1) NOT NULL DEFAULT '0',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_login_attempts_email` (`email`),
              KEY `idx_login_attempts_ip` (`ip_address`),
              KEY `idx_login_attempts_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `ns_groups` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `slug` varchar(50) NOT NULL,
              `name` varchar(255) NOT NULL,
              `description` text,
              `admin_email` varchar(255) DEFAULT NULL,
              `master_server_ip` varchar(45) DEFAULT NULL,
              `master_server_ipv6` varchar(45) DEFAULT NULL,
              `default_ttl` int unsigned NOT NULL DEFAULT '3600',
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              `sort_order` int NOT NULL DEFAULT '0',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_ns_groups_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `ns_servers` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `name` varchar(255) NOT NULL,
              `hostname` varchar(255) NOT NULL,
              `ip_address` varchar(45) NOT NULL,
              `ipv6_address` varchar(45) DEFAULT NULL,
              `api_url` varchar(512) NOT NULL,
              `api_key` varchar(255) NOT NULL,
              `location` varchar(100) DEFAULT NULL,
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              `is_master` tinyint(1) NOT NULL DEFAULT '0',
              `sort_order` int NOT NULL DEFAULT '0',
              `health_status` enum('unknown','ok','error') NOT NULL DEFAULT 'unknown',
              `health_checked_at` timestamp NULL DEFAULT NULL,
              `health_error` varchar(500) DEFAULT NULL,
              `health_consecutive_failures` int unsigned NOT NULL DEFAULT '0',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_ns_servers_hostname` (`hostname`),
              KEY `idx_ns_servers_sort` (`sort_order`,`hostname`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `password_resets` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `email` varchar(255) NOT NULL,
              `token` varchar(255) NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_password_resets_email` (`email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `sessions` (
              `id` varchar(128) NOT NULL,
              `payload` blob NOT NULL,
              `last_activity` int unsigned NOT NULL,
              `lifetime` int NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_sessions_last_activity` (`last_activity`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `settings` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `key` varchar(100) NOT NULL,
              `value` text NOT NULL,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_settings_key` (`key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `user_groups` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `slug` varchar(50) NOT NULL,
              `name` varchar(100) NOT NULL,
              `description` text,
              `default_language` varchar(5) NOT NULL DEFAULT 'en',
              `max_domains` int unsigned DEFAULT NULL,
              `max_records` int unsigned DEFAULT NULL,
              `api_rate_limit` int unsigned DEFAULT NULL,
              `features` json DEFAULT NULL,
              `is_default` tinyint(1) NOT NULL DEFAULT '0',
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              `sort_order` int NOT NULL DEFAULT '0',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `slug` (`slug`),
              KEY `idx_user_groups_slug` (`slug`),
              KEY `idx_user_groups_is_default` (`is_default`),
              KEY `idx_user_groups_is_active` (`is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `users` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `uuid` char(36) NOT NULL,
              `email` varchar(255) NOT NULL,
              `soa_admin_email` varchar(255) DEFAULT NULL,
              `password` varchar(255) NOT NULL,
              `name` varchar(255) NOT NULL,
              `role` enum('admin','user') NOT NULL DEFAULT 'user',
              `status` enum('pending','trial','active','suspended','cancelled','deleted') NOT NULL DEFAULT 'pending',
              `language` varchar(5) NOT NULL DEFAULT 'en',
              `timezone` varchar(50) NOT NULL DEFAULT 'UTC',
              `country` char(2) DEFAULT NULL,
              `user_group_id` bigint unsigned DEFAULT NULL,
              `two_factor_enabled` tinyint(1) NOT NULL DEFAULT '0',
              `two_factor_secret` varchar(255) DEFAULT NULL,
              `two_factor_last_used_step` bigint unsigned DEFAULT NULL,
              `compat_access_enabled` tinyint(1) NOT NULL DEFAULT '0',
              `compat_allowed_ip` varchar(45) DEFAULT NULL,
              `compat_username` varchar(64) DEFAULT NULL,
              `compat_secret_hash` varchar(64) DEFAULT NULL,
              `compat_secret_prefix` varchar(16) DEFAULT NULL,
              `email_verified_at` timestamp NULL DEFAULT NULL,
              `last_login_at` timestamp NULL DEFAULT NULL,
              `last_login_ip` varchar(45) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              `deleted_at` timestamp NULL DEFAULT NULL,
              `suspension_reason` text,
              `suspended_at` timestamp NULL DEFAULT NULL,
              `original_email` varchar(180) DEFAULT NULL,
              `email_verification_token` varchar(255) DEFAULT NULL,
              `email_verification_sent_at` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_users_uuid` (`uuid`),
              UNIQUE KEY `uq_users_email` (`email`),
              UNIQUE KEY `uniq_users_compat_username` (`compat_username`),
              KEY `idx_users_user_group_id` (`user_group_id`),
              CONSTRAINT `users_ibfk_1` FOREIGN KEY (`user_group_id`) REFERENCES `user_groups` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `webhooks` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned NOT NULL,
              `url` varchar(2048) NOT NULL,
              `secret_encrypted` varchar(512) NOT NULL,
              `secret_prefix` varchar(8) NOT NULL,
              `events` json NOT NULL,
              `description` varchar(255) DEFAULT NULL,
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              `last_triggered_at` timestamp NULL DEFAULT NULL,
              `failure_count` int unsigned NOT NULL DEFAULT '0',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_webhooks_user` (`user_id`),
              KEY `idx_webhooks_active` (`is_active`),
              CONSTRAINT `fk_webhooks_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `api_keys` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned NOT NULL,
              `name` varchar(255) NOT NULL,
              `key_hash` varchar(255) NOT NULL,
              `key_prefix` varchar(8) NOT NULL,
              `permissions` json NOT NULL,
              `last_used_at` timestamp NULL DEFAULT NULL,
              `expires_at` timestamp NULL DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_api_keys_key_hash` (`key_hash`),
              KEY `idx_api_keys_user_id` (`user_id`),
              CONSTRAINT `fk_api_keys_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `api_request_logs` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned DEFAULT NULL,
              `api_key_id` bigint unsigned DEFAULT NULL,
              `method` varchar(10) NOT NULL,
              `path` varchar(2048) NOT NULL,
              `query_string` varchar(2048) DEFAULT NULL,
              `request_body` json DEFAULT NULL,
              `status_code` smallint unsigned NOT NULL,
              `response_size` int unsigned DEFAULT NULL,
              `ip_address` varchar(45) NOT NULL,
              `user_agent` varchar(512) DEFAULT NULL,
              `duration_ms` int unsigned DEFAULT NULL,
              `firewall` varchar(20) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_api_logs_user_created` (`user_id`,`created_at`),
              KEY `idx_api_logs_key_created` (`api_key_id`,`created_at`),
              KEY `idx_api_logs_path_created` (`path`(191),`created_at`),
              KEY `idx_api_logs_status_created` (`status_code`,`created_at`),
              KEY `idx_api_logs_created` (`created_at`),
              CONSTRAINT `fk_api_logs_api_key` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE SET NULL,
              CONSTRAINT `fk_api_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `audit_log` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned DEFAULT NULL,
              `action` varchar(100) NOT NULL,
              `entity_type` varchar(50) NOT NULL,
              `entity_id` varchar(255) DEFAULT NULL,
              `details` json DEFAULT NULL,
              `ip_address` varchar(45) NOT NULL,
              `user_agent` varchar(512) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_audit_log_user_created` (`user_id`,`created_at`),
              KEY `idx_audit_log_action_created` (`action`,`created_at`),
              KEY `idx_audit_log_entity` (`entity_type`,`entity_id`),
              CONSTRAINT `fk_audit_log_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `notifications` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned NOT NULL,
              `type` varchar(50) NOT NULL,
              `title` varchar(255) NOT NULL,
              `message` text NOT NULL,
              `read_at` timestamp NULL DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_notifications_user_id` (`user_id`),
              KEY `idx_notifications_user_read` (`user_id`,`read_at`),
              CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `ns_group_servers` (
              `ns_group_id` bigint unsigned NOT NULL,
              `ns_server_id` bigint unsigned NOT NULL,
              PRIMARY KEY (`ns_group_id`,`ns_server_id`),
              KEY `idx_ns_group_servers_server` (`ns_server_id`),
              CONSTRAINT `fk_ns_group_servers_group` FOREIGN KEY (`ns_group_id`) REFERENCES `ns_groups` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_ns_group_servers_server` FOREIGN KEY (`ns_server_id`) REFERENCES `ns_servers` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `ns_group_user_groups` (
              `ns_group_id` bigint unsigned NOT NULL,
              `user_group_id` bigint unsigned NOT NULL,
              PRIMARY KEY (`ns_group_id`,`user_group_id`),
              KEY `idx_ns_group_user_groups_ns_group` (`ns_group_id`),
              KEY `idx_ns_group_user_groups_user_group` (`user_group_id`),
              CONSTRAINT `fk_ns_group_user_groups_ns_group` FOREIGN KEY (`ns_group_id`) REFERENCES `ns_groups` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_ns_group_user_groups_user_group` FOREIGN KEY (`user_group_id`) REFERENCES `user_groups` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `two_factor_recovery_codes` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned NOT NULL,
              `code_hash` varchar(255) NOT NULL,
              `used_at` timestamp NULL DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_recovery_user` (`user_id`),
              CONSTRAINT `fk_recovery_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `user_domains` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned NOT NULL,
              `domain_name` varchar(255) NOT NULL,
              `pdns_domain_id` bigint unsigned DEFAULT NULL,
              `ns_group_id` bigint unsigned NOT NULL,
              `type` enum('master','slave') NOT NULL DEFAULT 'master',
              `master_ip` varchar(45) DEFAULT NULL,
              `dnssec_enabled` tinyint(1) NOT NULL DEFAULT '0',
              `status` enum('active','suspended','pending_delete') NOT NULL DEFAULT 'active',
              `sync_status` enum('pending','syncing','synced','failed') NOT NULL DEFAULT 'pending',
              `sync_error` text,
              `synced_at` timestamp NULL DEFAULT NULL,
              `status_changed_at` timestamp NULL DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_user_domains_user_domain` (`user_id`,`domain_name`),
              KEY `idx_user_domains_domain_name` (`domain_name`),
              KEY `idx_user_domains_user_id` (`user_id`),
              KEY `fk_user_domains_ns_group` (`ns_group_id`),
              KEY `idx_user_domains_status` (`status`,`status_changed_at`),
              CONSTRAINT `fk_user_domains_ns_group` FOREIGN KEY (`ns_group_id`) REFERENCES `ns_groups` (`id`),
              CONSTRAINT `fk_user_domains_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `user_ns_aliases` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_id` bigint unsigned NOT NULL,
              `ns_server_id` bigint unsigned NOT NULL,
              `alias_hostname` varchar(255) NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_user_ns_aliases_user_server` (`user_id`,`ns_server_id`),
              KEY `idx_user_ns_aliases_user` (`user_id`),
              KEY `fk_user_ns_aliases_server` (`ns_server_id`),
              CONSTRAINT `fk_user_ns_aliases_server` FOREIGN KEY (`ns_server_id`) REFERENCES `ns_servers` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_user_ns_aliases_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `webhook_deliveries` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `webhook_id` bigint unsigned NOT NULL,
              `event_id` varchar(36) NOT NULL,
              `event_type` varchar(50) NOT NULL,
              `payload` json NOT NULL,
              `status` enum('pending','delivered','failed','cancelled') NOT NULL DEFAULT 'pending',
              `attempts` tinyint unsigned NOT NULL DEFAULT '0',
              `max_attempts` tinyint unsigned NOT NULL DEFAULT '6',
              `next_attempt_at` timestamp NULL DEFAULT NULL,
              `last_attempt_at` timestamp NULL DEFAULT NULL,
              `last_status_code` smallint unsigned DEFAULT NULL,
              `last_response_body` text,
              `last_error` varchar(1024) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `delivered_at` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_deliveries_webhook_created` (`webhook_id`,`created_at`),
              KEY `idx_deliveries_pending` (`status`,`next_attempt_at`),
              CONSTRAINT `fk_deliveries_webhook` FOREIGN KEY (`webhook_id`) REFERENCES `webhooks` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `zone_ns_group_migrations` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_domain_id` bigint unsigned NOT NULL,
              `old_ns_group_id` bigint unsigned NOT NULL,
              `new_ns_group_id` bigint unsigned NOT NULL,
              `drain_after` datetime NOT NULL,
              `drained_at` datetime DEFAULT NULL,
              `created_at` datetime NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_zng_migration_due` (`drained_at`,`drain_after`),
              KEY `idx_zng_migration_zone` (`user_domain_id`),
              CONSTRAINT `fk_zng_migration_domain` FOREIGN KEY (`user_domain_id`) REFERENCES `user_domains` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `dns_problems` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_domain_id` bigint unsigned DEFAULT NULL,
              `domain_name` varchar(255) NOT NULL,
              `problem_type` varchar(50) NOT NULL,
              `details` json NOT NULL,
              `severity` enum('low','medium','high','critical') NOT NULL DEFAULT 'medium',
              `first_detected_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `last_detected_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `resolved_at` timestamp NULL DEFAULT NULL,
              `notified_at` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_dns_problems_domain` (`user_domain_id`),
              KEY `idx_dns_problems_type` (`problem_type`),
              KEY `idx_dns_problems_severity` (`severity`),
              CONSTRAINT `fk_dns_problem_domain` FOREIGN KEY (`user_domain_id`) REFERENCES `user_domains` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE `dnssec_retired_keys` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `user_domain_id` bigint unsigned NOT NULL,
              `pdns_zone_name` varchar(255) NOT NULL,
              `pdns_key_id` int unsigned NOT NULL,
              `key_type` enum('ksk','zsk') NOT NULL,
              `retired_at` datetime NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_dnssec_retired_zone_key` (`pdns_zone_name`,`pdns_key_id`),
              KEY `idx_dnssec_retired_at` (`retired_at`),
              KEY `fk_dnssec_retired_domain` (`user_domain_id`),
              CONSTRAINT `fk_dnssec_retired_domain` FOREIGN KEY (`user_domain_id`) REFERENCES `user_domains` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $this->addSql("INSERT INTO `user_groups` (`slug`, `name`, `is_default`) VALUES ('default', 'Default', 1)");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The baseline cannot be reverted: drop the database instead.');
    }
}
