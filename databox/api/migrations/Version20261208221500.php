<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208221500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Assets claimed by a workspace ingestion task (operation_task_item) and the last one claimed (operation_task.item_cursor)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE operation_task_item (id UUID NOT NULL, asset_id UUID NOT NULL, claimed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, done_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, task_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX operation_task_item_done_idx ON operation_task_item (task_id, done_at)');
        $this->addSql('CREATE UNIQUE INDEX operation_task_item_asset_uniq ON operation_task_item (task_id, asset_id)');
        $this->addSql('ALTER TABLE operation_task_item ADD CONSTRAINT FK_FF4438878DB60186 FOREIGN KEY (task_id) REFERENCES operation_task (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE operation_task ADD item_cursor UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE operation_task DROP item_cursor');
        $this->addSql('DROP TABLE operation_task_item');
    }
}
