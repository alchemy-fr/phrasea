<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\UserSpace;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Basket\Basket;
use App\Tests\Functional\AbstractSearchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * GET /baskets (served by Elasticsearch).
 * Ordering is covered by Search\BasketSearchTest.
 */
final class BasketListTest extends AbstractSearchTestCase
{
    use UserSpaceTestTrait;

    public function testListRequiresAuthentication(): void
    {
        $this->assertStatus(401, 'GET', '/baskets', null);
    }

    public function testArchivedBasketsAreExcludedByDefault(): void
    {
        $active = $this->createBasket(['name' => 'Active', 'ownerId' => self::USER]);
        $archived = $this->createArchivedBasket('Archived', self::USER);
        $this->reindex();

        $this->assertSame([$active->getId()], $this->memberIds($this->apiJson('GET', '/baskets', self::USER)));

        $this->assertSame(
            [$archived->getId()],
            $this->memberIds($this->apiJson('GET', '/baskets', self::USER, query: ['archived' => 'true']))
        );

        $this->assertSame(
            [$active->getId()],
            $this->memberIds($this->apiJson('GET', '/baskets', self::USER, query: ['archived' => 'false']))
        );

        $ids = $this->memberIds($this->apiJson('GET', '/baskets', self::USER, query: ['includeArchived' => 'true']));
        sort($ids);
        $expected = [$active->getId(), $archived->getId()];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function testArchivingThroughApiMovesBasketToArchivedList(): void
    {
        $basket = $this->createBasket(['name' => 'Soon archived', 'ownerId' => self::USER]);
        $this->reindex();
        $this->assertSame([$basket->getId()], $this->memberIds($this->apiJson('GET', '/baskets', self::USER)));

        $this->apiJson('POST', '/baskets/'.$basket->getId().'/archive', self::USER, []);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('basket');

        $this->assertSame([], $this->memberIds($this->apiJson('GET', '/baskets', self::USER)));
        $this->assertSame(
            [$basket->getId()],
            $this->memberIds($this->apiJson('GET', '/baskets', self::USER, query: ['archived' => 'true']))
        );

        $this->apiJson('POST', '/baskets/'.$basket->getId().'/unarchive', self::USER, []);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('basket');

        $this->assertSame([$basket->getId()], $this->memberIds($this->apiJson('GET', '/baskets', self::USER)));
    }

    public function testSharedBasketIsListedForGrantee(): void
    {
        $own = $this->createBasket(['name' => 'Own', 'ownerId' => self::OTHER]);
        $shared = $this->createBasket(['name' => 'Shared', 'ownerId' => self::USER]);
        $this->createBasket(['name' => 'Private', 'ownerId' => self::USER]);
        $this->grantUserOnObject(self::OTHER, $shared, PermissionInterface::VIEW);
        $this->reindex();

        $ids = $this->memberIds($this->apiJson('GET', '/baskets', self::OTHER));
        sort($ids);
        $expected = [$own->getId(), $shared->getId()];
        sort($expected);
        $this->assertSame($expected, $ids);

        $shared = array_values(array_filter(
            $this->members($this->apiJson('GET', '/baskets', self::OTHER)),
            static fn (array $b): bool => 'Shared' === $b['name'],
        ))[0];
        $this->assertFalse($shared['capabilities']['edit']);
        $this->assertFalse($shared['capabilities']['delete']);
    }

    public function testAdminListsOnlyOwnAndSharedBaskets(): void
    {
        $this->createBasket(['name' => 'U', 'ownerId' => self::USER]);
        $this->createBasket(['name' => 'O', 'ownerId' => self::OTHER]);
        $own = $this->createBasket(['name' => 'A', 'ownerId' => self::ADMIN]);
        $shared = $this->createBasket(['name' => 'Shared', 'ownerId' => self::USER]);
        $this->grantUserOnObject(self::ADMIN, $shared, PermissionInterface::VIEW);
        $this->reindex();

        $ids = $this->memberIds($this->apiJson('GET', '/baskets', self::ADMIN));
        sort($ids);
        $expected = [$own->getId(), $shared->getId()];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function testBasketSharedWithAllUsersIsListedForAnyone(): void
    {
        $shared = $this->createBasket(['name' => 'Shared with all', 'ownerId' => self::USER]);
        $this->createBasket(['name' => 'Private', 'ownerId' => self::USER]);
        self::getPermissionManager()->updateOrCreateAce(
            AccessControlEntryInterface::TYPE_USER_VALUE,
            AccessControlEntryInterface::USER_WILDCARD,
            Basket::OBJECT_TYPE,
            $shared->getId(),
            PermissionInterface::VIEW,
        );
        $this->reindex();

        foreach ([self::OTHER, self::ADMIN] as $userId) {
            $this->assertSame([$shared->getId()], $this->memberIds($this->apiJson('GET', '/baskets', $userId)), $userId);
        }
    }

    public function testQueryMatchesNameAndDescriptionWithHighlights(): void
    {
        $byName = $this->createBasket(['name' => 'Holidays pictures', 'ownerId' => self::USER]);
        $byDescription = $this->createBasket(['name' => 'Misc', 'description' => 'Selection for holidays', 'ownerId' => self::USER]);
        $this->createBasket(['name' => 'Work', 'ownerId' => self::USER]);
        $this->reindex();

        $data = $this->apiJson('GET', '/baskets', self::USER, query: ['query' => 'holidays']);
        $ids = $this->memberIds($data);
        sort($ids);
        $expected = [$byName->getId(), $byDescription->getId()];
        sort($expected);
        $this->assertSame($expected, $ids);

        foreach ($this->members($data) as $member) {
            if ($member['id'] === $byName->getId()) {
                $this->assertStringContainsString('[hl]', $member['nameHighlight']);
            } else {
                $this->assertStringContainsString('[hl]', $member['descriptionHighlight']);
                $this->assertSame('Selection for holidays', $member['description']);
            }
        }
    }

    public function testUnnamedBasketIsListedWithAFallbackName(): void
    {
        $unnamed = $this->createBasket(['ownerId' => self::USER]);
        $named = $this->createBasket(['name' => 'Selection', 'ownerId' => self::USER]);
        $this->reindex();

        $response = $this->api('GET', '/baskets', self::USER, headers: ['Accept-Language' => 'fr-FR,fr;q=0.9']);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $names = [];
        foreach ($this->members($response->toArray()) as $member) {
            $names[$member['id']] = [$member['name'], $member['nameHighlight']];
        }

        $this->assertSame(['Mon panier', 'Mon panier'], $names[$unnamed->getId()] ?? null);
        $this->assertSame(['Selection', 'Selection'], $names[$named->getId()] ?? null);
    }

    #[DataProvider('getFallbackNameQueries')]
    public function testQueryMatchesTheFallbackNameInAnyLocale(string $query, string $acceptLanguage, string $expectedHighlight): void
    {
        $unnamed = $this->createBasket(['ownerId' => self::USER]);
        $this->createBasket(['name' => 'Selection', 'ownerId' => self::USER]);
        $this->reindex();

        $response = $this->api('GET', '/baskets', self::USER, query: ['query' => $query], headers: ['Accept-Language' => $acceptLanguage]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $members = $this->members($response->toArray());

        $this->assertSame([$unnamed->getId()], array_column($members, 'id'));
        $this->assertSame($expectedHighlight, $members[0]['nameHighlight']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function getFallbackNameQueries(): iterable
    {
        yield 'name of the user locale' => ['panier', 'fr', 'Mon [hl]panier[/hl]'];
        yield 'name of another locale' => ['korb', 'fr', 'Mon panier'];
        yield 'english name' => ['basket', 'en', 'My [hl]basket[/hl]'];
    }

    public function testListIsPaginated(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->createBasket(['name' => 'B'.$i, 'ownerId' => self::USER]);
        }
        $this->reindex();

        $data = $this->apiJson('GET', '/baskets', self::USER, query: ['limit' => 2]);
        $this->assertCount(2, $this->members($data));
        $this->assertSame(3, $data['totalItems']);

        $page2 = $this->apiJson('GET', '/baskets', self::USER, query: ['limit' => 2, 'page' => 2]);
        $this->assertCount(1, $this->members($page2));
    }

    public function testDeletedBasketDisappearsFromList(): void
    {
        $basket = $this->createBasket(['name' => 'Deleted', 'ownerId' => self::USER]);
        $this->reindex();
        $this->assertSame([$basket->getId()], $this->memberIds($this->apiJson('GET', '/baskets', self::USER)));

        $this->apiJson('DELETE', '/baskets/'.$basket->getId(), self::USER, expectedStatus: 204);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('basket');

        $this->assertSame([], $this->memberIds($this->apiJson('GET', '/baskets', self::USER)));
    }

    private function createArchivedBasket(string $name, string $ownerId): Basket
    {
        $basket = $this->createBasket(['name' => $name, 'ownerId' => $ownerId, 'no_flush' => true]);
        $basket->archive();
        self::getEntityManager()->flush();

        return $basket;
    }

    private function reindex(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('basket');
    }
}
