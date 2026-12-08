<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waveforms of the audio files (file_waveform), computed by the rendition jobs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE file_waveform (id UUID NOT NULL, file_id UUID NOT NULL, duration DOUBLE PRECISION NOT NULL, peaks JSON NOT NULL, version SMALLINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A043BB9E93CB796C ON file_waveform (file_id)');
        $this->addSql('ALTER TABLE file_waveform ADD CONSTRAINT FK_A043BB9E93CB796C FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE file_waveform');
    }
}
