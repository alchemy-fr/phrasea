<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Entity\Core\Asset;
use App\Entity\Core\CollectionAsset;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Attribute\AssetNameResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::KEY)]
final class StoryBuiltInAttribute extends AbstractEntityBuiltInAttribute
{
    public const string KEY = '@story';

    public function __construct(
        private readonly AssetNameResolver $assetNameResolver,
        private readonly Security $security,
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
        // An asset is read by who does not read the stories holding it: their ID and name are not theirs to get
        return $asset->getCollections()
            ->filter(fn (CollectionAsset $collectionAsset): bool => null !== ($storyAsset = $collectionAsset->getCollection()->getStoryAsset())
                && $this->security->isGranted(AbstractVoter::READ, $storyAsset))
            ->map(fn (CollectionAsset $collectionAsset) => $collectionAsset->getCollection()->getStoryAsset());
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
