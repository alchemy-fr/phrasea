<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Instructions of the AI describer integration per attribute definition (attribute_definition.ai_prompt)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attribute_definition ADD ai_prompt TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attribute_definition DROP ai_prompt');
    }
}
