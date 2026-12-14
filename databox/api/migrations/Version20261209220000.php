<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Checksum given with an imported file (file.expected_checksum)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file ADD expected_checksum VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file DROP expected_checksum');
    }
}
