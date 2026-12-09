<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'File name template of the asset exports';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE asset_export ADD file_name_template VARCHAR(1000) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE asset_export DROP file_name_template');
    }
}
