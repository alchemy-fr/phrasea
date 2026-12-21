<?php

declare(strict_types=1);

namespace App\Attribute\Version;

use App\Entity\Core\AttributeVersion;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes the attribute versions of a workspace, by batches: a single DELETE of millions of
 * rows would lock the table for long.
 */
final readonly class AttributeVersionPurger
{
    private const int BATCH_SIZE = 5000;

    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param int|null                $maxSequence   only the versions recorded until this sequence
     * @param \DateTimeImmutable|null $createdBefore only the versions recorded before this date
     *
     * @return int the number of versions deleted
     */
    public function purge(string $workspaceId, ?int $maxSequence = null, ?\DateTimeImmutable $createdBefore = null): int
    {
        $table = $this->em->getClassMetadata(AttributeVersion::class)->getTableName();
        $conditions = ['workspace_id = :workspace'];
        $parameters = ['workspace' => $workspaceId, 'limit' => self::BATCH_SIZE];
        $types = ['workspace' => ParameterType::STRING, 'limit' => ParameterType::INTEGER];
        if (null !== $maxSequence) {
            $conditions[] = 'sequence <= :sequence';
            $parameters['sequence'] = $maxSequence;
            $types['sequence'] = ParameterType::INTEGER;
        }
        if (null !== $createdBefore) {
            $conditions[] = 'created_at < :before';
            $parameters['before'] = $createdBefore;
            $types['before'] = Types::DATETIME_IMMUTABLE;
        }

        $sql = sprintf('DELETE FROM %1$s WHERE id IN (SELECT id FROM %1$s WHERE %2$s LIMIT :limit)', $table, implode(' AND ', $conditions));
        $connection = $this->em->getConnection();
        $total = 0;
        do {
            $deleted = (int) $connection->executeStatement($sql, $parameters, $types);
            $total += $deleted;
        } while ($deleted >= self::BATCH_SIZE);

        return $total;
    }
}
