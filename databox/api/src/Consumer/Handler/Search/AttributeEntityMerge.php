<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Search;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p1')]
final readonly class AttributeEntityMerge
{
    /**
     * @param string[] $merged  the IDs of the entities merged into the main one
     * @param string[] $locales
     */
    public function __construct(
        private string $id,
        private array $merged,
        private array $locales,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return string[]
     */
    public function getMerged(): array
    {
        return $this->merged;
    }

    /**
     * @return string[]
     */
    public function getLocales(): array
    {
        return $this->locales;
    }
}
