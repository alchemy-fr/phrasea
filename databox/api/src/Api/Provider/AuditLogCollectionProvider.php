<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Log\AuditLog;
use App\Service\Log\AuditLogFinder;

/**
 * The audit log, the last entry first (admins only, see the resource security).
 *
 * @implements ProviderInterface<AuditLog>
 */
final readonly class AuditLogCollectionProvider implements ProviderInterface
{
    public function __construct(
        private AuditLogFinder $auditLogFinder,
    ) {
    }

    /**
     * @return Paginator<AuditLog>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Paginator
    {
        return $this->auditLogFinder->paginate($this->auditLogFinder->createQueryBuilder($operation), $operation);
    }
}
