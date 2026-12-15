<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215012922 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partial index on the attributes carrying an embedding (the faces), ordered by id, matching the pagination of the Elasticsearch face populate';
    }

    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction; it avoids locking
     * writes on this table while the index is built.
     */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS attribute_embedding_id_idx ON attribute (id) WHERE embedding IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS attribute_embedding_id_idx');
    }
}
