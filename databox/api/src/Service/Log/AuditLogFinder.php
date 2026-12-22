<?php

declare(strict_types=1);

namespace App\Service\Log;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use App\Api\Traits\ParameterValuesTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\Share;
use App\Entity\Log\AuditLog;
use App\Model\AuditActorTypeEnum;
use App\Model\AuditLogActionEnum;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Finds audit log entries, the last one first, with the filters an operation declares as query
 * parameters: a parameter it does not declare is ignored.
 *
 * Queried in SQL: the audit log is not an asset listing, it holds no asset right to apply.
 */
final readonly class AuditLogFinder
{
    use ParameterValuesTrait;

    private const int DEFAULT_LIMIT = 50;
    private const int MAX_LIMIT = 100;
    private const int BATCH_SIZE = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private AuditLogManager $auditLogManager,
    ) {
    }

    public function createQueryBuilder(Operation $operation): QueryBuilder
    {
        $queryBuilder = $this->em->createQueryBuilder()
            ->select('l')
            ->from(AuditLog::class, 'l')
            ->addOrderBy('l.date', 'DESC')
            ->addOrderBy('l.id', 'DESC');

        $this->applyFilters($queryBuilder, $operation);

        return $queryBuilder;
    }

    /**
     * The entries of an asset and of some of its shares.
     *
     * @param Share[] $shares
     */
    public function createAssetQueryBuilder(Operation $operation, Asset $asset, array $shares): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder($operation);

        $condition = '(l.objectType = :assetType AND l.objectId = :assetId)';
        $queryBuilder
            ->setParameter('assetType', $this->auditLogManager->getObjectType(Asset::class))
            ->setParameter('assetId', $asset->getId());
        if ([] !== $shares) {
            $condition .= ' OR (l.objectType = :shareType AND l.objectId IN (:shareIds))';
            $queryBuilder
                ->setParameter('shareType', $this->auditLogManager->getObjectType(Share::class))
                ->setParameter('shareIds', array_map(static fn (Share $share): string => $share->getId(), $shares));
        }

        return $queryBuilder->andWhere($condition);
    }

    /**
     * @return Paginator<AuditLog>
     */
    public function paginate(QueryBuilder $queryBuilder, Operation $operation): Paginator
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) self::getParameterValue($operation, 'limit', self::DEFAULT_LIMIT)));
        $page = max(1, (int) self::getParameterValue($operation, 'page', 1));

        $queryBuilder
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit);

        return new Paginator(new DoctrinePaginator($queryBuilder->getQuery(), false));
    }

    /**
     * Every entry, read and released by batches. Each batch starts after the last entry of the previous
     * one: the entries logged meanwhile do not shift them.
     *
     * @return \Generator<int, AuditLog>
     */
    public function iterate(QueryBuilder $queryBuilder): \Generator
    {
        $last = null;
        do {
            $batch = (clone $queryBuilder)->setMaxResults(self::BATCH_SIZE);
            if (null !== $last) {
                $batch
                    ->andWhere('l.date < :lastDate OR (l.date = :lastDate AND l.id < :lastId)')
                    ->setParameter('lastDate', $last->getDate(), Types::DATETIME_IMMUTABLE)
                    ->setParameter('lastId', $last->getId());
            }

            /** @var AuditLog[] $logs */
            $logs = $batch->getQuery()->getResult();
            foreach ($logs as $log) {
                yield $log;
                $this->em->detach($log);
                $last = $log;
            }
        } while (self::BATCH_SIZE === count($logs));
    }

    /**
     * The "data" of the entries of these actions.
     *
     * @param AuditLogActionEnum[] $actions
     *
     * @return iterable<array<string, mixed>>
     */
    public function iterateData(QueryBuilder $queryBuilder, array $actions): iterable
    {
        $query = (clone $queryBuilder)
            ->select('l.data')
            ->andWhere('l.action IN (:dataActions)')
            ->setParameter('dataActions', array_map(static fn (AuditLogActionEnum $action): int => $action->value, $actions))
            ->getQuery();

        foreach ($query->toIterable() as $row) {
            yield $row['data'];
        }
    }

    private function applyFilters(QueryBuilder $queryBuilder, Operation $operation): void
    {
        $actions = self::getParameterValue($operation, 'action');
        if (null !== $actions) {
            $actions = array_filter(array_map(
                static fn (mixed $key): ?int => \is_string($key) ? AuditLogActionEnum::tryFromKey($key)?->value : null,
                \is_array($actions) ? $actions : [$actions],
            ));
            $this->restrict($queryBuilder, empty($actions) ? null : 'l.action IN (:actions)', ['actions' => array_values($actions)]);
        }

        $actorType = self::getParameterValue($operation, 'actorType');
        if (\is_string($actorType)) {
            $actorType = AuditActorTypeEnum::tryFromKey($actorType);
            $this->restrict($queryBuilder, null !== $actorType ? 'l.actorType = :actorType' : null, ['actorType' => $actorType?->value]);
        }

        $objectType = self::getParameterValue($operation, 'objectType');
        if (\is_string($objectType)) {
            $objectType = $this->auditLogManager->getObjectTypeKeys()[$objectType] ?? null;
            $this->restrict($queryBuilder, null !== $objectType ? 'l.objectType = :objectType' : null, ['objectType' => $objectType]);
        }

        foreach (['objectId', 'clientId'] as $field) {
            $value = self::getParameterValue($operation, $field);
            if (\is_string($value) && '' !== $value) {
                $this->restrict($queryBuilder, sprintf('l.%1$s = :%1$s', $field), [$field => $value]);
            }
        }

        $userId = self::getParameterValue($operation, 'userId');
        if (\is_string($userId) && '' !== $userId) {
            $this->restrict($queryBuilder, 'l.userId = :userId OR l.impersonatorId = :userId', ['userId' => $userId]);
        }

        foreach (['workspaceId', 'correlationId'] as $field) {
            $value = self::getParameterValue($operation, $field);
            if (\is_string($value) && '' !== $value) {
                $this->restrict($queryBuilder, Uuid::isValid($value) ? sprintf('l.%1$s = :%1$s', $field) : null, [$field => $value]);
            }
        }

        foreach (['after' => '>=', 'before' => '<='] as $bound => $operator) {
            $value = self::getParameterValue($operation, 'date['.$bound.']');
            if (\is_string($value) && '' !== $value) {
                try {
                    $date = new \DateTimeImmutable($value);
                } catch (\Exception $e) {
                    throw new BadRequestHttpException(sprintf('Invalid date "%s"', $value), $e);
                }
                $this->restrict($queryBuilder, sprintf('l.date %s :%s', $operator, $bound), [$bound => $date]);
            }
        }
    }

    /**
     * @param string|null          $condition  null when the filter value matches nothing
     * @param array<string, mixed> $parameters
     */
    private function restrict(QueryBuilder $queryBuilder, ?string $condition, array $parameters): void
    {
        if (null === $condition) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $queryBuilder->andWhere($condition);
        foreach ($parameters as $name => $value) {
            $queryBuilder->setParameter($name, $value);
        }
    }
}
