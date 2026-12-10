<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\Publication;
use App\Entity\PublicationProfile;
use Symfony\Component\Serializer\Attribute\Groups;

trait CapabilitiesTrait
{
    /**
     * @var array<string, bool>
     */
    #[Groups(['_', Publication::GROUP_INDEX, PublicationProfile::GROUP_INDEX])]
    #[ApiProperty(types: ['object'])]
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
