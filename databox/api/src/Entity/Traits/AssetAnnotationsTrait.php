<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use App\Entity\Core\AssetRendition;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

trait AssetAnnotationsTrait
{
    /**
     * @var list<array<string, mixed>>|null
     */
    #[Assert\All([
        new Assert\Collection(
            fields: [
                'type' => new Assert\Choice(choices: AssetAnnotationsInterface::TYPES),
            ],
            allowExtraFields: true,
        ),
    ])]
    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $assetAnnotations = null;

    /**
     * @return list<array<string, mixed>>|null
     */
    public function getAssetAnnotations(): ?array
    {
        return $this->assetAnnotations;
    }

    /**
     * @param list<array<string, mixed>>|null $assetAnnotations
     */
    public function setAssetAnnotations(?array $assetAnnotations): void
    {
        $this->assetAnnotations = $assetAnnotations;
    }
}
