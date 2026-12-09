<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Repository\SavedSearch\RecentSearchRepository;

/**
 * @implements ProcessorInterface<mixed, null>
 */
final class ClearRecentSearchesProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly RecentSearchRepository $repository,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->repository->clear($this->getStrictUser()->getId());

        return null;
    }
}
