<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215133358 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Shares may deliver selected renditions of a private policy (share_granted_rendition_definition join table)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE share_granted_rendition_definition (share_id UUID NOT NULL, rendition_definition_id UUID NOT NULL, PRIMARY KEY (share_id, rendition_definition_id))');
        $this->addSql('CREATE INDEX IDX_2D8DB3B12AE63FDB ON share_granted_rendition_definition (share_id)');
        $this->addSql('CREATE INDEX IDX_2D8DB3B19373EDFF ON share_granted_rendition_definition (rendition_definition_id)');
        $this->addSql('ALTER TABLE share_granted_rendition_definition ADD CONSTRAINT FK_2D8DB3B12AE63FDB FOREIGN KEY (share_id) REFERENCES share (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE share_granted_rendition_definition ADD CONSTRAINT FK_2D8DB3B19373EDFF FOREIGN KEY (rendition_definition_id) REFERENCES rendition_definition (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE share_granted_rendition_definition DROP CONSTRAINT FK_2D8DB3B12AE63FDB');
        $this->addSql('ALTER TABLE share_granted_rendition_definition DROP CONSTRAINT FK_2D8DB3B19373EDFF');
        $this->addSql('DROP TABLE share_granted_rendition_definition');
    }
}
