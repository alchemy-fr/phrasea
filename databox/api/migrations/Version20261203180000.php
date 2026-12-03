<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Composite indexes matching the ORDER BY of the Elasticsearch populate pagers (created_at DESC, id) on collection, basket, message and attribute_entity, so that the most recent items are indexed first without a full sort (asset_data_template and workspace_template stay without: tiny tables)';
    }

    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction; it avoids locking
     * writes on these tables while the index is built.
     */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS collection_created_at_id_idx ON collection (created_at DESC, id ASC)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS basket_created_at_id_idx ON basket (created_at DESC, id ASC)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS message_created_at_id_idx ON message (created_at DESC, id ASC)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS attribute_entity_created_at_id_idx ON attribute_entity (created_at DESC, id ASC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS collection_created_at_id_idx');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS basket_created_at_id_idx');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS message_created_at_id_idx');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS attribute_entity_created_at_id_idx');
    }
}
