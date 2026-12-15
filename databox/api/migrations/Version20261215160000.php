<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The integration voter checks "use" against CHILD_VIEW (512) and "interact"
 * against CHILD_EDIT (2048), whereas the client granted them as OPERATOR (32)
 * and CREATE (2), bits no rule of an integration reads.
 */
final class Version20261215160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move the "Use" (OPERATOR) and "Interact" (CREATE) bits granted on integrations to CHILD_VIEW and CHILD_EDIT';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE access_control_entry
            SET mask = (mask & ~34)
                | (CASE WHEN mask & 32 <> 0 THEN 512 ELSE 0 END)
                | (CASE WHEN mask & 2 <> 0 THEN 2048 ELSE 0 END)
            WHERE object_type = 'integration' AND mask & 34 <> 0
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The CHILD_VIEW and CHILD_EDIT bits set by the migration cannot be told apart from the ones granted before it.');
    }
}
