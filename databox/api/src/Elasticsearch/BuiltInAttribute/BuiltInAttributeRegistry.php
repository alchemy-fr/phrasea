<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class BuiltInAttributeRegistry
{
    /**
     * @param ServiceProviderInterface<BuiltInAttributeInterface> $items
     */
    public function __construct(
        #[AutowireLocator(BuiltInAttributeInterface::TAG)]
        private ServiceProviderInterface $items,
    ) {
    }

    public function getBuiltInAttribute(string $key): ?BuiltInAttributeInterface
    {
        if (!str_starts_with($key, '@')) {
            return null;
        }

        if ($this->items->has($key)) {
            return $this->items->get($key);
        }

        return null;
    }

    /**
     * @return BuiltInAttributeInterface[]
     */
    public function getAll(): iterable
    {
        foreach ($this->items->getProvidedServices() as $id => $class) {
            yield $this->items->get($id);
        }
    }
}
