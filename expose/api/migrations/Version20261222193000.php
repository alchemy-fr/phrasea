<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the env vars of the admin, which nothing reads';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE env_var');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE env_var (id UUID NOT NULL, name VARCHAR(255) NOT NULL, value TEXT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_17186995E237E06 ON env_var (name)');
    }
}
