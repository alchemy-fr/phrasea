<?php

declare(strict_types=1);

namespace App\Tests\Functional\Attribute;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Attribute\AttributeInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Elasticsearch\ElasticSearchClient;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Tests\Functional\AbstractSearchTestCase;

class AttributeEntityTest extends AbstractSearchTestCase
{
    public function testAttributeEntityMerge(): void
    {
        $em = self::getEntityManager();

        $workspace = $this->getOrCreateDefaultWorkspace();
        $em->persist($workspace);

        $list = new EntityList();
        $list->setName('list1');
        $list->setWorkspace($workspace);
        $em->persist($list);

        $entity1 = new AttributeEntity();
        $entity1->setList($list);
        $entity1->setValue('ae1');
        $entity1->setSynonyms([
            'en' => ['ae1en1', 'ae1en2'],
            'fr' => ['ae1fr1', 'ae1fr2'],
        ]);
        $em->persist($entity1);

        $entity2 = new AttributeEntity();
        $entity2->setList($list);
        $entity2->setValue('ae2');
        $entity2->setSynonyms([
            'en' => ['ae2en1', 'ae2en2'],
            'fr' => ['ae2fr1', 'ae2fr2'],
        ]);
        $em->persist($entity2);

        $definitionSingle = $this->createAttributeDefinition([
            'name' => 'Single',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'no_flush' => true,
        ]);

        $definitionMany = $this->createAttributeDefinition([
            'name' => 'Many',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'multiple' => true,
            'no_flush' => true,
        ]);

        $asset = $this->createAsset([
            'name' => 'Asset1',
            'attributes' => [
                [
                    'definition' => $definitionSingle,
                    'value' => $entity1->getId(),
                    'position' => 0,
                ],
                [
                    'definition' => $definitionMany,
                    'value' => $entity1->getId(),
                    'position' => 1,
                ],
                [
                    'definition' => $definitionMany,
                    'value' => $entity2->getId(),
                    'position' => 2,
                ],
            ],
        ]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $esClient = self::getService(ElasticSearchClient::class);
        $assetIndexName = $esClient->getIndexName('asset');
        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId());

        $this->assertEquals([
            AttributeInterface::NO_LOCALE => [
                'many_entity_m' => [
                    [
                        'id' => $entity1->getId(),
                        'branch' => [$entity1->getId()],
                        'value' => 'ae1',
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'value' => 'ae2',
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity1->getId(),
                    'branch' => [$entity1->getId()],
                    'value' => 'ae1',
                ],
                'name_text_s' => 'Asset1',
            ],
            'en' => [
                'many_entity_m' => [
                    [
                        'id' => $entity1->getId(),
                        'branch' => [$entity1->getId()],
                        'synonyms' => [
                            'ae1en1',
                            'ae1en2',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2en1',
                            'ae2en2',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity1->getId(),
                    'branch' => [$entity1->getId()],
                    'synonyms' => [
                        'ae1en1',
                        'ae1en2',
                    ],
                ],
            ],
            'fr' => [
                'many_entity_m' => [
                    [
                        'id' => $entity1->getId(),
                        'branch' => [$entity1->getId()],
                        'synonyms' => [
                            'ae1fr1',
                            'ae1fr2',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2fr1',
                            'ae2fr2',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity1->getId(),
                    'branch' => [$entity1->getId()],
                    'synonyms' => [
                        'ae1fr1',
                        'ae1fr2',
                    ],
                ],
            ],
        ], $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0]);
        // One label per workspace locale (enabled ones, fallbacks and "_")
        $this->assertSuggestions([
            ...$this->entitySuggestions($definitionSingle->getId(), $entity1->getId(), 'ae1'),
            ...$this->entitySuggestions($definitionMany->getId(), $entity1->getId(), 'ae1'),
            ...$this->entitySuggestions($definitionMany->getId(), $entity2->getId(), 'ae2'),
        ], [$definitionSingle->getId(), $definitionMany->getId()], $esClient, $asset->getId());

        $apiClient = static::createClient();

        $apiClient->request('PATCH', '/attribute-entities/'.$entity1->getId(), [
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'value' => 'ae1-bis',
                'synonyms' => [
                    'en' => ['ae1en1-bis', 'ae1en2-bis'],
                    'fr' => ['ae1fr1-bis', 'ae1fr2-bis'],
                ],
            ],
        ]);
        self::waitForESIndex('asset');

        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId());

        $attrs = $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0];
        $this->assertEquals([
            AttributeInterface::NO_LOCALE => [
                'many_entity_m' => [
                    [
                        'id' => $entity1->getId(),
                        'branch' => [$entity1->getId()],
                        'value' => 'ae1-bis',
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'value' => 'ae2',
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity1->getId(),
                    'branch' => [$entity1->getId()],
                    'value' => 'ae1-bis',
                ],
                'name_text_s' => 'Asset1',
            ],
            'en' => [
                'many_entity_m' => [
                    [
                        'id' => $entity1->getId(),
                        'branch' => [$entity1->getId()],
                        'synonyms' => [
                            'ae1en1-bis',
                            'ae1en2-bis',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2en1',
                            'ae2en2',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity1->getId(),
                    'branch' => [$entity1->getId()],
                    'synonyms' => [
                        'ae1en1-bis',
                        'ae1en2-bis',
                    ],
                ],
            ],
            'fr' => [
                'many_entity_m' => [
                    [
                        'id' => $entity1->getId(),
                        'branch' => [$entity1->getId()],
                        'synonyms' => [
                            'ae1fr1-bis',
                            'ae1fr2-bis',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2fr1',
                            'ae2fr2',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity1->getId(),
                    'branch' => [$entity1->getId()],
                    'synonyms' => [
                        'ae1fr1-bis',
                        'ae1fr2-bis',
                    ],
                ],
            ],
        ], $attrs);
        $this->assertSuggestions([
            ...$this->entitySuggestions($definitionSingle->getId(), $entity1->getId(), 'ae1-bis'),
            ...$this->entitySuggestions($definitionMany->getId(), $entity1->getId(), 'ae1-bis'),
            ...$this->entitySuggestions($definitionMany->getId(), $entity2->getId(), 'ae2'),
        ], [$definitionSingle->getId(), $definitionMany->getId()], $esClient, $asset->getId());

        // A first translation (new locale key) is propagated too
        $apiClient->request('PATCH', '/attribute-entities/'.$entity1->getId(), [
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'value' => 'ae1-bis',
                'synonyms' => [
                    'en' => ['ae1en1-bis', 'ae1en2-bis'],
                    'fr' => ['ae1fr1-bis', 'ae1fr2-bis'],
                ],
                'translations' => [
                    'fr' => 'ae1-fr',
                ],
            ],
        ]);
        $this->assertResponseIsSuccessful();
        self::waitForESIndex('asset');

        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId());
        $attrs = $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0];
        $this->assertSame('ae1-fr', $attrs['fr']['single_entity_s']['value']);
        $this->assertSuggestions([
            ...$this->entitySuggestions($definitionSingle->getId(), $entity1->getId(), 'ae1-bis', ['fr' => 'ae1-fr']),
            ...$this->entitySuggestions($definitionMany->getId(), $entity1->getId(), 'ae1-bis', ['fr' => 'ae1-fr']),
            ...$this->entitySuggestions($definitionMany->getId(), $entity2->getId(), 'ae2'),
        ], [$definitionSingle->getId(), $definitionMany->getId()], $esClient, $asset->getId());

        $em->clear();

        $apiClient->request('PUT', '/attribute-entities/'.$entity2->getId().'/merge', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'ids' => [
                    $entity1->getId(),
                ],
            ],
        ]);
        $this->assertResponseIsSuccessful();

        self::waitForESIndex('asset');
        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId());

        $attrs = $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0];
        $this->assertEquals([
            AttributeInterface::NO_LOCALE => [
                'many_entity_m' => [
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'value' => 'ae2',
                        'synonyms' => [
                            'ae1-bis',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'value' => 'ae2',
                        'synonyms' => [
                            'ae1-bis',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity2->getId(),
                    'branch' => [$entity2->getId()],
                    'value' => 'ae2',
                    'synonyms' => [
                        'ae1-bis',
                    ],
                ],
                'name_text_s' => 'Asset1',
            ],
            'en' => [
                'many_entity_m' => [
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2en1',
                            'ae2en2',
                            'ae1en1-bis',
                            'ae1en2-bis',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2en1',
                            'ae2en2',
                            'ae1en1-bis',
                            'ae1en2-bis',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity2->getId(),
                    'branch' => [$entity2->getId()],
                    'synonyms' => [
                        'ae2en1',
                        'ae2en2',
                        'ae1en1-bis',
                        'ae1en2-bis',
                    ],
                ],
            ],
            'fr' => [
                'many_entity_m' => [
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2fr1',
                            'ae2fr2',
                            'ae1-fr',
                            'ae1fr1-bis',
                            'ae1fr2-bis',
                        ],
                    ],
                    [
                        'id' => $entity2->getId(),
                        'branch' => [$entity2->getId()],
                        'synonyms' => [
                            'ae2fr1',
                            'ae2fr2',
                            'ae1-fr',
                            'ae1fr1-bis',
                            'ae1fr2-bis',
                        ],
                    ],
                ],
                'single_entity_s' => [
                    'id' => $entity2->getId(),
                    'branch' => [$entity2->getId()],
                    'synonyms' => [
                        'ae2fr1',
                        'ae2fr2',
                        'ae1-fr',
                        'ae1fr1-bis',
                        'ae1fr2-bis',
                    ],
                ],
            ],
        ], $attrs);
        // The merged entity leaves no duplicate, and its translation is not carried over
        $this->assertSuggestions([
            ...$this->entitySuggestions($definitionSingle->getId(), $entity2->getId(), 'ae2'),
            ...$this->entitySuggestions($definitionMany->getId(), $entity2->getId(), 'ae2'),
        ], [$definitionSingle->getId(), $definitionMany->getId()], $esClient, $asset->getId());

