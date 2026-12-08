<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Attribute\Type\IdAttributeType;
use App\Entity\Core\Asset;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The IDs of the source file of the asset and of the files of its previous source versions.
 * The renditions and attachments are left out.
 */
#[AsTaggedItem(index: self::KEY)]
final class FileIdBuiltInAttribute extends AbstractBuiltInAttribute
{
    public const string KEY = '@fileId';

    protected function getAggregationTranslationKey(): string
    {
        return 'file_id';
    }

    public static function getName(): string
    {
        return 'fileIds';
    }

    public static function getKey(): string
    {
        return self::KEY;
    }

    /**
     * Only the current source: the indexed field, which also holds the previous versions,
     * is filled by AssetPostTransformListener.
     */
    public function getValueFromAsset(Asset $asset): mixed
    {
        return $asset->getSource()?->getId();
    }

    #[\Override]
    public function getType(): string
    {
        return IdAttributeType::getName();
    }

    #[\Override]
    public function isFacet(): bool
    {
        return false;
    }

    #[\Override]
    public function isSortable(): bool
    {
        return false;
    }

    #[\Override]
    public function isMultiple(): bool
    {
        return true;
    }
}
