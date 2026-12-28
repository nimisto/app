<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The pin of the certificate a nameserver presents on its PowerDNS API.
 */
final class Version20261225090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nameservers: pin of the API certificate';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `ns_servers` ADD `api_tls_pin` varchar(64) DEFAULT NULL AFTER `api_url`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `ns_servers` DROP `api_tls_pin`');
    }
}
