<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use ApiPlatform\Test\Client;
use App\Elasticsearch\AQL\AQLToESQuery;
use App\Tests\Functional\AbstractSearchTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The collections of a condition are loaded with their ancestors in a number of queries
 * that does not grow with the list.
 */
class CollectionConditionQueryCountTest extends AbstractSearchTestCase
{
    public function testQueriesDoNotGrowWithTheCollectionsOfACondition(): void
    {
        $workspace = $this->createWorkspace([
            'ownerId' => KeycloakClientTestMock::USER_UID,
            'no_flush' => true,
        ]);
        // Owned by the user: the voter grants them without reaching the ACL.
        $root = $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Root',
            'ownerId' => KeycloakClientTestMock::USER_UID,
            'no_flush' => true,
        ]);
        $leafIds = [];
        for ($i = 0; $i < 10; ++$i) {
            // A parent of its own for each leaf: the ancestors to load grow with the leaves.
            $parent = $this->createCollection([
                'workspace' => $workspace,
                'name' => 'Parent '.$i,
                'ownerId' => KeycloakClientTestMock::USER_UID,
                'parent' => $root,
                'no_flush' => true,
            ]);
            $leafIds[] = $this->createCollection([
                'workspace' => $workspace,
                'name' => 'Leaf '.$i,
                'ownerId' => KeycloakClientTestMock::USER_UID,
                'parent' => $parent,
                'no_flush' => true,
            ])->getId();
        }
        self::getEntityManager()->flush();

        $client = static::createClient();

        // The first request of the kernel runs queries of its own
        $this->countQueries($client, $leafIds);

        $small = $this->countQueries($client, array_slice($leafIds, 0, 2));
        $large = $this->countQueries($client, $leafIds);

        $this->assertSame($small, $large, sprintf('2 collections: %d queries, 10 collections: %d queries', $small, $large));
    }

    public function testConditionListIsLimited(): void
    {
        $ids = array_map(
            static fn (int $i): string => sprintf('fa4d6a1a-0000-4000-8000-%012d', $i),
            range(1, AQLToESQuery::MAX_LIST_VALUES + 1),
        );

        $response = $this->search(static::createClient(), $ids);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString(
            sprintf('A list of values is limited to %d items', AQLToESQuery::MAX_LIST_VALUES),
            (string) ($response->toArray(false)['detail'] ?? ''),
        );
    }

    /**
     * @param string[] $collectionIds
     */
    private function countQueries(Client $client, array $collectionIds): int
    {
        self::getEntityManager()->clear();
        $client->enableProfiler();
        $this->search($client, $collectionIds);
        $this->assertResponseIsSuccessful();

        /** @var DoctrineDataCollector $collector */
        $collector = $client->getProfile()->getCollector('db');

        return $collector->getQueryCount();
    }

    /**
     * @param string[] $collectionIds
     */
    private function search(Client $client, array $collectionIds): ResponseInterface
    {
        return $client->request('GET', '/assets', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
            'query' => [
                'conditions' => [sprintf('@collection IN (%s)', implode(', ', array_map(
                    static fn (string $id): string => sprintf('"%s"', $id),
                    $collectionIds,
                )))],
            ],
        ]);
    }
}
