<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Name the display profiles without name "My profile" and make the profile name required';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE profile SET name = 'My profile' WHERE name IS NULL OR TRIM(name) = ''");
        $this->addSql('ALTER TABLE profile ALTER name SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE profile ALTER name DROP NOT NULL');
    }
}
