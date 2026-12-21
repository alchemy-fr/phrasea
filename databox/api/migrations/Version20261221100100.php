<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Indexes of the workflow run listing: by type, workspace, operation task (with or without status) and end date';
    }

    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction; it avoids locking
     * writes on the table while the index is built.
     *
     * The end date index holds the id: the runs without end date (running, cancelled)
     * all tie on NULL, which the id breaks without sorting them.
     */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS workflow_state_type_started_at ON workflow_state (type, started_at)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS workflow_state_workspace_started_at ON workflow_state (workspace_id, started_at)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS workflow_state_ended_at_id ON workflow_state (ended_at, id)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS workflow_state_task_started_at ON workflow_state (operation_task_id, started_at) WHERE (operation_task_id IS NOT NULL)');
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS workflow_state_task_status_started_at ON workflow_state (operation_task_id, status, started_at) WHERE (operation_task_id IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS workflow_state_type_started_at');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS workflow_state_workspace_started_at');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS workflow_state_ended_at_id');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS workflow_state_task_started_at');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS workflow_state_task_status_started_at');
    }
}
