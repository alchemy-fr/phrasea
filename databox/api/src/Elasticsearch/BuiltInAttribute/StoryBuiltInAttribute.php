<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Entity\Core\Asset;
use App\Entity\Core\CollectionAsset;
use App\Service\Asset\Attribute\AssetNameResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::KEY)]
final class StoryBuiltInAttribute extends AbstractEntityBuiltInAttribute
{
    public const string KEY = '@story';

    public function __construct(
        private readonly AssetNameResolver $assetNameResolver,
        EntityManagerInterface $em,
    ) {
        parent::__construct($em);
    }

    /**
     * @param Asset $value
     *
     * @return array{name: string}
     */
    public function resolveItem(mixed $value): array
    {
        return [
            'name' => $this->resolveLabel($value),
        ];
    }

    /**
     * @param Asset $value
     */
    #[\Override]
    protected function resolveLabel(mixed $value): string
    {
        return $this->assetNameResolver->resolveNameAsString($value) ?? '';
    }

    protected function getEntityClass(): string
    {
        return Asset::class;
    }

    public static function getName(): string
    {
        return 'stories';
    }

    public static function getKey(): string
    {
        return self::KEY;
    }

    #[\Override]
    public function isMultiple(): bool
    {
        return true;
    }

    public function getValueFromAsset(Asset $asset): mixed
    {
        return $asset->getCollections()->filter(fn (CollectionAsset $collectionAsset): bool => $collectionAsset->getCollection()->isStory())->map(fn (CollectionAsset $collectionAsset) => $collectionAsset->getCollection()->getStoryAsset());
    }

    protected function getAggregationTranslationKey(): string
    {
        return 'stories';
    }

    #[\Override]
    public function isFacet(): bool
    {
        return false;
    }
}
