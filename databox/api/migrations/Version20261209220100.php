<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209220100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Files taken by the remote inboxes (remote_inbox_file)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE remote_inbox_file (id UUID NOT NULL, path VARCHAR(1000) NOT NULL, size BIGINT DEFAULT NULL, last_modified BIGINT DEFAULT NULL, status VARCHAR(20) NOT NULL, manifest BOOLEAN DEFAULT false NOT NULL, sidecars JSON DEFAULT NULL, attempts INT DEFAULT 0 NOT NULL, error TEXT DEFAULT NULL, moved_to VARCHAR(1000) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, integration_id UUID NOT NULL, import_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_D97607BC9E82DDEA ON remote_inbox_file (integration_id)');
        $this->addSql('CREATE INDEX IDX_D97607BCB6A263D9 ON remote_inbox_file (import_id)');
        $this->addSql('CREATE INDEX remote_inbox_file_status_idx ON remote_inbox_file (integration_id, status)');
        $this->addSql('CREATE UNIQUE INDEX remote_inbox_file_path_uniq ON remote_inbox_file (integration_id, path)');
        $this->addSql('ALTER TABLE remote_inbox_file ADD CONSTRAINT FK_D97607BC9E82DDEA FOREIGN KEY (integration_id) REFERENCES workspace_integration (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE remote_inbox_file ADD CONSTRAINT FK_D97607BCB6A263D9 FOREIGN KEY (import_id) REFERENCES asset_import (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_inbox_file DROP CONSTRAINT FK_D97607BC9E82DDEA');
        $this->addSql('ALTER TABLE remote_inbox_file DROP CONSTRAINT FK_D97607BCB6A263D9');
        $this->addSql('DROP TABLE remote_inbox_file');
    }
}
