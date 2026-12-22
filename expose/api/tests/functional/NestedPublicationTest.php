<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;

class NestedPublicationTest extends AbstractExposeTestCase
{
    public function testCreateNestedPublicationOK(): void
    {
        $id = $this->createPublication([
            'ownerId' => KeycloakClientTestMock::ADMIN_UID,
        ])->getId();
        $response = $this->request(
            KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            'POST',
            '/publications',
            [
                'parent' => '/publications/'.$id,
                'title' => 'Sub Foo',
                'config' => [
                    'layout' => 'download',
                ],
            ]
        );
        $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertEquals('application/json', $response->headers->get('Content-Type'));

        $this->assertArrayHasKey('id', $json);
        $this->assertArrayHasKey('title', $json);
        $this->assertEquals('Sub Foo', $json['title']);
        $this->assertMatchesUuid($json['id']);
        $this->assertEquals(KeycloakClientTestMock::ADMIN_UID, $json['ownerId']);

        $this->assertArrayHasKey('parent', $json);
        $this->assertEquals($id, $json['parent']['id']);
        $this->assertArrayHasKey('title', $json['parent']);
        $this->assertEquals(KeycloakClientTestMock::ADMIN_UID, $json['parent']['ownerId']);
    }

    public function testNestedPublicationIsCorrectlyNormalizedWithDifferentAcceptHeaders(): void
    {
        $parentId = $this->createPublication(['no_flush' => true])->getId();
        $childId = $this->createPublication(['parent_id' => $parentId])->getId();
        $this->clearEmBeforeApiCall();

        foreach ([
            null,
            '*/*',
            'application/json',
            'application/ld+json',
        ] as $accept) {
            $response = $this->request(
                KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
                'GET',
                '/publications/'.$childId,
                [],
                [],
                ['HTTP_ACCEPT' => $accept]
            );
            $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertEquals(200, $response->getStatusCode());

            $this->assertArrayHasKey('parent', $json);
            $this->assertEquals($parentId, $json['parent']['id']);
            $this->assertArrayHasKey('id', $json);
            $this->assertArrayHasKey('title', $json);
            $this->assertEquals(true, $json['authorized']);
        }
    }

    public function testGetNestedOrderPublication(): void
    {
        $parentId = $this->createPublication([
            'title' => 'A',
            'no_flush' => true,
        ])->getId();
        $childId2 = $this->createPublication([
            'title' => 'A.B',
            'parent_id' => $parentId,
            'no_flush' => true,
        ])->getId();
        $childId = $this->createPublication([
            'title' => 'A.A',
            'parent_id' => $parentId,
        ])->getId();
        $this->clearEmBeforeApiCall();

        $response = $this->request(
            KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            'GET',
            '/publications/'.$parentId
        );
        $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('id', $json);
        $this->assertEquals($parentId, $json['id']);
        $this->assertArrayHasKey('title', $json);
        $this->assertArrayHasKey('children', $json);
        $this->assertCount(2, $json['children']);
        $this->assertEquals($childId, $json['children'][0]['id']);
        $this->assertArrayHasKey('title', $json['children'][0]);
        $this->assertEquals('A.A', $json['children'][0]['title']);
        $this->assertEquals($childId2, $json['children'][1]['id']);
        $this->assertArrayHasKey('title', $json['children'][1]);
        $this->assertEquals('A.B', $json['children'][1]['title']);

        // Test child
        $response = $this->request(
            KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            'GET',
            '/publications/'.$childId
        );
        $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('id', $json);
        $this->assertEquals($childId, $json['id']);
        $this->assertArrayHasKey('title', $json);
        $this->assertArrayHasKey('children', $json);
        $this->assertArrayHasKey('id', $json['parent']);
        $this->assertArrayHasKey('title', $json['parent']);
        $this->assertEquals($parentId, $json['parent']['id']);
    }

