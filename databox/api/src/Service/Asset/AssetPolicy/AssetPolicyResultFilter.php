<?php

namespace App\Service\Asset\AssetPolicy;

final class AssetPolicyResultFilter
{
    /**
     * @param string[] $filteredRenditions the IDs of the hidden rendition definitions
     * @param string[] $filteredAttributes the IDs of the hidden attribute definitions
     */
    public function __construct(
        private array $filteredRenditions = [],
        private array $filteredAttributes = [],
    ) {
    }

    /**
     * @return string[]
     */
    public function getFilteredRenditions(): array
    {
        return $this->filteredRenditions;
    }

    /**
     * @return string[]
     */
    public function getFilteredAttributes(): array
    {
        return $this->filteredAttributes;
    }

    public function addFilteredRendition(string $id): void
    {
        $this->filteredRenditions[] = $id;

    }

    public function addFilteredAttribute(string $id): void
    {
        $this->filteredAttributes[] = $id;
    }
}
