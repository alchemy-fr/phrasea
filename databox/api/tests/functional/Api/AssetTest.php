<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\TestBundle\ApiTestCase as AlchemyApiTestCase;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Tests\Functional\AbstractSearchTestCase;

class AssetTest extends AbstractSearchTestCase
{
    public function testGetAssetCollection(): void
    {
        $limit = 10;
        self::enableFixtures();
        $response = static::createClient()->request('GET', '/assets?limit='.$limit, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@context' => '/contexts/asset',
            '@id' => '/assets',
            '@type' => 'Collection',
            'totalItems' => 62,
            'view' => [
                '@id' => '/assets?limit='.$limit.'&page=1',
                '@type' => 'PartialCollectionView',
                'first' => '/assets?limit='.$limit.'&page=1',
                'last' => '/assets?limit='.$limit.'&page=7',
                'next' => '/assets?limit='.$limit.'&page=2',
            ],
        ]);

        // Because test fixtures are automatically loaded between each test, you can assert on them
        $this->assertCount($limit, $response->toArray()['member']);

        // Asserts that the returned JSON is validated by the JSON Schema generated for this resource by API Platform
        // This generated JSON Schema is also used in the OpenAPI spec!
        $this->assertMatchesResourceCollectionJsonSchema(Asset::class);
    }

    public function testGetAssetCollectionProfiled(): void
    {
        self::enableFixtures();
        $response = static::createClient()->request('GET', '/assets?limit=2&profile=1', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $debug = $response->toArray()['debug:es'];
        $this->assertTrue($debug['query']['profile']);
        $this->assertNotEmpty($debug['profile']['shards']);
        $this->assertIsInt($debug['timings']['took']);
        $this->assertGreaterThan(0, $debug['timings']['es']);
        $this->assertGreaterThanOrEqual($debug['timings']['es'], $debug['timings']['search']);
    }

    public function testGetAssetCollectionWithClientScope(): void
    {
        $limit = 10;
        self::enableFixtures();
        $response = static::createClient()->request('GET', '/assets?limit='.$limit, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getClientCredentialJwt('asset:list asset:read'),
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@context' => '/contexts/asset',
            '@id' => '/assets',
            '@type' => 'Collection',
            'totalItems' => 62,
            'view' => [
                '@id' => '/assets?limit='.$limit.'&page=1',
                '@type' => 'PartialCollectionView',
                'first' => '/assets?limit='.$limit.'&page=1',
                'last' => '/assets?limit='.$limit.'&page=7',
                'next' => '/assets?limit='.$limit.'&page=2',
            ],
        ]);

        // Because test fixtures are automatically loaded between each test, you can assert on them
        $this->assertCount($limit, $response->toArray()['member']);

        // Asserts that the returned JSON is validated by the JSON Schema generated for this resource by API Platform
        // This generated JSON Schema is also used in the OpenAPI spec!
        $this->assertMatchesResourceCollectionJsonSchema(Asset::class);
    }

    public function testCreateAssetAndCopyByRef(): void
    {
        self::enableFixtures();

        $client = static::createClient();
        $response = $client->request('POST', '/assets', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'name' => 'Dummy asset',
                'workspace' => $this->findIriBy(Workspace::class, [
                    'slug' => 'test-workspace',
                ]),
                'extraMetadata' => [
                    'foo' => 'bar',
                ],
                'privacy' => WorkspaceItemPrivacyInterface::SECRET,
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@type' => 'asset',
            'name' => 'Dummy asset',
            'extraMetadata' => [
                'foo' => 'bar',
            ],
        ]);
        $data = $response->toArray();
        $this->assertMatchesRegularExpression('~^/assets/'.AlchemyApiTestCase::UUID_REGEX.'$~', $response->toArray()['@id']);
        $this->assertMatchesResourceItemJsonSchema(Asset::class);

        $client->request('POST', '/assets/copy', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'ids' => [$data['id']],
                'destination' => $this->findIriBy(Collection::class, [
                    'name' => 'Collection #1',
                ]),
                'byReference' => true,
                'extraMetadata' => [
                    'foo' => 'baz',
                ],
            ],
        ]);

        $this->assertResponseStatusCodeSame(204);

        $client->request('GET', '/assets/'.$data['id'], [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
        ])->toArray();

        $this->assertJsonContains([
            '@type' => 'asset',
            'name' => 'Dummy asset',
            'extraMetadata' => [
                'foo' => 'bar',
            ],
            'collections' => [
                [
                    'name' => 'Collection #1',
                    'relationExtraMetadata' => [
                        'foo' => 'baz',
                    ],
                ],
            ],
        ]);
    }

    public function testCreateAssetUpload(): void
    {
        self::enableFixtures();

        $client = static::createClient();

        $url = 'https://foo/dummy.pdf';
        $renditionUrl = 'https://foo/rendition.pdf';
        $response = $client->request('POST', '/assets', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'name' => 'Dummy asset',
                'workspace' => $this->findIriBy(Workspace::class, [
                    'slug' => 'test-workspace',
                ]),
                'sourceFile' => [
                    'url' => $url,
                    'originalName' => 'dummy.pdf',
                    'type' => 'application/pdf',
                    'isPrivate' => false,
                    'importFile' => false,
                ],
                'renditions' => [
                    [
                        'name' => 'main',
                        'substituted' => true,
                        'force' => true,
                        'sourceFile' => [
                            'url' => $renditionUrl,
                            'originalName' => 'rendition.pdf',
                            'type' => 'application/pdf',
                            'isPrivate' => false,
                            'importFile' => false,
                        ],
                    ],
                ],
                'extraMetadata' => [
                    'foo' => 'bar',
                ],
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@type' => 'asset',
            'name' => 'Dummy asset',
            'main' => [
                'file' => [
                    'url' => $renditionUrl,
                    'type' => 'application/pdf',
                ],
            ],
            'extraMetadata' => [
                'foo' => 'bar',
            ],
        ]);
        $data = $response->toArray();
        $this->assertMatchesRegularExpression('~^/assets/'.AlchemyApiTestCase::UUID_REGEX.'$~', $data['@id']);
        // The "main" definition of the fixtures is also the one used as source
        $this->assertSame($data['main']['id'], $data['source']['id']);
        $this->assertSame('dummy.pdf', self::getEntityManager()->find(Asset::class, $data['id'])->getSource()->getOriginalName());
    }

    public function testCreateAssetIsForbiddenWithoutWorkspace(): void
    {
        static::createClient()->request('POST', '/assets', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'name' => 'Invalid payload',
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testUpdateAsset(): void
    {
        self::enableFixtures();
        $client = static::createClient();
        // findIriBy allows to retrieve the IRI of an item by searching for some of its properties.
        // ISBN 9786644879585 has been generated by Alice when loading test fixtures.
        // Because Alice use a seeded pseudo-random number generator, we're sure that this ISBN will always be generated.
        $iri = $this->findIriBy(Asset::class, ['key' => 'foo']);

        $client->request('PATCH', $iri, [
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
            'json' => [
                'name' => 'updated name',
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains([
            '@id' => $iri,
            'name' => 'updated name',
        ]);
    }

    public function testDeleteAsset(): void
    {
        self::enableFixtures();
        $client = static::createClient();
        $iri = $this->findIriBy(Asset::class, ['key' => 'foo']);

        $client->request('DELETE', $iri, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull(
            // Through the container, you can access all your services from the tests, including the ORM, the mailer, remote API clients...
            static::getContainer()->get('doctrine')->getRepository(Asset::class)->findOneBy(['key' => 'foo'])
        );
    }
}
