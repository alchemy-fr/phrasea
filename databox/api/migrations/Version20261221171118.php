<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221171118 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Workflows: whether the error of a failed job is transient (job_state.retryable), the failures of interrupted jobs flagged as such';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE job_state ADD retryable BOOLEAN DEFAULT NULL');
        $this->addSql('CREATE INDEX job_state_status_retryable ON job_state (status, retryable)');
        // Failed jobs that were interrupted (e.g. a stopped worker) or could not reach the AMQP server:
        // the bulk retry of the retryable failures runs them again.
        $this->addSql("UPDATE job_state SET retryable = true WHERE status = 2 AND (state LIKE '%Job timeout error%' OR state LIKE '%Could not connect to the AMQP server%')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX job_state_status_retryable');
        $this->addSql('ALTER TABLE job_state DROP retryable');
    }
}
