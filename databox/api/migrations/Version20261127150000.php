<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Recent searches of the users (recent_search)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE recent_search (id UUID NOT NULL, data JSON NOT NULL, hash VARCHAR(40) NOT NULL, used_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, owner_id VARCHAR(36) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX recent_search_owner_used_idx ON recent_search (owner_id, used_at)');
        $this->addSql('CREATE UNIQUE INDEX recent_search_owner_hash_uniq ON recent_search (owner_id, hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recent_search');
    }
}
