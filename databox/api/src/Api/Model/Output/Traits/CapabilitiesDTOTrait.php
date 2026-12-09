<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Traits;

trait CapabilitiesDTOTrait
{
    /**
     * @var array<string, bool>
     */
    protected array $capabilities = [];

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    /**
     * @param array<string, bool> $capabilities
     */
    public function setCapabilities(array $capabilities): void
    {
        $this->capabilities = $capabilities;
    }
}
