<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waveform of the audio assets and sub-definitions, sent by the publishing client';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE asset ADD waveform JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE sub_definition ADD waveform JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE asset DROP waveform');
        $this->addSql('ALTER TABLE sub_definition DROP waveform');
    }
}
