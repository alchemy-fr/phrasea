<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Attribute versions: the changes of the attribute values of the assets (attribute_version)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE attribute_version (id UUID NOT NULL, workspace_id UUID NOT NULL, locale VARCHAR(10) DEFAULT NULL, removed JSON NOT NULL, added JSON NOT NULL, patch TEXT DEFAULT NULL, base_hash VARCHAR(32) DEFAULT NULL, result_hash VARCHAR(32) DEFAULT NULL, sequence BIGINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, operation_id UUID DEFAULT NULL, actor_type SMALLINT NOT NULL, user_id VARCHAR(255) DEFAULT NULL, user_name VARCHAR(255) DEFAULT NULL, client_id VARCHAR(255) DEFAULT NULL, asset_id UUID NOT NULL, definition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX attribute_version_asset_sequence ON attribute_version (asset_id, sequence)');
        $this->addSql('CREATE INDEX attribute_version_operation ON attribute_version (operation_id)');
        $this->addSql('CREATE INDEX attribute_version_workspace_created_at ON attribute_version (workspace_id, created_at)');
        $this->addSql('CREATE INDEX IDX_34808A075DA1941 ON attribute_version (asset_id)');
        $this->addSql('CREATE INDEX IDX_34808A07D11EA911 ON attribute_version (definition_id)');
        $this->addSql('ALTER TABLE attribute_version ADD CONSTRAINT FK_34808A075DA1941 FOREIGN KEY (asset_id) REFERENCES asset (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE attribute_version ADD CONSTRAINT FK_34808A07D11EA911 FOREIGN KEY (definition_id) REFERENCES attribute_definition (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attribute_version DROP CONSTRAINT FK_34808A075DA1941');
        $this->addSql('ALTER TABLE attribute_version DROP CONSTRAINT FK_34808A07D11EA911');
        $this->addSql('DROP TABLE attribute_version');
    }
}
