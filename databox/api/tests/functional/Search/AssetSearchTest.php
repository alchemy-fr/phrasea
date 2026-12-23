<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Attribute\Type\DateTimeAttributeType;
use App\Elasticsearch\AssetSearch;
use App\Tests\Functional\AbstractSearchTestCase;
use FOS\ElasticaBundle\Event\PostElasticaRequestEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class AssetSearchTest extends AbstractSearchTestCase
{
    public function testAssetSearchInPublicWorkspace(): void
    {
        $workspace = $this->createWorkspace([
            'no_acl' => true,
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'public' => true,
            'workspace' => $workspace,
        ]);
        self::releaseIndex();

        $client = self::createClient();
        $response = $client->request('GET', '/assets');
        $data = $this->getDataFromResponse($response, 200)['member'];
        $this->assertCount(1, $data);
    }

    public function testAssetSearchInPrivateWorkspace(): void
    {
        $workspace = $this->createWorkspace([
            'no_acl' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'public' => true,
            'workspace' => $workspace,
        ]);
        self::releaseIndex();

        $client = self::createClient();
        $response = $client->request('GET', '/assets');

        $data = $this->getDataFromResponse($response, 200)['member'];
        $this->assertCount(0, $data);
    }

    public function testLocalizedQuery(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $textDefinition = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Description',
            'translatable' => true,
            'no_flush' => true,
        ]);
        $multiValuedDefinition = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Keywords',
            'translatable' => true,
            'multiple' => true,
            'no_flush' => true,
        ]);
        $dateDefinition = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Date',
            'type' => DateTimeAttributeType::getName(),
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'FR',
            'public' => true,
            'attributes' => [
                [
                    'definition' => $textDefinition,
                    'locale' => 'fr',
                    'value' => 'The suis Phraseanet',
                ],
                [
                    'definition' => $multiValuedDefinition,
                    'locale' => 'fr',
                    'value' => 'avion',
                ],
                [
                    'definition' => $multiValuedDefinition,
                    'locale' => 'fr',
                    'value' => 'ananas',
                ],
                [
                    'definition' => $dateDefinition,
                    'value' => new \DateTimeImmutable('2021-11-29T13:15:19'),
                ],
            ],
            'no_flush' => true,
        ]);

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'EN',
            'public' => true,
            'attributes' => [
                [
                    'definition' => $textDefinition,
                    'locale' => 'en',
                    'value' => 'The suis Phraseanet Phraseanet',
                ],
                [
                    'definition' => $multiValuedDefinition,
                    'locale' => 'en',
                    'value' => 'plane',
                ],
                [
                    'definition' => $multiValuedDefinition,
                    'locale' => 'en',
                    'value' => 'pineapple',
                ],
                [
                    'definition' => $dateDefinition,
                    'value' => new \DateTimeImmutable('2009-05-19T13:15:19'),
                ],
            ],
            'no_flush' => true,
        ]);

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'AR',
            'public' => true,
            'attributes' => [
                [
                    'definition' => $textDefinition,
                    'locale' => 'ar',
                    'value' => 'أنا سمة عربية',
                ],
                [
                    'definition' => $multiValuedDefinition,
                    'locale' => 'ar',
                    'value' => 'مطار',
                ],
                [
                    'definition' => $multiValuedDefinition,
                    'locale' => 'ar',
                    'value' => 'أناناس',
                ],
                [
                    'definition' => $dateDefinition,
                    'value' => new \DateTimeImmutable('2008-07-12'),
                ],
            ],
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        foreach ($this->getSearchCases() as $args) {
            $this->assertSearchResults(...$args);
        }
    }

    /**
     * Only the attribute fields the query searches are highlighted, not every mapped field, and
     * without fuzziness: a word only found by approximation is not highlighted.
     */
    public function testQueryHighlightsTheMatchedAttributes(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $description = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Description',
            'no_flush' => true,
        ]);
        $keywords = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Keywords',
            'translatable' => true,
            'multiple' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lake',
            'public' => true,
            'attributes' => [
                ['definition' => $description, 'value' => 'Lac de Genève'],
                ['definition' => $keywords, 'locale' => 'fr', 'value' => 'avion'],
                ['definition' => $keywords, 'locale' => 'fr', 'value' => 'ananas'],
            ],
        ]);
        self::releaseIndex();

        $highlights = function (string $queryString): array {
            $data = $this->getDataFromResponse(self::createClient()->request('GET', '/assets', [
                'query' => ['query' => $queryString],
            ]), 200);

            $highlightedFields = array_keys($data['debug:es']['query']['highlight']['fields']);
            $this->assertContains('name', $highlightedFields);
            $this->assertNotContains('attrs.*', $highlightedFields);

            $this->assertCount(1, $data['member']);
            $highlights = [];
            foreach ($data['member'][0]['attributes'] as $attribute) {
                if (null !== ($attribute['highlight'] ?? null)) {
                    $highlights[$attribute['value']] = $attribute['highlight'];
                }
            }

            return $highlights;
        };

        $this->assertSame(['Lac de Genève' => 'Lac de [hl]Genève[/hl]'], $highlights('genève'));
        $this->assertSame(['ananas' => '[hl]ananas[/hl]'], $highlights('ananas'));
        $this->assertSame([], $highlights('genevo'));
    }

    private static function releaseIndex(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
    }

    /**
     * @return list<array{0: string, 1: list<string>}>
     */
    public function getSearchCases(): array
    {
        return [
            ['Phraseanet', ['EN', 'FR']],
            ['phraseanet', ['EN', 'FR']],
            ['the', ['FR']],
            ['suis', ['EN']],
            ['2009', ['EN']],
            ['2021', ['FR']],
            ['عربية', ['AR']],
            ['2008', ['AR']],
            ['2020', []],
            ['ananas', ['FR']],
            ['pineappl', ['EN']],
            ['أناناس', ['AR']],
        ];
    }

    /**
     * An attribute definition holding no value at all has no leaf in the ES mapping,
     * because those leaves are only created by dynamic templates once a document
     * actually carries a value. Sorting on it used to make Elasticsearch reject the
     * whole query ("No mapping found for [attrs._.city_text_s.raw] in order to sort on").
     */
    public function testSortOnDefinitionWithoutAnyValue(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'City',
            'sortable' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lonely',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $this->assertSortedNames(['city_text_s' => 'asc'], ['Lonely']);
    }

    /**
     * Same as above for a multi-valued definition: the leaf is suffixed "_m",
     * which is the exact field of the reported error (attrs._.city_text_m.raw).
     */
    public function testSortOnMultipleDefinitionWithoutAnyValue(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'City',
            'multiple' => true,
            'sortable' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lonely',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $this->assertSortedNames(['city_text_m' => 'asc'], ['Lonely']);
    }

    public function testSortOnDefinitionWithValuesStillOrders(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $city = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'City',
            'sortable' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        foreach ([
            'PARIS' => 'Paris',
            'AMSTERDAM' => 'Amsterdam',
        ] as $name => $value) {
            $this->createAsset([
                'workspace' => $workspace,
                'name' => $name,
                'public' => true,
                'attributes' => [
                    [
                        'definition' => $city,
                        'value' => $value,
                    ],
                ],
                'no_flush' => true,
            ]);
        }
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $this->assertSortedNames(['city_text_s' => 'asc'], ['AMSTERDAM', 'PARIS']);
        $this->assertSortedNames(['city_text_s' => 'desc'], ['PARIS', 'AMSTERDAM']);
    }

    /**
     * Built-in fields are root index properties and must keep a bare sort clause:
     * Elasticsearch rejects any option (such as unmapped_type) on a "_score" sort.
     */
    public function testSortOnBuiltInField(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lonely',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        foreach ($this->getBuiltInSortCases() as [$field, $way]) {
            $this->assertSortedNames([$field => $way], ['Lonely']);
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function getBuiltInSortCases(): array
    {
        return [
            ['@score', 'desc'],
            ['@createdAt', 'desc'],
            ['@createdAt', 'asc'],
        ];
    }

    public function testSortOnNeverDefinedAttributeSlug(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lonely',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        // Same answer as for an attribute the user cannot read: no existence oracle
        $client = self::createClient();
        $client->request('GET', '/assets', ['query' => ['order' => ['ghost_text_s' => 'asc']]]);
        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * The order of the assets would reveal the values of an attribute the user cannot read.
     */
    public function testSortOnUnreadableAttributeIsRejected(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $city = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'City',
            'sortable' => true,
            'no_flush' => true,
        ]);
        $privatePolicy = $this->createAttributePolicy([
            'workspace' => $workspace,
            'name' => 'Private',
            'public' => false,
            'no_flush' => true,
        ]);
        $salary = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Salary',
            'policy' => $privatePolicy,
            'sortable' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        foreach ([
            'PARIS' => ['Paris', 'b'],
            'AMSTERDAM' => ['Amsterdam', 'a'],
        ] as $name => [$cityValue, $salaryValue]) {
            $this->createAsset([
                'workspace' => $workspace,
                'name' => $name,
                'public' => true,
                'attributes' => [
                    [
                        'definition' => $city,
                        'value' => $cityValue,
                    ],
                    [
                        'definition' => $salary,
                        'value' => $salaryValue,
                    ],
                ],
                'no_flush' => true,
            ]);
        }
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $client = self::createClient();
        $client->request('GET', '/assets', ['query' => ['order' => ['salary_text_s' => 'asc']]]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('not allowed to read', $client->getResponse()->getContent(false));

        $this->assertSortedNames(['city_text_s' => 'desc'], ['PARIS', 'AMSTERDAM']);

        $this->grantUserOnObject(KeycloakClientTestMock::USER_UID, $privatePolicy, PermissionInterface::VIEW);
        $response = $client->request('GET', '/assets', [
            'query' => ['order' => ['salary_text_s' => 'desc']],
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);
        $this->assertSame(['PARIS', 'AMSTERDAM'], array_column($this->getDataFromResponse($response, 200)['member'], 'name'));
    }

    public function testSortOnNonSortableBuiltInIsRejected(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lonely',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $client = self::createClient();
        foreach (['@id', '@rendition'] as $field) {
            $client->request('GET', '/assets', ['query' => ['order' => [$field => 'asc']]]);
            $this->assertResponseStatusCodeSame(400, sprintf('Sort on "%s" must be rejected', $field));
        }
    }

    /**
     * Definitions sharing a key share the same ES field: the key is sortable
     * as soon as one of them is.
     */
    public function testSortOnNonSortableDefinitionIsRejected(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'City',
            'no_flush' => true,
        ]);
        $this->createAsset([
            'workspace' => $workspace,
            'name' => 'Lonely',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $client = self::createClient();
        $client->request('GET', '/assets', ['query' => ['order' => ['city_text_s' => 'asc']]]);
        $this->assertResponseStatusCodeSame(400);

        $otherWorkspace = $this->createWorkspace([
            'slug' => 'other-workspace',
            'public' => true,
            'no_flush' => true,
        ]);
        $this->createAttributeDefinition([
            'workspace' => $otherWorkspace,
            'name' => 'City',
            'sortable' => true,
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        $this->assertSortedNames(['city_text_s' => 'asc'], ['Lonely']);
    }

    public function testUndeclaredParametersAreIgnoredAndAnInvalidOrderIsRejected(): void
    {
        $workspace = $this->createWorkspace([
            'no_acl' => true,
            'public' => true,
            'no_flush' => true,
        ]);
        foreach (['A', 'B'] as $name) {
            $this->createAsset([
                'public' => true,
                'workspace' => $workspace,
                'name' => $name,
            ]);
        }
        self::releaseIndex();

        $client = self::createClient();
        $response = $client->request('GET', '/assets', ['query' => ['unknown' => '1', 'limit' => '1']]);
        $this->assertCount(1, $this->getDataFromResponse($response, 200)['member']);

        $client->request('GET', '/assets', ['query' => ['order' => 'foo']]);
        $this->assertResponseStatusCodeSame(400);

        $client->request('GET', '/assets', ['query' => ['order' => ['@createdAt' => 'sideways']]]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testFacetsAreLeftOutOnDemand(): void
    {
        $workspace = $this->createWorkspace([
            'no_acl' => true,
            'public' => true,
            'no_flush' => true,
        ]);
        foreach (['A', 'B'] as $name) {
            $this->createAsset([
                'public' => true,
                'workspace' => $workspace,
                'name' => $name,
            ]);
        }
        self::releaseIndex();

        $client = self::createClient();
        $withFacets = $this->getDataFromResponse($client->request('GET', '/assets', ['query' => ['facets' => 'true']]), 200);
        $this->assertSame([$workspace->getId()], array_column(array_column($withFacets['facets']['@workspace']['buckets'], 'key'), 'value'));
        $this->assertSame(2, $withFacets['facets']['@workspace']['buckets'][0]['doc_count']);
        $this->assertSame(0, $withFacets['facets']['@workspace']['missing_count']);

        $withoutFacets = $this->getDataFromResponse($client->request('GET', '/assets', ['query' => ['facets' => 'false']]), 200);
        $this->assertArrayNotHasKey('facets', $withoutFacets);
        $this->assertSame($withFacets['totalItems'], $withoutFacets['totalItems']);
        $this->assertSame(array_column($withFacets['member'], 'id'), array_column($withoutFacets['member'], 'id'));

        $byDefault = $this->getDataFromResponse($client->request('GET', '/assets'), 200);
        $this->assertEquals($withFacets['facets'], $byDefault['facets']);
    }

    public function testTheTotalIsNotCountedForACallerThatOnlyReadsThePage(): void
    {
        $workspace = $this->createWorkspace([
            'no_acl' => true,
            'public' => true,
            'no_flush' => true,
        ]);
        foreach (['A', 'B'] as $name) {
            $this->createAsset([
                'public' => true,
                'workspace' => $workspace,
                'name' => $name,
            ]);
        }
        self::releaseIndex();

        $requests = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            PostElasticaRequestEvent::class,
            static function () use (&$requests): void {
                ++$requests;
            },
        );
        /** @var AssetSearch $assetSearch */
        $assetSearch = self::getContainer()->get(AssetSearch::class);

        [$counted] = $assetSearch->search(null, []);
        $this->assertSame(2, $requests);
        $this->assertSame(2, $counted->getNbResults());

        $requests = 0;
        [$page] = $assetSearch->search(null, [], withTotal: false);
        $this->assertSame(1, $requests);
        $this->assertCount(2, [...$page]);

        $this->expectException(\LogicException::class);
        $page->getNbResults();
    }

    /**
     * The request of the hits does not count the matches: the total comes from the request of the
     * facets, or from a request of its own. Without words to search, the score does not order them.
     */
    public function testTheTotalIsCountedApartFromTheHits(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $description = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Description',
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        foreach (['Lake A', 'Lake B', 'Lake C'] as $name) {
            $this->createAsset([
                'public' => true,
                'workspace' => $workspace,
                'name' => $name,
                'attributes' => [
                    ['definition' => $description, 'value' => $name],
                ],
            ]);
        }
        self::releaseIndex();

        $client = self::createClient();
        foreach (['false', 'true'] as $facets) {
            $data = $this->getDataFromResponse($client->request('GET', '/assets', ['query' => ['limit' => 2, 'facets' => $facets]]), 200);
            $this->assertCount(2, $data['member']);
            $this->assertSame(3, $data['totalItems']);
            $this->assertSame(['createdAt' => 'DESC'], $data['debug:es']['query']['sort'][0]);
            $this->assertArrayNotHasKey('highlight', $data['debug:es']['query']);
        }

        $data = $this->getDataFromResponse($client->request('GET', '/assets', ['query' => ['limit' => 2, 'page' => 2, 'query' => 'lake']]), 200);
        $this->assertCount(1, $data['member']);
        $this->assertSame(3, $data['totalItems']);
        $query = $data['debug:es']['query'];
        $this->assertSame(['_score' => 'DESC', 'createdAt' => 'DESC'], $query['sort'][0]);
        // The access filters of the search are not matched again against the highlighted fields
        $this->assertArrayNotHasKey('filter', $query['highlight']['highlight_query']['bool']);
    }

    /**
     * @param array<string, string> $order
     * @param list<string|null>     $expectedNames
     */
    private function assertSortedNames(array $order, array $expectedNames): void
    {
        $client = self::createClient();
        $response = $client->request('GET', '/assets', [
            'query' => [
                'order' => $order,
            ],
        ]);

        $data = $this->getDataFromResponse($response, 200)['member'];

        $this->assertSame($expectedNames, array_map(
            fn (array $r): ?string => $r['name'] ?? null,
            $data
        ), sprintf('Invalid result order for sort %s', json_encode($order)));
    }

    /**
     * @param list<string> $expectedResults
     */
    private function assertSearchResults(string $queryString, array $expectedResults): void
    {
        $client = self::createClient();
        $response = $client->request('GET', '/assets', [
            'query' => [
                'query' => $queryString,
            ],
        ]);

        $getMessage = fn (string $m): string => sprintf('%s [case "%s", ["%s"]]',
            $m,
            $queryString,
            implode('", "', $expectedResults)
        );

        $data = $this->getDataFromResponse($response, 200)['member'];
        $this->assertSameSize($expectedResults, $data, $getMessage('Invalid result count'));
        foreach ($expectedResults as $expectedResult) {
            $r = array_shift($data);
            $this->assertEquals($expectedResult, $r['name'] ?? null, $getMessage('Invalid result order'));
        }
    }
}
