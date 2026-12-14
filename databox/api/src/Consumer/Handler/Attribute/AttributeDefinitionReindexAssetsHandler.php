<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Attribute;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Elasticsearch\AssetSearch;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeDefinition;
use App\Repository\Core\AttributeDefinitionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reindexes the assets holding values of an attribute definition whose type changed.
 *
 * The Elasticsearch field of an attribute depends on its type (FieldNameResolver): until the
 * assets are indexed again, their values stay under the field of the former type.
 */
#[AsMessageHandler]
final readonly class AttributeDefinitionReindexAssetsHandler
{
    public function __construct(
        private AttributeDefinitionRepository $attributeDefinitionRepository,
        private AssetSearch $assetSearch,
        private SearchIndexer $searchIndexer,
    ) {
    }

    public function __invoke(AttributeDefinitionReindexAssets $message): void
    {
        /** @var AttributeDefinition $definition */
        $definition = DoctrineUtil::findStrictByRepo($this->attributeDefinitionRepository, $message->id);

        foreach ($this->assetSearch->iterateIdsByAttributeDefinition($definition->getWorkspaceId(), $definition->getId()) as $ids) {
            $this->searchIndexer->scheduleObjectsIndex(Asset::class, $ids, Operation::Upsert);
        }
    }
}
