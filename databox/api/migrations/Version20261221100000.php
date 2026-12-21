<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221100000 extends AbstractMigration
{
    private const string UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function getDescription(): string
    {
        return 'Type, workspace and operation task of the workflow runs (workflow_state), filled from their name and serialized state';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workflow_state ADD type VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_state ADD workspace_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_state ADD operation_task_id UUID DEFAULT NULL');

        // Same rules as App\Entity\Workflow\WorkflowState::setState(). The workspace is the
        // suffix of the name ("asset-ingest:<id>"), else the "workspaceId" input of the event;
        // the task is in the context. Both are serialized ArrayObjects: s:<length>:"<key>";s:36:"<uuid>"
        $this->addSql(sprintf(<<<'SQL'
            UPDATE workflow_state SET
                type = left(split_part(name, ':', 1), 100),
                workspace_id = CASE
                    WHEN split_part(name, ':', 2) ~ '^%1$s$' THEN split_part(name, ':', 2)::uuid
                    ELSE substring(state from 's:11:"workspaceId";s:36:"(%1$s)"')::uuid
                END,
                operation_task_id = substring(state from 's:15:"operationTaskId";s:36:"(%1$s)"')::uuid
            SQL, self::UUID_PATTERN));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workflow_state DROP type');
        $this->addSql('ALTER TABLE workflow_state DROP workspace_id');
        $this->addSql('ALTER TABLE workflow_state DROP operation_task_id');
    }
}
