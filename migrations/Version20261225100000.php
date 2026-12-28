<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tokens and filters of a session together can pass the 64 KB of a BLOB, and every request after that fails.
 */
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give the session room: a BLOB ends at 64 KB';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sessions MODIFY payload MEDIUMBLOB NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM sessions WHERE LENGTH(payload) > 65535');
        $this->addSql('ALTER TABLE sessions MODIFY payload BLOB NOT NULL');
    }
}
