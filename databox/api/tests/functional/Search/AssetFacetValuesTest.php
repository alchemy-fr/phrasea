<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Entity\Core\AssetPolicy\AssetPolicyUser;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Workspace;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Tests\Functional\AbstractSearchTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use App\Tests\Functional\Api\Attribute\Hierarchy\GeographyHierarchyTrait;

/**
 * GET /assets/facet-values searches among all the values of a facet, beyond the ones it lists.
 */
final class AssetFacetValuesTest extends AbstractSearchTestCase
{
    use AttributeApiTestTrait;
    use GeographyHierarchyTrait;

    private const string OWNER = self::ADMIN;

    private Workspace $workspace;

    private function setUpWorkspace(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['public' => true, 'ownerId' => self::OWNER]);
        $this->addUserOnWorkspace(self::USER, $this->workspace->getId());
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createFacet(string $slug, array $options = []): AttributeDefinition
    {
        return $this->createAttributeDefinition([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'facet_enabled' => true,
            ...$options,
        ]);
    }

    /**
     * @param list<string> $values
     */
    private function createAssetWith(AttributeDefinition $definition, array $values, ?string $name = null, ?string $collectionId = null): void
    {
        $this->createAsset([
            'workspace' => $this->workspace,
            'name' => $name,
            'public' => true,
            'collectionId' => $collectionId,
            'attributes' => array_map(static fn (string $value, int $position): array => [
                'definition' => $definition,
                'value' => $value,
                'position' => $position,
            ], $values, array_keys($values)),
            'no_flush' => true,
        ]);
    }

