<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Tests\Functional\AbstractSearchTestCase;
use Elastica\Document;
use Ramsey\Uuid\Uuid;

class SuggestionSearchTest extends AbstractSearchTestCase
{
    private static function releaseIndex(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        self::waitForESIndex('collection');
    }

    public function testAttributeValuesAreSuggestedOncePerDefinition(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $keywords = $this->createSuggestedDefinition($workspace, 'Keywords', ['multiple' => true]);
        $city = $this->createSuggestedDefinition($workspace, 'City');
        $notSuggested = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Comment',
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Party',
            'public' => true,
            'attributes' => [
                ['definition' => $keywords, 'value' => 'Paris'],
                ['definition' => $keywords, 'value' => 'Lyon'],
                ['definition' => $city, 'value' => 'Paris'],
                ['definition' => $notSuggested, 'value' => 'Parade'],
            ],
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Second',
            'public' => true,
            'attributes' => [
                ['definition' => $keywords, 'value' => 'Paris'],
                ['definition' => $keywords, 'value' => 'Parc'],
            ],
            'no_flush' => true,
        ]);
        // Not visible to anonymous users
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Private',
            'attributes' => [
                ['definition' => $keywords, 'value' => 'Parme'],
            ],
            'no_flush' => true,
        ]);
        $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Parking',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $suggestions = $this->suggest('par');

        $items = array_map(fn (array $suggestion): array => [$suggestion['t'], $suggestion['name']], $suggestions);
        // The value shared by the most assets comes first
        $this->assertSame([$keywords->getId(), 'Paris'], $items[0]);
        // Attribute values come before the collection names (an asset has no name of its own)
        $this->assertSame([
            ['collection', 'Parking'],
        ], array_slice($items, 3));

        $this->assertSame(self::sorted([
            [$keywords->getId(), 'Paris'],
            [$keywords->getId(), 'Parc'],
            [$city->getId(), 'Paris'],
        ]), self::sorted(array_slice($items, 0, 3)));

        foreach ($suggestions as $suggestion) {
            $this->assertStringContainsString('[hl]', $suggestion['hl'], $suggestion['name'].' should be highlighted');
            $this->assertSame($suggestion['name'], preg_replace('#\[/?hl]#', '', $suggestion['hl']));
            // Non-translatable definitions are not localized
            $this->assertArrayNotHasKey('locale', $suggestion);
        }
        $this->assertSame('Keywords', $suggestions[0]['tName']);
    }

    /**
     * Neither the collections in the trash, nor the documents granting more than the database
     * (stale index), nor the documents of purged collections.
     */
    public function testOnlyReadableCollectionNamesAreSuggested(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $parking = $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Parking',
            'public' => true,
            'no_flush' => true,
        ]);
        $trashed = $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Parasol',
            'public' => true,
            'no_flush' => true,
        ]);
        $secret = $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Paradise',
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $this->assertSame(['Parasol', 'Parking'], $this->suggestedCollectionNames('par'));

        $trashed->setDeletedAt(new \DateTimeImmutable());
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $index = self::$documentIndices['collection'];
        $data = $index->getDocument($secret->getId())->getData();
        $data['privacy'] = WorkspaceItemPrivacyInterface::PUBLIC;
        $index->addDocument(new Document($secret->getId(), $data));
        $orphanId = Uuid::uuid4()->toString();
        $data = $index->getDocument($parking->getId())->getData();
        $data['name'] = $data['suggestion'] = 'Parachute';
        $data['id'] = $orphanId;
        $index->addDocument(new Document($orphanId, $data));
        self::waitForESIndex('collection');

        $this->assertSame(['Parking'], $this->suggestedCollectionNames('par'));
        $this->assertSame(['Paradise', 'Parking'], $this->suggestedCollectionNames('par', [
            'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
        ]));
    }

    public function testAttributeDefinitionPermissionsAreApplied(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $restrictedPolicy = $this->createAttributePolicy([
            'workspace' => $workspace,
            'name' => 'Restricted',
            'public' => false,
            'no_flush' => true,
        ]);
        $restricted = $this->createSuggestedDefinition($workspace, 'Restricted', ['policy' => $restrictedPolicy]);
        $open = $this->createSuggestedDefinition($workspace, 'Open');
        $this->getEntityManager()->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Asset',
            'public' => true,
            'attributes' => [
                ['definition' => $restricted, 'value' => 'Paradise'],
                ['definition' => $open, 'value' => 'Parasol'],
            ],
        ]);
        self::releaseIndex();

        $suggestions = $this->suggest('par');

        $this->assertSame([
            [$open->getId(), 'Parasol', 'Open'],
        ], array_map(fn (array $suggestion): array => [$suggestion['t'], $suggestion['name'], $suggestion['tName']], $suggestions));
    }

    public function testTranslatableValuesFollowTheDataLocale(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $city = $this->createSuggestedDefinition($workspace, 'City', [
            'translatable' => true,
            'multiple' => true,
        ]);
        $plain = $this->createSuggestedDefinition($workspace, 'Plain');
        $this->getEntityManager()->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Asset',
            'public' => true,
            'attributes' => [
                ['definition' => $city, 'locale' => 'fr', 'value' => 'Paris'],
                ['definition' => $city, 'locale' => 'en', 'value' => 'Parliament'],
                ['definition' => $city, 'locale' => 'de', 'value' => 'Parkplatz'],
                ['definition' => $city, 'value' => 'Parc'],
                ['definition' => $plain, 'value' => 'Parade'],
            ],
        ]);
        self::releaseIndex();

        // The values of the user locale plus the untranslated ones; non-translatable definitions are not localized
        $this->assertSame(self::sorted([
            [$city->getId(), 'Paris', 'fr'],
            [$city->getId(), 'Parc', 'fr'],
            [$plain->getId(), 'Parade', null],
        ]), $this->suggestedValues('par', ['X-Data-Locale' => 'fr']));

        $expectedEn = self::sorted([
            [$city->getId(), 'Parliament', 'en'],
            [$city->getId(), 'Parc', 'en'],
            [$plain->getId(), 'Parade', null],
        ]);
        $this->assertSame($expectedEn, $this->suggestedValues('par', ['X-Data-Locale' => 'en']));
        // Without a usable locale, the workspace fallback locale (en) applies
        $this->assertSame($expectedEn, $this->suggestedValues('par'));
        $this->assertSame($expectedEn, $this->suggestedValues('par', ['X-Data-Locale' => 'it']));
    }

    public function testEntityLabelsAreSuggestedInTheDataLocale(): void
    {
        $em = $this->getEntityManager();
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $list = new EntityList();
        $list->setName('Places');
        $list->setWorkspace($workspace);
        $em->persist($list);
        $parliament = $this->createEntity($list, 'Parliament', ['fr' => 'Parlement']);
        $parc = $this->createEntity($list, 'Parc');
        $zoo = $this->createEntity($list, 'Zoo', ['fr' => 'Parc zoologique']);
        $place = $this->createSuggestedDefinition($workspace, 'Place', [
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'multiple' => true,
        ]);
        $em->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Asset',
            'public' => true,
            'attributes' => [
                ['definition' => $place, 'value' => $parliament->getId()],
                ['definition' => $place, 'value' => $parc->getId()],
                ['definition' => $place, 'value' => $zoo->getId()],
            ],
        ]);
        self::releaseIndex();

        // One label per entity: its translation for the user locale, or its base label
        $this->assertSame(self::sorted([
            [$place->getId(), 'Parlement', 'fr'],
            [$place->getId(), 'Parc', 'fr'],
            [$place->getId(), 'Parc zoologique', 'fr'],
        ]), $this->suggestedValues('par', ['X-Data-Locale' => 'fr']));
        $this->assertSame(self::sorted([
            [$place->getId(), 'Parliament', 'en'],
            [$place->getId(), 'Parc', 'en'],
        ]), $this->suggestedValues('par', ['X-Data-Locale' => 'en']));
    }

    public function testScopedToADefinitionOnlyItsValuesAreSuggested(): void
    {
        $em = $this->getEntityManager();
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $restrictedPolicy = $this->createAttributePolicy([
            'workspace' => $workspace,
            'name' => 'Restricted',
            'public' => false,
            'no_flush' => true,
        ]);
        $keywords = $this->createSuggestedDefinition($workspace, 'Keywords', ['multiple' => true]);
        // Suggestions disabled: still listed when explicitly scoped
        $city = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'City',
            'no_flush' => true,
        ]);
        $restricted = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Restricted',
            'policy' => $restrictedPolicy,
            'no_flush' => true,
        ]);
        $list = new EntityList();
        $list->setName('Places');
        $list->setWorkspace($workspace);
        $em->persist($list);
        $parc = $this->createEntity($list, 'Parc');
        $parliament = $this->createEntity($list, 'Parliament');
        $place = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Place',
            'type' => EntityAttributeType::getName(),
            'list' => $list,
            'multiple' => true,
            'no_flush' => true,
        ]);
        $em->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Party',
            'public' => true,
            'attributes' => [
                ['definition' => $keywords, 'value' => 'Paris'],
                ['definition' => $city, 'value' => 'Paris'],
                ['definition' => $restricted, 'value' => 'Paradise'],
                ['definition' => $place, 'value' => $parc->getId()],
                ['definition' => $place, 'value' => $parliament->getId()],
            ],
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Second',
            'public' => true,
            'attributes' => [
                ['definition' => $city, 'value' => 'Parade'],
            ],
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Third',
            'public' => true,
            'attributes' => [
                ['definition' => $city, 'value' => 'Lyon'],
            ],
            'no_flush' => true,
        ]);
        $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Parking',
            'public' => true,
            'no_flush' => true,
        ]);
        $em->flush();
        self::releaseIndex();

        $scoped = fn (string $query, AttributeDefinition|string $definition): array => $this->suggest($query, [], [
            'definition' => $definition instanceof AttributeDefinition ? $definition->getId() : $definition,
        ]);

        // Only the values of the definition: no other definition, no asset or collection name
        $suggestions = $scoped('par', $city);
        $this->assertSame(self::sorted([
            [$city->getId(), 'Parade', 'City'],
            [$city->getId(), 'Paris', 'City'],
        ]), self::sorted(array_map(fn (array $s): array => [$s['t'], $s['name'], $s['tName']], $suggestions)));
        foreach ($suggestions as $suggestion) {
            $this->assertStringContainsString('[hl]', $suggestion['hl']);
            $this->assertArrayNotHasKey('entityId', $suggestion);
        }

        // An empty query lists the values
        $this->assertSame(['Lyon', 'Parade', 'Paris'], self::sorted(array_column($scoped('', $city), 'name')));

        // Entities carry their ID
        $this->assertSame(self::sorted([
            ['Parc', $parc->getId()],
            ['Parliament', $parliament->getId()],
        ]), self::sorted(array_map(fn (array $s): array => [$s['name'], $s['entityId']], $scoped('par', $place))));

        $this->assertSame([], $scoped('par', $restricted));
        $this->assertSame([], $scoped('par', 'unknown'));

        // Several definitions at once (the same attribute across workspaces)
        $this->assertSame(self::sorted([
            [$city->getId(), 'Parade'],
            [$city->getId(), 'Paris'],
            [$keywords->getId(), 'Paris'],
        ]), self::sorted(array_map(
            fn (array $s): array => [$s['t'], $s['name']],
            $scoped('par', $city->getId().','.$keywords->getId().',unknown'),
        )));
    }

    public function testPopularTermsAreTheMostFrequentVisibleValues(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $keywords = $this->createSuggestedDefinition($workspace, 'Keywords', ['multiple' => true]);
        $city = $this->createSuggestedDefinition($workspace, 'City');
        $notSuggested = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Comment',
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        foreach ([
            ['Sea', 'Lyon', 'Nice'],
            ['Sea', 'Sun', 'Nice'],
            ['Sea', 'Sun', 'Nice'],
        ] as $i => [$keyword1, $keyword2, $cityValue]) {
            $this->createAsset([
                'workspace' => $workspace,
                'name' => 'Asset '.$i,
                'public' => true,
                'attributes' => [
                    ['definition' => $keywords, 'value' => $keyword1],
                    ['definition' => $keywords, 'value' => $keyword2],
                    ['definition' => $city, 'value' => $cityValue],
                    ['definition' => $notSuggested, 'value' => 'Never'],
                ],
                'no_flush' => true,
            ]);
        }
        // Not visible to anonymous users
        foreach (range(1, 4) as $i) {
            $this->createAsset([
                'workspace' => $workspace,
                'name' => 'Private '.$i,
                'attributes' => [
                    ['definition' => $keywords, 'value' => 'Secret'],
                ],
                'no_flush' => true,
            ]);
        }
        $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Sea',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $popular = $this->popularTerms();
        $items = array_map(fn (array $suggestion): array => [$suggestion['t'], $suggestion['name']], $popular);

        // The values held by the most assets first; no collection name
        $this->assertSame(self::sorted([
            [$keywords->getId(), 'Sea'],
            [$city->getId(), 'Nice'],
        ]), self::sorted(array_slice($items, 0, 2)));
        $this->assertSame([[$keywords->getId(), 'Sun'], [$keywords->getId(), 'Lyon']], array_slice($items, 2));
        $this->assertSame('Keywords', $popular[2]['tName']);

        $this->assertContains(
            [$keywords->getId(), 'Secret'],
            array_map(fn (array $suggestion): array => [$suggestion['t'], $suggestion['name']], $this->popularTerms([
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ])),
        );
    }

    public function testNoPopularTermsWithoutSuggestedDefinition(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $comment = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Comment',
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Asset',
            'public' => true,
            'attributes' => [
                ['definition' => $comment, 'value' => 'Never'],
            ],
        ]);
        self::releaseIndex();

        $this->assertSame([], $this->popularTerms());
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<array<string, mixed>>
     */
    private function popularTerms(array $headers = []): array
    {
        $response = self::createClient()->request('GET', '/assets/popular-terms', [
            'headers' => $headers,
        ]);

        return $this->getDataFromResponse($response, 200)['member'];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createSuggestedDefinition(Workspace $workspace, string $name, array $options = []): AttributeDefinition
    {
        $definition = $this->createAttributeDefinition(array_merge([
            'workspace' => $workspace,
            'name' => $name,
            'no_flush' => true,
        ], $options));
        $definition->setSuggest(true);

        return $definition;
    }

    /**
     * @param array<string, string> $translations
     */
    private function createEntity(EntityList $list, string $value, array $translations = []): AttributeEntity
    {
        $entity = new AttributeEntity();
        $entity->setList($list);
        $entity->setValue($value);
        if (!empty($translations)) {
            $entity->setTranslations($translations);
        }
        $this->getEntityManager()->persist($entity);

        return $entity;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $params
     *
     * @return list<array<string, mixed>>
     */
    private function suggest(string $query, array $headers = [], array $params = []): array
    {
        $client = self::createClient();
        $response = $client->request('GET', '/assets/suggest', [
            'query' => ['query' => $query] + $params,
            'headers' => $headers,
        ]);

        return $this->getDataFromResponse($response, 200)['member'];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return string[] the suggested collection names, sorted
     */
    private function suggestedCollectionNames(string $query, array $headers = []): array
    {
        $names = array_column(array_filter(
            $this->suggest($query, $headers),
            fn (array $suggestion): bool => 'collection' === $suggestion['t'],
        ), 'name');
        sort($names);

        return $names;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<array{0: string, 1: string, 2: ?string}> [definition ID, value, locale] of the attribute suggestions, sorted
     */
    private function suggestedValues(string $query, array $headers = []): array
    {
        $suggestions = array_filter(
            $this->suggest($query, $headers),
            fn (array $suggestion): bool => !in_array($suggestion['t'], ['asset', 'collection'], true),
        );

        return self::sorted(array_map(
            fn (array $suggestion): array => [$suggestion['t'], $suggestion['name'], $suggestion['locale'] ?? null],
            $suggestions,
        ));
    }

    /**
     * @template T
     *
     * @param array<T> $values
     *
     * @return list<T>
     */
    private static function sorted(array $values): array
    {
        $values = array_values($values);
        sort($values);

        return $values;
    }
}
