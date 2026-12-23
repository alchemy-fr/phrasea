<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use ApiPlatform\Test\Client;
use App\Attribute\Type\DateTimeAttributeType;
use App\Entity\Core\Asset;
use App\Tests\Functional\AbstractSearchTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;

/**
 * A page of assets shares between its assets what it normalizes (the attributes) and
 * what it loads (the permissions): each asset must come out as when it is served alone.
 */
class AssetPageSerializationTest extends AbstractSearchTestCase
{
    public function testAnAssetIsSerializedInAPageAsOnItsOwn(): void
    {
        $workspace = $this->createWorkspace([
            'public' => true,
            'no_flush' => true,
        ]);
        $description = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Description',
            'translatable' => true,
            'no_flush' => true,
        ]);
        $keywords = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Keywords',
            'multiple' => true,
            'no_flush' => true,
        ]);
        $date = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Date',
            'type' => DateTimeAttributeType::getName(),
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();

        foreach (['A', 'B', 'C', 'D'] as $i => $name) {
            $attributes = [
                ['definition' => $description, 'locale' => 'en', 'value' => 'Description of '.$name],
                ['definition' => $keywords, 'value' => 'shared', 'position' => 0],
                ['definition' => $keywords, 'value' => 'keyword '.$name, 'position' => 1],
            ];
            // An asset without all the definitions
            if ($i < 3) {
                $attributes[] = ['definition' => $date, 'value' => new \DateTimeImmutable(sprintf('2021-11-2%dT13:15:19', $i))];
            }
            $this->createAsset([
                'workspace' => $workspace,
                'name' => $name,
                'public' => true,
                'attributes' => $attributes,
                'no_flush' => true,
            ]);
        }
        $this->getEntityManager()->flush();
        self::releaseIndex();

        $client = self::createClient();
        foreach (['application/ld+json', 'application/json'] as $format) {
            $headers = ['Accept' => $format];
            $page = $this->getDataFromResponse($client->request('GET', '/assets', ['headers' => $headers]), 200);
            $members = $page['member'] ?? $page;
            $this->assertCount(4, $members);

            foreach ($members as $member) {
                $this->assertGreaterThanOrEqual(3, count($member['attributes']));
                $alone = $this->getDataFromResponse($client->request('GET', '/assets', [
                    'headers' => $headers,
                    'query' => ['ids' => [$member['id']]],
                ]), 200);
                $alone = $alone['member'] ?? $alone;

                $this->assertCount(1, $alone);
                $this->assertSame(
                    self::withoutBlankNodeIds($alone[0]),
                    self::withoutBlankNodeIds($member),
                    sprintf('Asset "%s" in %s', $member['name'] ?? $member['id'], $format),
                );
            }
        }
    }

    public function testThePermissionsOfAPageAreLoadedInAsManyQueriesAsForOneAsset(): void
    {
        $workspace = $this->createWorkspace([
            'ownerId' => KeycloakClientTestMock::ADMIN_UID,
            'no_acl' => true,
            'no_flush' => true,
        ]);
        $root = $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Root',
            'no_flush' => true,
        ]);
        $this->getEntityManager()->flush();
        $this->addUserOnWorkspace(KeycloakClientTestMock::USER_UID, $workspace->getId());
        // Read from the hierarchy: the voter climbs from the collection of each asset up to this one
        $this->grantUserOnObject(KeycloakClientTestMock::USER_UID, $root, PermissionInterface::VIEW);

        $assetIds = [];
        for ($i = 0; $i < 8; ++$i) {
            $parent = $this->createCollection([
                'workspace' => $workspace,
                'name' => 'Parent '.$i,
                'parent' => $root,
                'no_flush' => true,
            ]);
            $leaf = $this->createCollection([
                'workspace' => $workspace,
                'name' => 'Leaf '.$i,
                'parent' => $parent,
            ]);
            $assetIds[] = $this->createAsset([
                'workspace' => $workspace,
                'name' => 'Asset '.$i,
                'collectionId' => $leaf->getId(),
            ])->getId();
        }
        self::releaseIndex();

        $client = self::createClient();

        // The first request of the kernel runs queries of its own
        $this->countPermissionQueries($client, $assetIds);

        $one = $this->countPermissionQueries($client, array_slice($assetIds, 0, 1));
        $all = $this->countPermissionQueries($client, $assetIds);

        $this->assertSame($one, $all, sprintf('1 asset: %s, 8 assets: %s', json_encode($one), json_encode($all)));
    }

    /**
     * The identifier of an embedded object without IRI is drawn at each request.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function withoutBlankNodeIds(array $data): array
    {
        array_walk_recursive($data, static function (mixed &$value): void {
            if (is_string($value) && str_starts_with($value, '/.well-known/genid/')) {
                $value = '/.well-known/genid/';
            }
        });

        return $data;
    }

    private static function releaseIndex(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
    }

    /**
     * @param string[] $assetIds
     *
     * @return array{aces: int, collections: int}
     */
    private function countPermissionQueries(Client $client, array $assetIds): array
    {
        self::getEntityManager()->clear();
        $client->enableProfiler();
        $data = $this->getDataFromResponse($client->request('GET', '/assets', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
            'query' => ['ids' => $assetIds],
        ]), 200);
        $this->assertCount(count($assetIds), $data['member']);
        $this->assertSame(Asset::OBJECT_TYPE, $data['member'][0]['@type']);

        /** @var DoctrineDataCollector $collector */
        $collector = $client->getProfile()->getCollector('db');

        $counts = ['aces' => 0, 'collections' => 0];
        foreach ($collector->getQueries() as $connectionQueries) {
            foreach ($connectionQueries as $query) {
                if (1 === preg_match('/ FROM access_control_entry /i', $query['sql'])) {
                    ++$counts['aces'];
                } elseif (1 === preg_match('/ FROM collection /i', $query['sql'])) {
                    ++$counts['collections'];
                }
            }
        }

        return $counts;
    }
}