    private function index(): void
    {
        self::getEntityManager()->flush();
        self::populateSearchIndices();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function request(array $query, int $expectedCode = 200, string $userId = self::USER): array
    {
        $response = $this->api('GET', '/assets/facet-values', $userId, options: ['query' => $query]);
        $this->assertSame($expectedCode, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray(false);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, int> count by label
     */
    private function find(string $facet, string $search, array $query = [], string $userId = self::USER): array
    {
        $counts = [];
        foreach ($this->request(['facet' => $facet, 'search' => $search, ...$query], userId: $userId)['buckets'] as $bucket) {
            $counts[\is_array($bucket['key']) ? $bucket['key']['label'] : $bucket['key']] = $bucket['doc_count'];
        }

        return $counts;
    }

    public function testFindsATextValueBeyondTheOnesOfTheFacet(): void
    {
        $this->setUpWorkspace();
        $season = $this->createFacet('season', ['multiple' => true]);
        $this->createAssetWith($season, array_map(static fn (int $i): string => sprintf('Common %02d', $i), range(1, 60)));
        $this->createAssetWith($season, array_map(static fn (int $i): string => sprintf('Common %02d', $i), range(1, 60)));
        $this->createAssetWith($season, ['Bel Été (2019)']);
        $this->index();

        $facet = $this->api('GET', '/assets', self::USER, options: ['query' => ['facets' => 'true']])->toArray()['facets']['season_text_m'];
        $this->assertCount(20, $facet['buckets']);
        $this->assertNotContains('Bel Été (2019)', array_column($facet['buckets'], 'key'));

        foreach (['été', 'ETE', 'Bel é', '(2019)'] as $search) {
            $this->assertSame(['Bel Été (2019)' => 1], $this->find('season_text_m', $search), $search);
        }
        $this->assertSame([], $this->find('season_text_m', '.*'));

        $data = $this->request(['facet' => 'season_text_m', 'search' => 'common']);
        $this->assertCount(50, $data['buckets']);
        $this->assertTrue($data['hasMore']);
        $this->assertSame(['key' => 'Common 01', 'doc_count' => 2], $data['buckets'][0]);

        $data = $this->request(['facet' => 'season_text_m', 'search' => 'common 1']);
        $this->assertCount(10, $data['buckets']);
        $this->assertFalse($data['hasMore']);
    }

    public function testAppliesTheSearchToTheCounts(): void
    {
        $this->setUpWorkspace();
        $color = $this->createFacet('color', ['type' => KeywordAttributeType::NAME]);
        $year = $this->createFacet('year', ['type' => NumberAttributeType::NAME]);
        $collection = $this->createCollection(['workspace' => $this->workspace, 'public' => true, 'name' => 'Reds']);
        $this->createAssetWith($color, ['Dark red'], 'First', $collection->getId());
        $this->createAssetWith($color, ['Dark red'], 'Second');
        $this->createAssetWith($color, ['Light red'], 'Third');
        $this->createAssetWith($year, ['2019']);
        $this->createAssetWith($year, ['1920']);
        $this->index();

        $this->assertSame(['Dark red' => 2, 'Light red' => 1], $this->find('color_keyword_s', 'red'));
        $this->assertSame(['Dark red' => 1], $this->find('color_keyword_s', 'red', ['parents' => [$collection->getId()]]));
        $this->assertSame(['Dark red' => 2], $this->find('color_keyword_s', 'red', ['conditions' => ['color = "Dark red"']]));
        $this->assertSame(['Light red' => 1], $this->find('color_keyword_s', 'red', ['query' => 'Third']));

        // Values without text field are matched on their label
        $this->assertSame([2019 => 1], $this->find('year_number_s', '019'));
        $this->assertSame(['My workspace' => 5], $this->find('@workspace', 'WORK'));
        $this->assertSame([], $this->find('@workspace', 'other'));
    }

    public function testFindsTheEntitiesOfABranch(): void
    {
        $this->setUpWorkspace();
        $this->createGeography();
        $this->e['italie']->setTranslations(['de' => 'Italien', 'en' => 'Italy']);
        $place = $this->createFacet('place', ['type' => EntityAttributeType::NAME, 'list' => $this->geo, 'multiple' => true]);
        $this->createAssetWith($place, [$this->e['paris']->getId(), $this->e['tours']->getId()]);
        $this->createAssetWith($place, [$this->e['france']->getId()]);
        $this->createAssetWith($place, [$this->e['rome']->getId()]);
        $this->createAssetWith($place, [$this->e['rvh_tours']->getId()]);
        $this->index();

        $data = $this->request(['facet' => 'place_entity_m', 'search' => 'par']);
        $this->assertFalse($data['hasMore']);
        $this->assertCount(1, $data['buckets']);
        $this->assertSame(1, $data['buckets'][0]['doc_count']);
        $key = $data['buckets'][0]['key'];
        $this->assertSame($this->e['paris']->getId(), $key['value']);
        $this->assertSame('Paris', $key['label']);
        $this->assertSame(['Monde', 'Europe', 'France', 'Île-de-France'], $key['item']['path']);

        // The asset holding two values of the branch counts once
        $this->assertSame(['France' => 3, 'Île-de-France' => 1], $this->find('place_entity_m', 'FRANCE'));
        $this->assertSame(['Île-de-France' => 1], $this->find('place_entity_m', 'ile'));

        $street = $this->request(['facet' => 'place_entity_m', 'search' => 'victor hu'])['buckets'];
        $this->assertCount(1, $street);
        // Without the placeholder above the street
        $this->assertSame(['Monde', 'Europe', 'France', 'Indre-et-Loire', 'Tours'], $street[0]['key']['item']['path']);

        // By a label of another language than the displayed one
        $this->assertSame([$this->e['italie']->getId()], array_map(
            static fn (array $bucket): string => $bucket['key']['value'],
            $this->request(['facet' => 'place_entity_m', 'search' => 'italien'])['buckets'],
        ));
        $this->assertSame([], $this->find('place_entity_m', 'belgique'));
        $this->assertSame([], $this->find('place_entity_m', '—'));

        // The facet itself carries no path
        $facet = $this->api('GET', '/assets', self::USER, options: ['query' => ['facets' => 'true']])->toArray()['facets']['place_entity_m'];
        $this->assertArrayNotHasKey('path', $facet['buckets'][0]['key']['item']);
    }

    public function testChangingATranslationIndexesTheEntityAgain(): void
    {
        $this->setUpWorkspace();
        $this->createGeography();
        $place = $this->createFacet('place', ['type' => EntityAttributeType::NAME, 'list' => $this->geo]);
        $this->createAssetWith($place, [$this->e['rome']->getId()]);
        $this->index();
        $this->assertSame([], $this->find('place_entity_s', 'urbs'));

        $this->api('PATCH', '/attribute-entities/'.$this->e['rome']->getId(), self::OWNER, ['translations' => ['de' => 'Urbs aeterna']]);
        $this->assertResponseIsSuccessful();
        self::waitForESIndex('attribute_entity');
        self::waitForESIndex('asset');

        $this->assertCount(1, $this->find('place_entity_s', 'urbs'));
    }

    public function testFindsTheCollectionsByName(): void
    {
        $this->setUpWorkspace();
        $root = $this->createCollection(['workspace' => $this->workspace, 'name' => 'Archives', 'public' => true]);
        $child = $this->createCollection([
            'workspace' => $this->workspace,
            'name' => 'Été 2019',
            'public' => true,
            'parent' => $root,
            'translations' => ['name' => ['de' => 'Sommer 2019']],
        ]);
        $private = $this->createCollection(['workspace' => $this->workspace, 'name' => 'Private', 'ownerId' => self::OWNER]);
        $orphan = $this->createCollection(['workspace' => $this->workspace, 'name' => 'Orphan', 'public' => true, 'parent' => $private]);
        foreach ([$root, $child, $child, $private, $orphan] as $collection) {
            $this->createAsset(['workspace' => $this->workspace, 'public' => true, 'collectionId' => $collection->getId()]);
        }
        $this->index();

        $this->assertSame(['Archives' => 3], $this->find('@collection', 'arch'));
        $this->assertSame(['Archives / Été 2019' => 2], $this->find('@collection', 'ete'));
        $this->assertSame(['Archives / Été 2019' => 2], $this->find('@collection', 'sommer'));
        $this->assertSame([], $this->find('@collection', 'private'));
        $this->assertSame(['Private' => 2], $this->find('@collection', 'private', userId: self::OWNER));
        // Not the syntax of the search bar
        $this->assertSame([], $this->find('@collection', 'in:all'));

        $items = static function (array $buckets): array {
            $items = [];
            foreach ($buckets as $bucket) {
                $items[$bucket['key']['label']] = $bucket['key']['item'];
            }
            ksort($items);

            return $items;
        };
        $expected = [
            'Archives' => ['id' => $root->getId(), 'name' => 'Archives', 'parentId' => null],
            'Archives / Été 2019' => ['id' => $child->getId(), 'name' => 'Été 2019', 'parentId' => $root->getId()],
            // Its parent is not readable
            'Orphan' => ['id' => $orphan->getId(), 'name' => 'Orphan', 'parentId' => null],
        ];
        $facet = $this->api('GET', '/assets', self::USER, options: ['query' => ['facets' => 'true']])->toArray()['facets']['@collection'];
        $this->assertSame($expected, $items($facet['buckets']));
        $this->assertSame(['Orphan' => $expected['Orphan']], $items($this->request(['facet' => '@collection', 'search' => 'orph'])['buckets']));
    }

    public function testDoesNotRevealTheValuesHiddenByAPolicy(): void
    {
        $this->setUpWorkspace();
        $title = $this->createFacet('ptitle');
        $secret = $this->createCollection(['workspace' => $this->workspace, 'public' => true, 'name' => 'Secret']);
        $this->createAssetWith($title, ['Value hidden'], collectionId: $secret->getId());
        $this->createAssetWith($title, ['Value shown']);

        $policy = new AssetPolicy();
        $policy->setWorkspace($this->workspace);
        $policy->setOwnerId(self::OWNER);
        $policy->setName('Hide');
        $policy->setConditions([['field' => 'collection', 'operator' => '=', 'value' => $secret->getId()]]);
        $policy->setActions([['action' => AssetPolicyManager::ACTION_HIDE_ATTRIBUTE, 'definitionId' => $title->getId()]]);
        $user = new AssetPolicyUser();
        $user->setPolicy($policy);
        $user->setUserType(AssetPolicyUser::TYPE_USER);
        $user->setUserId(self::USER);
        $policy->getUsers()->add($user);
        self::getEntityManager()->persist($policy);
        $this->index();

        $this->assertSame(['Value shown' => 1], $this->find('ptitle_text_s', 'value'));
        $this->assertSame(['Value hidden' => 1, 'Value shown' => 1], $this->find('ptitle_text_s', 'value', userId: self::OTHER));
    }

    public function testRefusesTheFacetsAndTextsThatCannotBeSearchedWithTheSameAnswer(): void
    {
        $this->setUpWorkspace();
        $this->createFacet('title2');
        $this->createFacet('nofacet', ['facet_enabled' => false]);
        $this->createFacet('flag', ['type' => BooleanAttributeType::NAME]);
        $this->createFacet('day', ['type' => DateAttributeType::NAME]);
        $restricted = $this->createFacet('restricted', ['policy' => $this->createAttributePolicy(['name' => 'Restricted', 'public' => false])]);
        $this->createAssetWith($restricted, ['Value']);
        $this->index();

        $this->assertSame([], $this->find('title2_text_s', 'x'));

        $messages = [];
        foreach ([
            ['title2_text_s', ''],
            ['title2_text_s', '  '],
            ['title2_text_s', str_repeat('x', 51)],
            ['title2_text_s', str_repeat('a', 50)],
            ['unknown_text_s', 'x'],
            ['@unknown', 'x'],
            ['@filename', 'x'],
            ['nofacet_text_s', 'x'],
            ['restricted_text_s', 'x'],
            ['flag_boolean_s', 'x'],
            ['day_date_s', 'x'],
            ['@createdAt', 'x'],
            ['@hasSource', 'x'],
        ] as [$facet, $search]) {
            $messages[] = $this->request(['facet' => $facet, 'search' => $search], 400)['detail'];
        }
        $this->assertCount(1, array_unique($messages));
    }

    public function testAnswersNothingWithoutAnyWorkspace(): void
    {
        $this->createWorkspace(['ownerId' => self::OWNER]);

        $this->assertSame(['buckets' => [], 'hasMore' => false], $this->request(['facet' => '@collection', 'search' => 'x'], userId: self::OTHER));
    }
}
