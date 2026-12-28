<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A registration link reaches only the groups an administrator opened for it. Drops the
 * default language of a group, which nothing reads.
 */
final class Version20261224180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'User groups: open for registration by link; drop the unused default language';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user_groups` ADD `allows_registration` tinyint(1) NOT NULL DEFAULT 0 AFTER `is_active`, DROP `default_language`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `user_groups` DROP `allows_registration`, ADD `default_language` varchar(5) NOT NULL DEFAULT 'en' AFTER `description`");
    }
}
