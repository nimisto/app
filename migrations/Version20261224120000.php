<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lets the database hold two rules by itself: addresses that differ in an accent are
 * different accounts, and a zone name belongs to one account. Also makes room for the
 * encrypted PowerDNS API keys of nameservers.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Accent-sensitive e-mail addresses, unique zone names, room for encrypted nameserver keys';
    }

    public function up(Schema $schema): void
    {
        foreach (['users', 'password_resets', 'login_attempts'] as $table) {
            $this->addSql("ALTER TABLE `{$table}` MODIFY `email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci NOT NULL");
        }

        $this->addSql('ALTER TABLE `user_domains` DROP KEY `idx_user_domains_domain_name`, ADD UNIQUE KEY `uq_user_domains_domain_name` (`domain_name`)');
        $this->addSql('ALTER TABLE `ns_servers` MODIFY `api_key` varchar(1024) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        foreach (['users', 'password_resets', 'login_attempts'] as $table) {
            $this->addSql("ALTER TABLE `{$table}` MODIFY `email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL");
        }

        $this->addSql('ALTER TABLE `user_domains` DROP KEY `uq_user_domains_domain_name`, ADD KEY `idx_user_domains_domain_name` (`domain_name`)');
        $this->addSql('ALTER TABLE `ns_servers` MODIFY `api_key` varchar(255) NOT NULL');
    }
}
