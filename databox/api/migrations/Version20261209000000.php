<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rendition definitions disabled after repeated build errors (enabled, last_errors)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rendition_definition ADD enabled BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE rendition_definition ADD last_errors JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rendition_definition DROP enabled');
        $this->addSql('ALTER TABLE rendition_definition DROP last_errors');
    }
}