    public function testGetPublicationWithDisabledChild(): void
    {
        $parentId = $this->createPublication()->getId();
        $this->createPublication([
            'parent_id' => $parentId,
            'enabled' => false,
        ]);

        $response = $this->request(null, 'GET', '/publications/'.$parentId);
        if (200 !== $response->getStatusCode()) {
            dump($response->getContent());
        }
        $this->assertEquals(200, $response->getStatusCode());
        $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('id', $json);
        $this->assertEquals($parentId, $json['id']);
        $this->assertArrayHasKey('title', $json);
        $this->assertArrayHasKey('children', $json);
        $this->assertEmpty($json['children']);
    }

    public function testParentOfNestedPublicationListsItsSiblings(): void
    {
        $ids = [];
        $this->createTree(['A' => ['A.3' => [], 'A.1' => [], 'A.2' => ['A.2.1' => []]]], [], $ids);
        $this->createPublication([
            'title' => 'A.0',
            'parent_id' => $ids['A'],
            'enabled' => false,
        ]);
        $this->clearEmBeforeApiCall();

        foreach (['application/json', 'application/ld+json'] as $accept) {
            $response = $this->request(null, 'GET', '/publications/'.$ids['A.2'], [], [], ['HTTP_ACCEPT' => $accept]);
            $this->assertEquals(200, $response->getStatusCode());
            $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertEquals($ids['A'], $json['parent']['id']);
            $siblings = $json['parent']['children'];
            $this->assertCount(3, $siblings);
            $this->assertEquals($ids['A.1'], $siblings[0]['id']);
            $this->assertEquals('A.1', $siblings[0]['title']);
            // The requested publication is a circular reference
            $this->assertSame('/publications/'.$ids['A.2'], $siblings[1]);
            $this->assertEquals($ids['A.3'], $siblings[2]['id']);
            $this->assertEquals('A.3', $siblings[2]['title']);
        }
    }

    public function testDeleteWillRemoveChildren(): void
    {
        $tree = [
            'p1' => [
                'pA' => [],
                'pB' => [],
            ],
            'p2' => [
                'pC' => [],
            ],
        ];
        $ids = [];
        $this->createTree($tree, [], $ids);

        $response = $this->request(
            KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            'DELETE',
            '/publications/'.$ids['p1']
        );
        $this->assertEquals(204, $response->getStatusCode());
        $this->assertPublicationDoesNotExist($ids['p1']);
        $this->assertPublicationDoesNotExist($ids['pA']);
        $this->assertPublicationDoesNotExist($ids['pB']);
        $this->assertPublicationExists($ids['p2']);
        $this->assertPublicationExists($ids['pC']);
    }

    public function testListPublicationsWillDisplayOnlyRoot(): void
    {
        $tree = [
            'p1' => [
                'pA' => [],
                'pB' => [],
            ],
            'p2' => [
                'pC' => [],
            ],
        ];
        $ids = [];
        $this->createTree($tree, [], $ids);

        $response = $this->request(KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID), 'GET', '/publications');
        $json = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('application/json', $response->headers->get('Content-Type'));

        $this->assertCount(2, $json);
        $this->assertEquals('p1', $json[0]['title']);
        $this->assertEquals('p2', $json[1]['title']);
    }

    /**
     * @param array<string, array<mixed>> $tree    the children of each publication, by title
     * @param array<string, mixed>        $options
     * @param array<string, string>       $ids     the publication IDs, by title
     */
    private function createTree(array $tree, array $options, array &$ids, ?string $parentName = null): void
    {
        foreach ($tree as $pubName => $children) {
            $options['title'] = $pubName;
            if ($parentName) {
                $ids[$pubName] = $this->createPublication(array_merge($options, ['parent_id' => $ids[$parentName]]))->getId();
            } else {
                $ids[$pubName] = $this->createPublication($options)->getId();
            }

            $this->createTree($children, $options, $ids, $pubName);
        }
    }
}
