<?php

declare(strict_types=1);

namespace App\Api\Traits;

use ApiPlatform\State\ProviderInterface;
use Symfony\Contracts\Service\Attribute\Required;

trait CollectionProviderAwareTrait
{
    /**
     * @var ProviderInterface<object>
     */
    protected ProviderInterface $collectionProvider;

    /**
     * @param ProviderInterface<object> $collectionProvider
     */
    #[Required]
    public function setCollectionProvider(ProviderInterface $collectionProvider): void
    {
        $this->collectionProvider = $collectionProvider;
    }
}
