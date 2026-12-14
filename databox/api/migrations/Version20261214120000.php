<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rendition definitions used as the asset source (rendition_definition.use_as_source)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rendition_definition ADD use_as_source BOOLEAN DEFAULT false NOT NULL');
        $this->addSql("UPDATE rendition_definition SET use_as_source = true WHERE key = 'source' AND build_mode = 1 AND parent_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rendition_definition DROP use_as_source');
    }
}
