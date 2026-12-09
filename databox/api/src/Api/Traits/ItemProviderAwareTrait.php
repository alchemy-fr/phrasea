<?php

declare(strict_types=1);

namespace App\Api\Traits;

use ApiPlatform\State\ProviderInterface;
use Symfony\Contracts\Service\Attribute\Required;

trait ItemProviderAwareTrait
{
    /**
     * @var ProviderInterface<object>
     */
    protected ProviderInterface $itemProvider;

    /**
     * @param ProviderInterface<object> $itemProvider
     */
    #[Required]
    public function setItemProvider(ProviderInterface $itemProvider): void
    {
        $this->itemProvider = $itemProvider;
    }
}
