<?php

declare(strict_types=1);

namespace App\DataProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Target;
use App\Security\Voter\TargetVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<Target>
 */
final readonly class TargetDataProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<Target> $itemsProvider
     */
    public function __construct(
        private ProviderInterface $itemsProvider,
        private Security $security,
    ) {
    }

    /**
     * @return list<Target>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        /** @var iterable<Target> $items */
        $items = $this->itemsProvider->provide($operation, $uriVariables, $context);
        if (!is_array($items)) {
            $items = iterator_to_array($items);
        }

        return array_values(array_filter($items, fn (Target $target): bool => $this->security->isGranted(TargetVoter::READ, $target)));
    }
}
