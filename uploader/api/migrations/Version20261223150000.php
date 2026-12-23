<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Targets: owner, count of the commits refused in a row and date of the resulting disabling; delivery errors of the targets';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE target ADD owner_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE target ADD delivery_error_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE target ADD disabled_by_errors_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');

        $this->addSql('CREATE TABLE target_delivery_error (id UUID NOT NULL, status_code SMALLINT DEFAULT NULL, message VARCHAR(1000) NOT NULL, response_body TEXT DEFAULT NULL, retryable BOOLEAN NOT NULL, attempt SMALLINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, target_id UUID NOT NULL, commit_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX target_delivery_error_target_idx ON target_delivery_error (target_id, created_at)');
        $this->addSql('CREATE INDEX target_delivery_error_created_at_idx ON target_delivery_error (created_at)');
        $this->addSql('CREATE INDEX IDX_F1AC55CA158E0B66 ON target_delivery_error (target_id)');
        $this->addSql('CREATE INDEX IDX_F1AC55CA3D5814AC ON target_delivery_error (commit_id)');
        $this->addSql('ALTER TABLE target_delivery_error ADD CONSTRAINT FK_F1AC55CA158E0B66 FOREIGN KEY (target_id) REFERENCES target (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE target_delivery_error ADD CONSTRAINT FK_F1AC55CA3D5814AC FOREIGN KEY (commit_id) REFERENCES asset_commit (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE target_delivery_error');
        $this->addSql('ALTER TABLE target DROP owner_id');
        $this->addSql('ALTER TABLE target DROP delivery_error_count');
        $this->addSql('ALTER TABLE target DROP disabled_by_errors_at');
    }
}
