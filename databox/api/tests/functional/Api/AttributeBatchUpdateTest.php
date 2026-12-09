<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Asset;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

class AttributeBatchUpdateTest extends AbstractDataboxTestCase
{
    public function testAttributesBatchUpdateWithInvalidValue(): void
    {
        $this->batchAction([
            [
                'name' => 'Keywords',
                'value' => 'Foo',
            ],
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAttributesBatchUpdateWithNoAction(): void
    {
        $this->batchAction([]);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testAttributesBatchUpdateWithInvalidAttributeName(): void
    {
        $this->batchAction([
            [
                'name' => 'Undefined',
                'value' => 'Foo',
            ],
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAttributesBatchUpdateWithInvalidAttributeId(): void
    {
        $this->batchAction([
            [
                'id' => '123',
                'value' => 'Foo',
            ],
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * @param list<array<string, mixed>>                        $actions
     * @param array<string, array<string, string|list<string>>> $expectedAssets
     */
    #[DataProvider('getCases')]
    public function testAttributesBatchUpdateOK(array $actions, array $expectedAssets): void
    {
        $response = $this->batchAction($actions);
        $this->assertEquals('null', $response->getContent());
        $this->assertResponseStatusCodeSame(200);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ($expectedAssets as $key => $expectedValues) {
            ksort($expectedValues);
            $attrAssertions = [];
            foreach ($expectedValues as $name => $value) {
                if (!is_array($value)) {
                    $value = [$value];
                }
                foreach ($value as $v) {
                    $attrAssertions[] = [
                        'definition' => [
                            'name' => $name,
                        ],
                        'value' => $v,
                    ];
                }
            }

            $asset = $em->getRepository(Asset::class)->findOneBy([
                'key' => $key,
            ]);
            static::createClient()->request('GET', '/assets/'.$asset->getId(), [
                'headers' => [
                    'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
                ],
            ]);

            $this->assertJsonContains([
                '@type' => 'asset',
                'attributes' => $attrAssertions,
            ]);
        }

        $this->assertResponseIsSuccessful();
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    private function batchAction(array $actions): ResponseInterface
    {
        self::enableFixtures();
        $client = static::createClient();

        $em = static::getContainer()->get(EntityManagerInterface::class);

        $workspaceId = $em->getRepository(Workspace::class)->findOneBy([
            'slug' => 'test-workspace',
        ])->getId();

        $assetsIds = array_map(fn (array $r): string => $r['id'], $em->getRepository(Asset::class)->createQueryBuilder('a')
            ->select('a.id')
            ->andWhere('a.key IS NOT NULL')
            ->andWhere('a.workspace = :ws')
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->getScalarResult());

        return $client->request('POST', '/attributes/batch-update', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
            'json' => [
                'workspaceId' => $workspaceId,
                'actions' => $actions,
                'assets' => $assetsIds,
            ],
        ]);
    }

    /**
     * @return list<array{list<array<string, mixed>>, array<string, array<string, string|list<string>>>}>
     */
    public static function getCases(): array
    {
        return [
            [
                [
                    [
                        'name' => 'description',
                        'value' => 'Foo bar',
                    ],
                    [
                        'name' => 'keywords',
                        'value' => ['This is KW #1'],
                    ],
                ], [
                    'foo' => ['Description' => 'Foo bar', 'Keywords' => ['This is KW #1']],
                    'bar' => ['Description' => 'Foo bar', 'Keywords' => ['This is KW #1']],
                ],
            ],
        ];
    }
}
