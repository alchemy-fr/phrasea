<?php

declare(strict_types=1);

namespace App\Integration\Core\Rendition;

use Alchemy\RenditionFactory\DTO\Metadata\MetadataContainerInterface;
use App\Entity\Core\Asset;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\Attribute\AttributesResolver;
use App\Service\Asset\Attribute\Index\AttributeIndex;

final class AssetMetadataContainer implements MetadataContainerInterface
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $attributes = null;
    private ?AttributeIndex $attributeIndex = null;

    public function __construct(
        private readonly Asset $asset,
        private readonly AttributesResolver $attributesResolver,
        private readonly AssetNameResolver $assetNameResolver,
    ) {
    }

    public function getMetadata(string $name): ?string
    {
        $prefix = 'attr.';
        if (str_starts_with($name, $prefix)) {
            return $this->getAttribute(substr($name, strlen($prefix)));
        }

        switch ($name) {
            case 'name':
                $this->fetchAttributes();

                return $this->assetNameResolver->resolveNameAsString($this->asset, $this->attributeIndex);
            default:
                return null;
        }
    }

    public function getAttribute(string $name): mixed
    {
        $this->fetchAttributes();

        return $this->attributes[$name] ?? null;
    }

    private function fetchAttributes(): void
    {
        if (null === $this->attributeIndex) {
            $this->attributeIndex = $this->attributesResolver->resolveAssetAttributes($this->asset, false);

            foreach ($this->attributeIndex->getFlattenAttributes() as $attribute) {
                $this->attributes[$attribute->getDefinition()->getSlug()] = $attribute->getValue();
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getTemplatingContext(): array
    {
        return [
            'asset' => $this->asset,
            'file' => $this->asset->getSource(),
            'attr' => new AssetAttributeAccessor($this),
        ];
    }
}
