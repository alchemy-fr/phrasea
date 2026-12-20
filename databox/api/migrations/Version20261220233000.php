<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Audits of the entity lists, one per list and user (entity_list_audit)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE entity_list_audit (id UUID NOT NULL, generated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, report JSON NOT NULL, owner_id VARCHAR(36) NOT NULL, list_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_entity_list_audit_owner ON entity_list_audit (list_id, owner_id)');
        $this->addSql('CREATE INDEX IDX_7925792C3DAE168B ON entity_list_audit (list_id)');
        $this->addSql('ALTER TABLE entity_list_audit ADD CONSTRAINT FK_7925792C3DAE168B FOREIGN KEY (list_id) REFERENCES entity_list (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE entity_list_audit DROP CONSTRAINT FK_7925792C3DAE168B');
        $this->addSql('DROP TABLE entity_list_audit');
    }
}
