<?php

declare(strict_types=1);

namespace App\Tests\Functional\Consumer\Handler\Attribute;

use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Attribute\AttributeInterface;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Consumer\Handler\Attribute\AttributeDefinitionReindexAssets;
use App\Consumer\Handler\Attribute\AttributeDefinitionReindexAssetsHandler;
use App\Elasticsearch\AssetSearch;
use App\Elasticsearch\ElasticSearchClient;
use App\Entity\Core\AttributeDefinition;
use App\Tests\Functional\AbstractSearchTestCase;

/**
 * The Elasticsearch field of an attribute depends on its type: after a type change,
 * the assets holding values of the definition are indexed again under the new field.
 */
final class AttributeDefinitionReindexAssetsHandlerTest extends AbstractSearchTestCase
{
    public function testTheAssetsAreIndexedUnderTheFieldOfTheNewType(): void
    {
        $definition = $this->createAttributeDefinition([
            'name' => 'Reference',
            'slug' => 'reference',
            'type' => TextAttributeType::NAME,
        ]);
        $other = $this->createAttributeDefinition([
            'name' => 'Other',
            'slug' => 'other',
            'type' => TextAttributeType::NAME,
        ]);
        $asset = $this->createAsset([
            'attributes' => [
                ['definition' => $definition, 'value' => 'REF-42'],
            ],
        ]);
        $untouched = $this->createAsset([
            'attributes' => [
                ['definition' => $other, 'value' => 'Unrelated'],
            ],
        ]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $this->assertSame('REF-42', $this->getIndexedAttributes($asset->getId())['reference_text_s'] ?? null);

        $workspaceId = $definition->getWorkspaceId();
        $definitionId = $definition->getId();
        $this->assertSame(
            [[$asset->getId()]],
            iterator_to_array(self::getService(AssetSearch::class)->iterateIdsByAttributeDefinition($workspaceId, $definitionId), false),
        );

        $em = self::getEntityManager();
        $em->clear();
        /** @var AttributeDefinition $definition */
        $definition = $em->find(AttributeDefinition::class, $definitionId);
        $definition->setType(KeywordAttributeType::NAME);
        $em->persist($definition);
        $em->flush();
        $em->clear();
        // A worker handles each message with fresh services: forget the attributes loaded so far
        self::getService(TemporaryCacheFactory::class)->reset();

        self::getService(AttributeDefinitionReindexAssetsHandler::class)(new AttributeDefinitionReindexAssets($definitionId));
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $attributes = $this->getIndexedAttributes($asset->getId());
        $this->assertSame('REF-42', $attributes['reference_keyword_s'] ?? null);
        $this->assertArrayNotHasKey('reference_text_s', $attributes);
        $this->assertSame('Unrelated', $this->getIndexedAttributes($untouched->getId())['other_text_s'] ?? null);

        // Matched by its ID whatever its type, and only in its workspace
        $this->assertCount(1, iterator_to_array(self::getService(AssetSearch::class)->iterateIdsByAttributeDefinition($workspaceId, $definitionId), false));
        $this->assertSame([], iterator_to_array(self::getService(AssetSearch::class)->iterateIdsByAttributeDefinition('00000000-0000-4000-8000-000000000000', $definitionId), false));
    }

    /**
     * @return array<string, mixed> the attribute values of the asset document, out of any locale
     */
    private function getIndexedAttributes(string $assetId): array
    {
        $esClient = self::getService(ElasticSearchClient::class);
        $response = $esClient->request($esClient->getIndexName('asset').'/_search?q=_id:'.$assetId);
        $hits = $response->asArray()['hits']['hits'];
        $this->assertCount(1, $hits);

        return $hits[0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0][AttributeInterface::NO_LOCALE] ?? [];
    }
}
