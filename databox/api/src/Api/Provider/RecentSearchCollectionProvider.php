<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use App\Api\Traits\ParameterValuesTrait;
use App\Entity\SavedSearch\RecentSearch;
use App\Repository\SavedSearch\RecentSearchRepository;

/**
 * The searches of the current user, the most recently used first.
 */
class RecentSearchCollectionProvider extends AbstractCollectionProvider
{
    use SecurityAwareTrait;
    use ParameterValuesTrait;

    private const int DEFAULT_LIMIT = 20;
    private const int MAX_LIMIT = 50;

    /**
     * @return RecentSearch[]
     */
    protected function provideCollection(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): array {
        $limit = (int) self::getParameterValue($operation, 'limit', self::DEFAULT_LIMIT);
        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        }

        /** @var RecentSearchRepository $repository */
        $repository = $this->em->getRepository(RecentSearch::class);

        return $repository->findRecent($this->getStrictUser()->getId(), min($limit, self::MAX_LIMIT));
    }
}