        $em->clear();

        $apiClient->request('DELETE', '/attribute-entities/'.$entity2->getId(), [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
        ]);
        $this->assertResponseIsSuccessful();

        self::waitForESIndex('asset');
        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId());

        $attrs = $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0];
        $this->assertArrayNotHasKey('single_entity_s', $attrs[AttributeInterface::NO_LOCALE]);
        $this->assertSame([], $attrs[AttributeInterface::NO_LOCALE]['many_entity_m']);
        $this->assertSuggestions([], [$definitionSingle->getId(), $definitionMany->getId()], $esClient, $asset->getId());
    }

    public function testAttributeEntityListClear(): void
    {
        $em = self::getEntityManager();

        $list = new EntityList();
        $list->setName('list2');
        $list->setWorkspace($this->getOrCreateDefaultWorkspace());
        $em->persist($list);

        $entity = new AttributeEntity();
        $entity->setList($list);
        $entity->setValue('ae3');
        $entity->setTranslations([
            'fr' => 'ae3-fr',
        ]);
        $em->persist($entity);

        $definition = $this->createAttributeDefinition([
            'name' => 'Cleared',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'no_flush' => true,
        ]);

        $asset = $this->createAsset([
            'name' => 'Asset2',
            'attributes' => [
                [
                    'definition' => $definition,
                    'value' => $entity->getId(),
                ],
            ],
        ]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $esClient = self::getService(ElasticSearchClient::class);
        $assetIndexName = $esClient->getIndexName('asset');
        $attrs = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId())->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0];
        $this->assertSame('ae3', $attrs[AttributeInterface::NO_LOCALE]['cleared_entity_s']['value']);
        $this->assertSame('ae3-fr', $attrs['fr']['cleared_entity_s']['value']);
        $this->assertSuggestions(
            $this->entitySuggestions($definition->getId(), $entity->getId(), 'ae3', ['fr' => 'ae3-fr']),
            [$definition->getId()],
            $esClient,
            $asset->getId(),
        );

        $apiClient = static::createClient();
        $apiClient->request('POST', '/entity-lists/'.$list->getId().'/clear', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
        ]);
        $this->assertResponseIsSuccessful();

        self::waitForESIndex('asset');
        $attrs = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId())->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0];
        $this->assertArrayNotHasKey('cleared_entity_s', $attrs[AttributeInterface::NO_LOCALE]);
        $this->assertArrayNotHasKey('cleared_entity_s', $attrs['fr'] ?? []);
        $this->assertSuggestions([], [$definition->getId()], $esClient, $asset->getId());
    }

    public function testAttributeEntityUpdateOnlyTouchesReferencingAssets(): void
    {
        $em = self::getEntityManager();

        $list = new EntityList();
        $list->setName('list3');
        $list->setWorkspace($this->getOrCreateDefaultWorkspace());
        $em->persist($list);

        $entity = new AttributeEntity();
        $entity->setList($list);
        $entity->setValue('ae4');
        $em->persist($entity);

        $definition = $this->createAttributeDefinition([
            'name' => 'Renamed',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'no_flush' => true,
        ]);

        $asset = $this->createAsset([
            'name' => 'Referencing',
            'attributes' => [
                [
                    'definition' => $definition,
                    'value' => $entity->getId(),
                ],
            ],
        ]);
        // Same workspace, without the entity
        $otherAsset = $this->createAsset([
            'name' => 'Other',
        ]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $esClient = self::getService(ElasticSearchClient::class);
        $assetIndexName = $esClient->getIndexName('asset');
        $getSeqNo = fn (string $assetId): int => $esClient->request($assetIndexName.'/_search?seq_no_primary_term=true&q=_id:'.$assetId)
            ->asArray()['hits']['hits'][0]['_seq_no'];
        $otherSeqNo = $getSeqNo($otherAsset->getId());

        $apiClient = static::createClient();
        $apiClient->request('PATCH', '/attribute-entities/'.$entity->getId(), [
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'value' => 'ae4-bis',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        self::waitForESIndex('asset');

        $this->assertSuggestions(
            $this->entitySuggestions($definition->getId(), $entity->getId(), 'ae4-bis'),
            [$definition->getId()],
            $esClient,
            $asset->getId(),
        );
        $this->assertSame($otherSeqNo, $getSeqNo($otherAsset->getId()), 'An asset without the entity must not be rewritten');
    }

    public function testAttributeEntityStatusChangeReindexesAssets(): void
    {
        $em = self::getEntityManager();

        $list = new EntityList();
        $list->setName('list5');
        $list->setWorkspace($this->getOrCreateDefaultWorkspace());
        $em->persist($list);

        $entity = new AttributeEntity();
        $entity->setList($list);
        $entity->setValue('ae5');
        $entity->setStatus(AttributeEntity::STATUS_PENDING);
        $em->persist($entity);

        $definition = $this->createAttributeDefinition([
            'name' => 'Moderated',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'no_flush' => true,
        ]);

        $asset = $this->createAsset([
            'name' => 'Moderated asset',
            'attributes' => [
                [
                    'definition' => $definition,
                    'value' => $entity->getId(),
                ],
            ],
        ]);
        $otherAsset = $this->createAsset([
            'name' => 'Other',
        ]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $esClient = self::getService(ElasticSearchClient::class);
        $assetIndexName = $esClient->getIndexName('asset');
        $getAttrs = fn (): array => $esClient->request($assetIndexName.'/_search?q=_id:'.$asset->getId())
            ->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0] ?? [];
        $getSeqNo = fn (string $assetId): int => $esClient->request($assetIndexName.'/_search?seq_no_primary_term=true&q=_id:'.$assetId)
            ->asArray()['hits']['hits'][0]['_seq_no'];

        $this->assertArrayNotHasKey('moderated_entity_s', $getAttrs()[AttributeInterface::NO_LOCALE] ?? []);
        $this->assertSuggestions([], [$definition->getId()], $esClient, $asset->getId());
        $otherSeqNo = $getSeqNo($otherAsset->getId());

        $patchStatus = function (int $status) use ($entity): void {
            static::createClient()->request('PATCH', '/attribute-entities/'.$entity->getId(), [
                'headers' => [
                    'Content-Type' => 'application/merge-patch+json',
                    'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
                ],
                'json' => [
                    'status' => $status,
                ],
            ]);
            $this->assertResponseIsSuccessful();
            self::waitForESIndex('asset');
        };

        $patchStatus(AttributeEntity::STATUS_APPROVED);
        $field = $getAttrs()[AttributeInterface::NO_LOCALE]['moderated_entity_s'] ?? null;
        $this->assertIsArray($field);
        $this->assertSame($entity->getId(), $field['id']);
        $this->assertSame('ae5', $field['value']);
        $this->assertSuggestions(
            $this->entitySuggestions($definition->getId(), $entity->getId(), 'ae5'),
            [$definition->getId()],
            $esClient,
            $asset->getId(),
        );

        $patchStatus(AttributeEntity::STATUS_REJECTED);
        $this->assertArrayNotHasKey('moderated_entity_s', $getAttrs()[AttributeInterface::NO_LOCALE] ?? []);
        $this->assertSuggestions([], [$definition->getId()], $esClient, $asset->getId());
        $this->assertSame($otherSeqNo, $getSeqNo($otherAsset->getId()), 'An asset without the entity must not be rewritten');
    }

    /**
     * @param list<array<string, mixed>> $expected
     * @param string[]                   $definitionIds the definitions to compare, the other ones (the asset name) being ignored
     */
    private function assertSuggestions(array $expected, array $definitionIds, ElasticSearchClient $esClient, string $assetId): void
    {
        $response = $esClient->request($esClient->getIndexName('asset').'/_search?q=_id:'.$assetId);
        $suggestions = array_filter(
            $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::SUGGESTIONS_FIELD] ?? [],
            fn (array $suggestion): bool => in_array($suggestion['definitionId'], $definitionIds, true),
        );

        $sort = function (array $suggestions): array {
            usort($suggestions, fn (array $a, array $b): int => [$a['definitionId'], $a['locale'], $a['value']] <=> [$b['definitionId'], $b['locale'], $b['value']]);

            return $suggestions;
        };

        $this->assertEquals($sort($expected), $sort($suggestions));
    }

    /**
     * Expected suggestion entries of an entity: one per locale of the test workspace
     * (enabled: fr, en, de; fallback: en) plus the untranslated one.
     *
     * @param array<string, string> $translations
     *
     * @return list<array{definitionId: string, entityId: string, locale: string, value: string}>
     */
    private function entitySuggestions(string $definitionId, string $entityId, string $value, array $translations = []): array
    {
        return array_map(fn (string $locale): array => [
            'definitionId' => $definitionId,
            'entityId' => $entityId,
            'locale' => $locale,
            'value' => $translations[$locale] ?? $value,
        ], ['fr', 'en', 'de', AttributeInterface::NO_LOCALE]);
    }

    public function testAttributeEntityDelete(): void
    {
        $em = self::getEntityManager();

        $workspace = $this->getOrCreateDefaultWorkspace();
        $em->persist($workspace);

        $list = new EntityList();
        $list->setName('list1');
        $list->setWorkspace($workspace);
        $em->persist($list);

        $entity1 = new AttributeEntity();
        $entity1->setList($list);
        $entity1->setValue('ae1');
        $entity1->setSynonyms([
            'en' => ['ae1en1', 'ae1en2'],
            'fr' => ['ae1fr1', 'ae1fr2'],
        ]);
        $em->persist($entity1);

        $entity2 = new AttributeEntity();
        $entity2->setList($list);
        $entity2->setValue('ae2');
        $entity2->setSynonyms([
            'en' => ['ae2en1', 'ae2en2'],
            'fr' => ['ae2fr1', 'ae2fr2'],
        ]);
        $em->persist($entity2);

        $definitionSingle = $this->createAttributeDefinition([
            'name' => 'Single',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'no_flush' => true,
        ]);

        $definitionMany = $this->createAttributeDefinition([
            'name' => 'Many',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'multiple' => true,
            'no_flush' => true,
        ]);

        $asset = $this->createAsset([
            'name' => 'Asset1',
            'attributes' => [
                [
                    'definition' => $definitionSingle,
                    'value' => $entity1->getId(),
                    'position' => 0,
                ],
                [
                    'definition' => $definitionMany,
                    'value' => $entity1->getId(),
                    'position' => 1,
                ],
                [
                    'definition' => $definitionMany,
                    'value' => $entity2->getId(),
                    'position' => 2,
                ],
            ],
        ]);
        // An asset referencing only the entity to delete
        $asset2 = $this->createAsset([
            'name' => 'Asset2',
            'attributes' => [
                [
                    'definition' => $definitionSingle,
                    'value' => $entity1->getId(),
                    'position' => 0,
                ],
            ],
        ]);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');

        $esClient = self::getService(ElasticSearchClient::class);
        $assetIndexName = $esClient->getIndexName('asset');
        $entity1Id = $entity1->getId();
        $entity2Id = $entity2->getId();
        $assetId = $asset->getId();
        $asset2Id = $asset2->getId();
        $entityDefinitionIds = [$definitionSingle->getId(), $definitionMany->getId()];

        $searchByEntity = fn (string $entityId): array => array_map(
            fn (array $hit): string => $hit['_id'],
            $esClient->request($assetIndexName.'/_search', [
                'query' => [
                    'bool' => [
                        'should' => [
                            ['term' => ['attrs._.single_entity_s.id' => $entityId]],
                            ['term' => ['attrs._.many_entity_m.id' => $entityId]],
                        ],
                    ],
                ],
            ])->asArray()['hits']['hits']
        );

        $entity1Hits = $searchByEntity($entity1Id);
        sort($entity1Hits);
        $expectedHits = [$assetId, $asset2Id];
        sort($expectedHits);
        $this->assertEquals($expectedHits, $entity1Hits);

        $em->clear();

        $apiClient = static::createClient();
        $apiClient->request('DELETE', '/attribute-entities/'.$entity1Id, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
        ]);
        $this->assertResponseStatusCodeSame(204);

        self::waitForESIndex('asset');

        $this->assertNull($em->find(AttributeEntity::class, $entity1Id));
        $this->assertNotNull($em->find(AttributeEntity::class, $entity2Id));

        // Attributes referencing the deleted entity are removed from the database
        $remainingValues = array_map(
            fn (Attribute $attribute): string => $attribute->getValue(),
            $em->getRepository(Attribute::class)->findBy(['asset' => $assetId, 'definition' => $entityDefinitionIds])
        );
        $this->assertEquals([$entity2Id], $remainingValues);
        $this->assertEmpty($em->getRepository(Attribute::class)->findBy(['asset' => $asset2Id, 'definition' => $entityDefinitionIds]));

        // The deleted entity no longer matches any asset
        $this->assertEmpty($searchByEntity($entity1Id));
        $this->assertEquals([$assetId], $searchByEntity($entity2Id));

        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$assetId);
        $this->assertEquals([
            AttributeInterface::NO_LOCALE => [
                'many_entity_m' => [
                    [
                        'id' => $entity2Id,
                        'branch' => [$entity2Id],
                        'value' => 'ae2',
                    ],
                ],
                'name_text_s' => 'Asset1',
            ],
            'en' => [
                'many_entity_m' => [
                    [
                        'id' => $entity2Id,
                        'branch' => [$entity2Id],
                        'synonyms' => [
                            'ae2en1',
                            'ae2en2',
                        ],
                    ],
                ],
            ],
            'fr' => [
                'many_entity_m' => [
                    [
                        'id' => $entity2Id,
                        'branch' => [$entity2Id],
                        'synonyms' => [
                            'ae2fr1',
                            'ae2fr2',
                        ],
                    ],
                ],
            ],
        ], $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0]);

        $response = $esClient->request($assetIndexName.'/_search?q=_id:'.$asset2Id);
        $this->assertEquals([
            AttributeInterface::NO_LOCALE => [
                'name_text_s' => 'Asset2',
            ],
            'en' => [],
            'fr' => [],
        ], $response->asArray()['hits']['hits'][0]['_source'][AttributeInterface::ATTRIBUTES_FIELD][0]);
    }
}
