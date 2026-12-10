<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209150000 extends AbstractMigration
{
    private const string CONTENT_CHECK = 'core.content_check';

    /**
     * The integrations having workflow jobs (WorkflowIntegrationInterface) when the
     * content check became an integration: they all ran after it.
     */
    private const array WORKFLOW_INTEGRATIONS = [
        'ai.brand_compliance',
        'ai.describer',
        'aws.rekognition',
        'aws.transcribe',
        'aws.translate',
        'blurhash',
        'core.face_recognition',
        'core.file_analyzer',
        'core.moderation',
        'core.read_metadata',
        'core.rendition',
        'core.similarity',
        'core.text_extraction',
        'core.watermark',
        'core.webhook',
        'happyscribe',
        'phraseanet.renditions',
        'remove.bg',
        'test.asset_operation',
    ];

    public function getDescription(): string
    {
        return 'Content Check integration in every workspace, needed by its workflow integrations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(sprintf(<<<'SQL'
            INSERT INTO workspace_integration (id, workspace_id, owner_id, integration, public, enabled, config, created_at, updated_at)
            SELECT gen_random_uuid(), w.id, w.owner_id, '%1$s', false, true, '[]'::json, NOW(), NOW()
            FROM workspace w
            WHERE NOT EXISTS (
                SELECT 1 FROM workspace_integration i WHERE i.workspace_id = w.id AND i.integration = '%1$s'
            )
            SQL, self::CONTENT_CHECK));

        $this->addSql(sprintf(<<<'SQL'
            INSERT INTO workspace_integration_workspace_integration (workspace_integration_source, workspace_integration_target)
            SELECT i.id, c.id
            FROM workspace_integration i
            INNER JOIN workspace_integration c ON c.workspace_id = i.workspace_id AND c.integration = '%s'
            WHERE i.integration IN (%s)
            ON CONFLICT DO NOTHING
            SQL, self::CONTENT_CHECK, self::quoteList(self::WORKFLOW_INTEGRATIONS)));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(sprintf(<<<'SQL'
            DELETE FROM workspace_integration_workspace_integration
            WHERE workspace_integration_target IN (SELECT id FROM workspace_integration WHERE integration = '%s')
            SQL, self::CONTENT_CHECK));
        $this->addSql(sprintf("DELETE FROM workspace_integration WHERE integration = '%s'", self::CONTENT_CHECK));
    }

    /**
     * @param string[] $values
     */
    private static function quoteList(array $values): string
    {
        return implode(', ', array_map(static fn (string $value): string => "'".$value."'", $values));
    }
}
