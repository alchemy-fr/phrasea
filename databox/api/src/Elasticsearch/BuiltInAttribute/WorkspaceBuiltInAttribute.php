<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use App\Api\Traits\UserLocaleTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\Workspace;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::KEY)]
final class WorkspaceBuiltInAttribute extends AbstractEntityBuiltInAttribute
{
    use UserLocaleTrait;

    public const string KEY = '@workspace';

    protected function getEntityClass(): string
    {
        return Workspace::class;
    }

    /**
     * @param Workspace $value
     */
    #[\Override]
    protected function resolveLabel(mixed $value): string
    {
        return $value->getTranslatedField(Workspace::TR_FIELD_NAME, $this->getPreferredLocales($value), $value->getName());
    }

    public static function getName(): string
    {
        return 'workspaceId';
    }

    public static function getKey(): string
    {
        return self::KEY;
    }

    public function getValueFromAsset(Asset $asset): mixed
    {
        return $asset->getWorkspace();
    }

    protected function getAggregationTranslationKey(): string
    {
        return 'workspace';
    }
}
