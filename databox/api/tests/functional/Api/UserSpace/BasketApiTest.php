<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\UserSpace;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\MessengerBundle\Transport\TestTransport;
use App\Consumer\Handler\Basket\BasketUpdate;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Tests\Functional\AbstractDataboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Basket item operations (no Elasticsearch involved).
 * Listing (GET /baskets) is covered by BasketListTest.
 */
final class BasketApiTest extends AbstractDataboxTestCase
{
    use UserSpaceTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        // Sharing its baskets is granted to admins only by default
        $this->grantOnType(self::USER, Basket::OBJECT_TYPE, DataboxExtraPermissionInterface::PERM_SHARE_BASKET);
    }

    public function testCreateRequiresAuthentication(): void
    {
        $this->assertStatus(401, 'POST', '/baskets', null, ['name' => 'Anon']);
    }

    public function testCreateAssignsCurrentUserAsOwnerAndIgnoresOwnerIdInput(): void
    {
        $data = $this->apiJson('POST', '/baskets', self::USER, [
            'name' => 'My basket',
            'description' => 'Desc',
            'ownerId' => self::OTHER,
        ]);

        $this->assertSame('basket', $data['@type']);
        $this->assertSame('My basket', $data['name']);
        $this->assertSame(0, $data['assetCount']);
        $this->assertFalse($data['isArchived']);
        $this->assertSame(self::USER, $data['owner']['id']);
        $this->assertSame([
            'edit' => true,
            'share' => true,
            'delete' => true,
            'editPermissions' => true,
        ], $data['capabilities']);

        $basket = self::getEntityManager()->find(Basket::class, $data['id']);
        $this->assertSame(self::USER, $basket->getOwnerId());
        $this->assertSame('Desc', $basket->getDescription());
    }

    public function testCreateRequiresName(): void
    {
        $response = $this->api('POST', '/baskets', self::USER, ['description' => 'No name']);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('name', $response->toArray(false)['violations'][0]['propertyPath']);
    }

    public function testCreateRejectsTooLongName(): void
    {
        $this->assertStatus(422, 'POST', '/baskets', self::USER, ['name' => str_repeat('a', 256)]);
    }

    public function testReadAccessMatrix(): void
    {
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $data = $this->apiJson('GET', $uri, self::USER);
        $this->assertSame('B', $data['name']);
        $this->assertSame(self::USER, $data['owner']['id']);

        // Admin can read any basket (AdminVoter)
        $this->assertStatus(200, 'GET', $uri, self::ADMIN);
        $this->assertStatus(403, 'GET', $uri, self::OTHER);
        $this->assertStatus(401, 'GET', $uri, null);
        $this->assertStatus(404, 'GET', '/baskets/00000000-0000-4000-8000-000000000000', self::USER);
    }

    public function testBasketSharedWithViewPermissionIsReadOnly(): void
    {
        $asset = $this->createReadableAsset(self::OTHER);
        $basket = $this->createBasket(['name' => 'Shared', 'ownerId' => self::USER]);
        $this->grantUserOnObject(self::OTHER, $basket, PermissionInterface::VIEW);
        $uri = '/baskets/'.$basket->getId();

        $data = $this->apiJson('GET', $uri, self::OTHER);
        $this->assertSame('Shared', $data['name']);
        $this->assertSame([
            'edit' => false,
            'share' => false,
            'delete' => false,
            'editPermissions' => false,
        ], $data['capabilities']);

        // Assets can be listed by a granted user
        $this->assertStatus(200, 'GET', $uri.'/assets', self::OTHER);

        $this->assertStatus(403, 'PATCH', $uri, self::OTHER, ['name' => 'Hijacked']);
        $this->assertStatus(403, 'DELETE', $uri, self::OTHER);
        $this->assertStatus(403, 'POST', $uri.'/assets', self::OTHER, ['assets' => [['id' => $asset->getId()]]]);
        $this->assertStatus(403, 'POST', $uri.'/remove', self::OTHER, ['items' => []]);
        $this->assertStatus(403, 'POST', $uri.'/archive', self::OTHER, []);
        $this->assertStatus(403, 'POST', $uri.'/unarchive', self::OTHER, []);

        self::getEntityManager()->clear();
        $this->assertSame('Shared', self::getEntityManager()->find(Basket::class, $basket->getId())->getName());
    }

    public function testBasketSharedWithEditPermissionCanBeModifiedButNotDeleted(): void
    {
        $asset = $this->createReadableAsset(self::OTHER);
        $basket = $this->createBasket(['name' => 'Shared', 'ownerId' => self::USER]);
        $this->grantUserOnObject(self::OTHER, $basket, PermissionInterface::VIEW | PermissionInterface::EDIT);
        $uri = '/baskets/'.$basket->getId();

        $data = $this->apiJson('GET', $uri, self::OTHER);
        $this->assertTrue($data['capabilities']['edit']);
        $this->assertFalse($data['capabilities']['delete']);

        $data = $this->apiJson('PATCH', $uri, self::OTHER, ['name' => 'Renamed by other']);
        $this->assertSame('Renamed by other', $data['name']);

        $data = $this->apiJson('POST', $uri.'/assets', self::OTHER, ['assets' => [['id' => $asset->getId()]]]);
        $this->assertSame(1, $data['assetCount']);

        $this->assertStatus(403, 'DELETE', $uri, self::OTHER);
    }

    public function testBasketCanBeEditedThroughEditOnlyAclButNotReadWithoutView(): void
    {
        $basket = $this->createBasket(['name' => 'Edit only', 'ownerId' => self::USER]);
        $this->grantUserOnObject(self::OTHER, $basket, PermissionInterface::EDIT);
        $uri = '/baskets/'.$basket->getId();

        $this->assertStatus(403, 'GET', $uri, self::OTHER);
        $this->assertStatus(201, 'POST', $uri.'/archive', self::OTHER, []);
    }

    public function testUpdateIsPartial(): void
    {
        $basket = $this->createBasket(['name' => 'Name', 'description' => 'Initial description', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $data = $this->apiJson('PATCH', $uri, self::USER, ['name' => 'New name']);
        $this->assertSame('New name', $data['name']);

        self::getEntityManager()->clear();
        $basket = self::getEntityManager()->find(Basket::class, $basket->getId());
        $this->assertSame('New name', $basket->getName());
        // Omitted fields are left untouched
        $this->assertSame('Initial description', $basket->getDescription());

        $this->apiJson('PATCH', $uri, self::USER, ['description' => 'Updated description']);
        self::getEntityManager()->clear();
        $basket = self::getEntityManager()->find(Basket::class, $basket->getId());
        $this->assertSame('New name', $basket->getName());
        $this->assertSame('Updated description', $basket->getDescription());
    }

    public function testUpdateWithBlankNameIsRejected(): void
    {
        $basket = $this->createBasket(['name' => 'Name', 'ownerId' => self::USER]);

        $this->assertStatus(422, 'PATCH', '/baskets/'.$basket->getId(), self::USER, ['name' => '']);
    }

    public function testUpdateCannotTransferOwnership(): void
    {
        $basket = $this->createBasket(['name' => 'Name', 'ownerId' => self::USER]);

        $this->apiJson('PATCH', '/baskets/'.$basket->getId(), self::USER, ['ownerId' => self::OTHER]);

        self::getEntityManager()->clear();
        $this->assertSame(self::USER, self::getEntityManager()->find(Basket::class, $basket->getId())->getOwnerId());
    }

    public function testDelete(): void
    {
        $basket = $this->createBasket(['name' => 'To delete', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $this->assertStatus(403, 'DELETE', $uri, self::OTHER);
        $this->assertStatus(401, 'DELETE', $uri, null);
        $this->assertStatus(204, 'DELETE', $uri, self::USER);
        $this->assertStatus(404, 'GET', $uri, self::USER);
        $this->assertStatus(404, 'DELETE', $uri, self::USER);
    }

    public function testAdminCanDeleteAnyBasket(): void
    {
        $basket = $this->createBasket(['name' => 'To delete', 'ownerId' => self::USER]);

        $this->assertStatus(204, 'DELETE', '/baskets/'.$basket->getId(), self::ADMIN);
    }

    public function testAddAssetsAppendsThemAfterExistingItems(): void
    {
        $a1 = $this->createReadableAsset(self::USER, 'A1');
        $a2 = $this->createReadableAsset(self::USER, 'A2');
        $a3 = $this->createReadableAsset(self::USER, 'A3');
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $data = $this->apiJson('POST', $uri.'/assets', self::USER, [
            'assets' => [['id' => $a1->getId()]],
        ]);
        $this->assertSame($basket->getId(), $data['id']);
        $this->assertSame(1, $data['assetCount']);

        $this->apiJson('POST', $uri.'/assets', self::USER, ['assets' => [['id' => $a2->getId()]]]);
        $data = $this->apiJson('POST', $uri.'/assets', self::USER, ['assets' => [['id' => $a3->getId()]]]);
        $this->assertSame(3, $data['assetCount']);

        $items = $this->members($this->apiJson('GET', $uri.'/assets', self::USER));
        $this->assertSame(
            [$a1->getId(), $a2->getId(), $a3->getId()],
            array_map(static fn (array $i): string => $i['asset']['id'], $items)
        );
        $positions = array_column($items, 'position');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
        $this->assertCount(3, array_unique($positions));
    }

    public function testAssetsAddedInOneRequestKeepTheRequestedOrder(): void
    {
        $assets = [];
        for ($i = 0; $i < 6; ++$i) {
            $assets[] = $this->createReadableAsset(self::USER, 'A'.$i);
        }
        $requested = array_reverse(array_map(static fn (Asset $a): string => $a->getId(), $assets));
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $this->apiJson('POST', $uri.'/assets', self::USER, [
            'assets' => array_map(static fn (string $id): array => ['id' => $id], $requested),
        ]);

        $items = $this->members($this->apiJson('GET', $uri.'/assets', self::USER));
        $this->assertSame($requested, array_map(static fn (array $i): string => $i['asset']['id'], $items));
    }

    public function testAddingTheSameAssetTwiceCreatesTwoItems(): void
    {
        $asset = $this->createReadableAsset(self::USER);
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $this->apiJson('POST', $uri.'/assets', self::USER, ['assets' => [['id' => $asset->getId()]]]);
        $data = $this->apiJson('POST', $uri.'/assets', self::USER, ['assets' => [['id' => $asset->getId()]]]);

        // No de-duplication: each basket item is a distinct entry (it may carry its own context/annotations)
        $this->assertSame(2, $data['assetCount']);
        $items = $this->members($this->apiJson('GET', $uri.'/assets', self::USER));
        $this->assertCount(2, $items);
        $this->assertNotSame($items[0]['id'], $items[1]['id']);
    }

    public function testAddUnknownAssetIsSilentlyIgnored(): void
    {
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);

        $data = $this->apiJson('POST', '/baskets/'.$basket->getId().'/assets', self::USER, [
            'assets' => [['id' => '00000000-0000-4000-8000-000000000000']],
        ]);
        $this->assertSame(0, $data['assetCount']);
    }

    public function testAddUnreadableAssetIsForbidden(): void
    {
        // Asset in a workspace USER has no access to
        $foreignAsset = $this->createAsset(['ownerId' => 'someone-else']);
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);

        $this->assertStatus(403, 'POST', '/baskets/'.$basket->getId().'/assets', self::USER, [
            'assets' => [['id' => $foreignAsset->getId()]],
        ]);

        self::getEntityManager()->clear();
        $this->assertSame(0, self::getEntityManager()->getRepository(BasketAsset::class)->count([]));
    }

    public function testAddAssetsValidation(): void
    {
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId().'/assets';

        $this->assertStatus(422, 'POST', $uri, self::USER, []);
        $this->assertStatus(422, 'POST', $uri, self::USER, ['assets' => [['foo' => 'bar']]]);
        $this->assertStatus(401, 'POST', $uri, null, ['assets' => []]);
        // Unknown basket: the security expression is evaluated against a null object
        $this->assertStatus(403, 'POST', '/baskets/00000000-0000-4000-8000-000000000000/assets', self::USER, ['assets' => []]);
    }

    public function testAddToDefaultBasketCreatesItOnTheFly(): void
    {
        $asset = $this->createReadableAsset(self::USER);

        $data = $this->apiJson('POST', '/baskets/default/assets', self::USER, [
            'assets' => [['id' => $asset->getId()]],
        ]);
        $basketId = $data['id'];
        $this->assertSame(1, $data['assetCount']);
        $this->assertSame(self::USER, $data['owner']['id']);
        $this->assertSame('My basket', $data['name']);
        $this->assertSame('My basket', $data['nameHighlight']);

        $em = self::getEntityManager();
        $em->clear();
        $baskets = $em->getRepository(Basket::class)->findBy(['ownerId' => self::USER]);
        $this->assertCount(1, $baskets);
        // The implicit basket has no stored name: the fallback name only exists in the output
        $this->assertNull($baskets[0]->getName());

        // Second call reuses the same basket
        $data = $this->apiJson('POST', '/baskets/default/assets', self::USER, [
            'assets' => [['id' => $asset->getId()]],
        ]);
        $this->assertSame($basketId, $data['id']);
        $this->assertSame(2, $data['assetCount']);

        $em->clear();
        $this->assertSame(1, $em->getRepository(Basket::class)->count(['ownerId' => self::USER]));
    }

    #[DataProvider('getFallbackNameLocales')]
    public function testUnnamedBasketGetsALocalizedFallbackName(?string $acceptLanguage, string $expectedName): void
    {
        $unnamed = $this->createBasket(['ownerId' => self::USER]);
        $blank = $this->createBasket(['name' => '', 'ownerId' => self::USER]);
        $named = $this->createBasket(['name' => 'Selection', 'ownerId' => self::USER]);

        $headers = null !== $acceptLanguage ? ['Accept-Language' => $acceptLanguage] : [];
        foreach ([
            [$unnamed, $expectedName],
            [$blank, $expectedName],
            [$named, 'Selection'],
        ] as [$basket, $name]) {
            $response = $this->api('GET', '/baskets/'.$basket->getId(), self::USER, headers: $headers);
            $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
            $data = $response->toArray();
            $this->assertSame($name, $data['name']);
            $this->assertSame($name, $data['nameHighlight']);
        }
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function getFallbackNameLocales(): iterable
    {
        yield 'no header' => [null, 'My basket'];
        yield 'fr' => ['fr-FR,fr;q=0.9', 'Mon panier'];
        yield 'de' => ['de', 'Mein Korb'];
        yield 'unsupported locale' => ['es', 'My basket'];
    }

    public function testDefaultBasketIsTheOldestOwnedBasket(): void
    {
        $asset = $this->createReadableAsset(self::USER);
        $this->createBasket(['name' => 'Recent', 'ownerId' => self::USER, 'createdAt' => '2025-01-01 10:00:00']);
        $oldest = $this->createBasket(['name' => 'Oldest', 'ownerId' => self::USER, 'createdAt' => '2020-01-01 10:00:00']);
        // Another user's (older) basket is never picked
        $this->createBasket(['name' => 'Other', 'ownerId' => self::OTHER, 'createdAt' => '2010-01-01 10:00:00']);

        $data = $this->apiJson('POST', '/baskets/default/assets', self::USER, [
            'assets' => [['id' => $asset->getId()]],
        ]);
        $this->assertSame($oldest->getId(), $data['id']);
    }

    public function testDefaultBasketSkipsArchivedBaskets(): void
    {
        $asset = $this->createReadableAsset(self::USER);
        $archived = $this->createBasket(['name' => 'Archived', 'ownerId' => self::USER, 'createdAt' => '2020-01-01 10:00:00']);
        $archived->archive();
        $active = $this->createBasket(['name' => 'Active', 'ownerId' => self::USER, 'createdAt' => '2025-01-01 10:00:00']);
        self::getEntityManager()->flush();

        $data = $this->apiJson('POST', '/baskets/default/assets', self::USER, [
            'assets' => [['id' => $asset->getId()]],
        ]);
        $this->assertSame($active->getId(), $data['id']);
    }

    public function testAddToDefaultBasketRequiresAuthentication(): void
    {
        // Rejected by AddToBasketProcessor::getStrictUser()
        $this->assertStatus(403, 'POST', '/baskets/default/assets', null, ['assets' => []]);
    }

    public function testRemoveItems(): void
    {
        $a1 = $this->createReadableAsset(self::USER, 'A1');
        $a2 = $this->createReadableAsset(self::USER, 'A2');
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $otherBasket = $this->createBasket(['name' => 'Other', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $this->apiJson('POST', $uri.'/assets', self::USER, ['assets' => [['id' => $a1->getId()], ['id' => $a2->getId()]]]);
        $this->apiJson('POST', '/baskets/'.$otherBasket->getId().'/assets', self::USER, ['assets' => [['id' => $a1->getId()]]]);

        $items = $this->members($this->apiJson('GET', $uri.'/assets', self::USER));
        $otherItems = $this->members($this->apiJson('GET', '/baskets/'.$otherBasket->getId().'/assets', self::USER));
        $this->assertCount(2, $items);
        $this->assertCount(1, $otherItems);

        // Items of another basket passed along are ignored
        $data = $this->apiJson('POST', $uri.'/remove', self::USER, [
            'items' => [$items[0]['id'], $otherItems[0]['id']],
        ]);
        $this->assertSame(1, $data['assetCount']);

        $remaining = $this->members($this->apiJson('GET', $uri.'/assets', self::USER));
        $this->assertSame(
            array_values(array_diff([$a1->getId(), $a2->getId()], [$items[0]['asset']['id']])),
            array_map(static fn (array $i): string => $i['asset']['id'], $remaining)
        );
        $this->assertCount(1, $this->members($this->apiJson('GET', '/baskets/'.$otherBasket->getId().'/assets', self::USER)));

        // Removing assets from the basket does not delete the assets
        self::getEntityManager()->clear();
        $this->assertNotNull(self::getEntityManager()->find(Asset::class, $a1->getId()));
    }

    public function testRemoveItemsValidation(): void
    {
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);

        $this->assertStatus(422, 'POST', '/baskets/'.$basket->getId().'/remove', self::USER, []);
        $this->assertStatus(201, 'POST', '/baskets/'.$basket->getId().'/remove', self::USER, ['items' => []]);
    }

    public function testArchiveAndUnarchive(): void
    {
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId();

        $this->assertStatus(403, 'POST', $uri.'/archive', self::OTHER, []);
        $this->assertStatus(401, 'POST', $uri.'/archive', null, []);

        $data = $this->apiJson('POST', $uri.'/archive', self::USER, []);
        $this->assertTrue($data['isArchived']);
        $this->assertTrue($this->apiJson('GET', $uri, self::USER)['isArchived']);

        // Archiving twice is idempotent
        $this->assertTrue($this->apiJson('POST', $uri.'/archive', self::USER, [])['isArchived']);

        // An archived basket can still receive assets
        $asset = $this->createReadableAsset(self::USER);
        $this->assertSame(1, $this->apiJson('POST', $uri.'/assets', self::USER, ['assets' => [['id' => $asset->getId()]]])['assetCount']);

        $data = $this->apiJson('POST', $uri.'/unarchive', self::USER, []);
        $this->assertFalse($data['isArchived']);
        $this->assertFalse($this->apiJson('GET', $uri, self::USER)['isArchived']);

        $this->assertStatus(403, 'POST', '/baskets/00000000-0000-4000-8000-000000000000/archive', self::USER, []);
    }

    public function testBasketAssetsListing(): void
    {
        $asset = $this->createReadableAsset(self::USER, 'Listed asset');
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId().'/assets';
        $this->apiJson('POST', '/baskets/'.$basket->getId().'/assets', self::USER, ['assets' => [['id' => $asset->getId()]]]);

        $data = $this->apiJson('GET', $uri, self::USER);
        $items = $this->members($data);
        $this->assertCount(1, $items);
        $this->assertArrayHasKey('id', $items[0]);
        $this->assertArrayHasKey('position', $items[0]);
        $this->assertSame($asset->getId(), $items[0]['asset']['id']);

        $this->assertStatus(200, 'GET', $uri, self::ADMIN);
    }

    public function testListingAssetsOfUnknownBasketIs404(): void
    {
        $this->assertStatus(404, 'GET', '/baskets/00000000-0000-4000-8000-000000000000/assets', self::USER);
    }

    public function testBasketAssetItemIsNotExposed(): void
    {
        $asset = $this->createReadableAsset(self::USER);
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $this->apiJson('POST', '/baskets/'.$basket->getId().'/assets', self::USER, ['assets' => [['id' => $asset->getId()]]]);
        $item = $this->members($this->apiJson('GET', '/baskets/'.$basket->getId().'/assets', self::USER))[0];

        // The route only exists for IRI generation
        $this->assertStatus(404, 'GET', '/basket-assets/'.$item['id'], self::USER);
    }

    private const array CLIP = [
        'timeRanges' => [['s' => 1.5, 'e' => 3]],
        'crop' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'h' => 0.25],
    ];

    public function testPatchSetsClearsAndKeepsTheClip(): void
    {
        [$basket, $itemId] = $this->createBasketItem('video/mp4');
        $uri = '/basket-assets/'.$itemId;

        $data = $this->apiJson('PATCH', $uri, self::USER, ['clip' => self::CLIP]);
        $this->assertSame($itemId, $data['id']);
        $this->assertEquals(self::CLIP, $data['clip']);
        $this->assertEquals(self::CLIP, $this->getItem($basket, $itemId)['clip']);

        // Omitted: unchanged
        $this->apiJson('PATCH', $uri, self::USER, []);
        $this->assertEquals(self::CLIP, $this->getItem($basket, $itemId)['clip']);

        $this->apiJson('PATCH', $uri, self::USER, ['clip' => null]);
        $this->assertNull($this->getItem($basket, $itemId)['clip'] ?? null);

        // The former single range format is accepted, and served in the current one
        $this->apiJson('PATCH', $uri, self::USER, ['clip' => ['timeRange' => ['s' => 0, 'e' => 2]]]);
        $this->assertEquals(['timeRanges' => [['s' => 0, 'e' => 2]]], $this->getItem($basket, $itemId)['clip']);

        $this->apiJson('PATCH', $uri, self::USER, ['clip' => []]);
        $this->assertNull($this->getItem($basket, $itemId)['clip'] ?? null);

        self::getEntityManager()->clear();
        $item = self::getEntityManager()->find(BasketAsset::class, $itemId);
        $this->assertNull($item->getClip());
        $this->assertNull($item->getMediaClip());
    }

    public function testClipWithSeveralTimeRanges(): void
    {
        [$basket, $itemId] = $this->createBasketItem('video/mp4');

        $data = $this->apiJson('PATCH', '/basket-assets/'.$itemId, self::USER, ['clip' => [
            'timeRanges' => [['s' => 50, 'e' => 60], ['s' => 10, 'e' => 20], ['s' => 18, 'e' => 25]],
        ]]);

        $expected = ['timeRanges' => [['s' => 10, 'e' => 25], ['s' => 50, 'e' => 60]]];
        $this->assertEquals($expected, $data['clip']);
        $this->assertEquals($expected, $this->getItem($basket, $itemId)['clip']);
    }

    public function testStoredLegacyClipIsServedInTheCurrentFormat(): void
    {
        [$basket, $itemId] = $this->createBasketItem('video/mp4');
        $em = self::getEntityManager();
        $item = $em->find(BasketAsset::class, $itemId);
        $item->setContext(['clip' => ['timeRange' => ['s' => 1, 'e' => 2], 'crop' => self::CLIP['crop']]]);
        $em->flush();

        $this->assertEquals([
            'timeRanges' => [['s' => 1, 'e' => 2]],
            'crop' => self::CLIP['crop'],
        ], $this->getItem($basket, $itemId)['clip']);
    }

    public function testItemsListTheRoiOfTheirAsset(): void
    {
        [$basket, $itemId] = $this->createBasketItem('image/png');
        $em = self::getEntityManager();
        $asset = $em->find(BasketAsset::class, $itemId)->getAsset();
        $asset->setRoi(['crop' => self::CLIP['crop']]);
        $em->flush();

        $item = $this->getItem($basket, $itemId);
        $this->assertEquals(['crop' => self::CLIP['crop']], $item['asset']['roi']);
        $this->assertArrayNotHasKey('clip', $item);
    }

    /**
     * @param array<string, mixed> $clip
     */
    #[DataProvider('provideInvalidClips')]
    public function testPatchValidatesTheClip(array $clip, string $path): void
    {
        [, $itemId] = $this->createBasketItem('video/mp4');

        $response = $this->api('PATCH', '/basket-assets/'.$itemId, self::USER, ['clip' => $clip]);
        $this->assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $this->assertContains($path, array_column($response->toArray(false)['violations'], 'propertyPath'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidClips(): iterable
    {
        yield 'negative start' => [['timeRanges' => [['s' => -1, 'e' => 2]]], 'clip.timeRanges[0].s'];
        yield 'end before start' => [['timeRanges' => [['s' => 0, 'e' => 1], ['s' => 2, 'e' => 2]]], 'clip.timeRanges[1].e'];
        yield 'too many ranges' => [['timeRanges' => array_map(static fn (int $i): array => ['s' => $i, 'e' => $i + 0.5], range(0, 50))], 'clip.timeRanges'];
        yield 'legacy negative start' => [['timeRange' => ['s' => -1, 'e' => 2]], 'clip.timeRange.s'];
        yield 'legacy end before start' => [['timeRange' => ['s' => 2, 'e' => 2]], 'clip.timeRange.e'];
        yield 'missing end' => [['timeRange' => ['s' => 2]], 'clip.timeRange.e'];
        yield 'x out of the media' => [['crop' => ['x' => 1.5, 'y' => 0, 'w' => 0.1, 'h' => 0.1]], 'clip.crop.x'];
        yield 'empty width' => [['crop' => ['x' => 0, 'y' => 0, 'w' => 0, 'h' => 0.5]], 'clip.crop.w'];
        yield 'beyond the right edge' => [['crop' => ['x' => 0.6, 'y' => 0, 'w' => 0.5, 'h' => 0.5]], 'clip.crop.w'];
        yield 'beyond the bottom edge' => [['crop' => ['x' => 0, 'y' => 0.6, 'w' => 0.5, 'h' => 0.5]], 'clip.crop.h'];
    }

    #[DataProvider('provideSourceTypes')]
    public function testClipMustApplyToTheSource(?string $sourceType, bool $timeRange, bool $crop): void
    {
        [, $itemId] = $this->createBasketItem($sourceType);
        $uri = '/basket-assets/'.$itemId;

        $this->assertStatus($timeRange ? 200 : 400, 'PATCH', $uri, self::USER, ['clip' => ['timeRange' => ['s' => 0, 'e' => 2]]]);
        $this->assertStatus($crop ? 200 : 400, 'PATCH', $uri, self::USER, ['clip' => ['crop' => self::CLIP['crop']]]);
        // Removing a clip is always possible
        $this->assertStatus(200, 'PATCH', $uri, self::USER, ['clip' => null]);
    }

    /**
     * @return iterable<string, array{string|null, bool, bool}>
     */
    public static function provideSourceTypes(): iterable
    {
        yield 'video' => ['video/mp4', true, true];
        yield 'audio' => ['audio/mpeg', true, false];
        yield 'image' => ['image/jpeg', false, true];
        yield 'svg' => ['image/svg+xml', false, false];
        yield 'document' => ['application/pdf', false, false];
        yield 'no source' => [null, false, false];
    }

    public function testPatchingTheClipRequiresToEditTheBasket(): void
    {
        [$basket, $itemId] = $this->createBasketItem('video/mp4');
        $uri = '/basket-assets/'.$itemId;

        $this->assertStatus(401, 'PATCH', $uri, null, ['clip' => self::CLIP]);
        $this->assertStatus(403, 'PATCH', $uri, self::OTHER, ['clip' => self::CLIP]);

        $this->grantUserOnObject(self::OTHER, $basket, PermissionInterface::VIEW);
        $this->assertStatus(403, 'PATCH', $uri, self::OTHER, ['clip' => self::CLIP]);

        $this->grantUserOnObject(self::OTHER, $basket, PermissionInterface::VIEW | PermissionInterface::EDIT);
        $this->assertStatus(200, 'PATCH', $uri, self::OTHER, ['clip' => self::CLIP]);

        $this->assertStatus(404, 'PATCH', '/basket-assets/00000000-0000-4000-8000-000000000000', self::USER, ['clip' => self::CLIP]);
    }

    public function testOnlyAClipChangeSynchronizesTheBasket(): void
    {
        [$basket, $itemId] = $this->createBasketItem('video/mp4');
        $uri = '/basket-assets/'.$itemId;

        // The kernel must not be rebooted between the requests: it would replace the transport
        static::createClient()->disableReboot();
        /** @var TestTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.p2');
        $queue = $transport->intercept();
        $updates = static fn (): array => array_values(array_filter(
            $queue->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof BasketUpdate,
        ));

        // The services are reset before each request: the messages are those of the last request
        $this->apiJson('PATCH', $uri, self::USER, ['clip' => self::CLIP]);
        $this->assertCount(1, $updates());
        $this->assertSame($basket->getId(), $updates()[0]->getMessage()->getId());
        // Consumed as a worker would: an identical update is dropped while one is queued
        $bus = self::getContainer()->get(MessageBusInterface::class);
        foreach ($queue->get() as $envelope) {
            $bus->dispatch($envelope->with(new ReceivedStamp('p2')));
            $queue->ack($envelope);
        }

        // Same clip (float noise included), no clip key: nothing to synchronize
        $this->apiJson('PATCH', $uri, self::USER, ['clip' => [
            'timeRange' => ['s' => 1.5001, 'e' => 3],
            'crop' => self::CLIP['crop'],
        ]]);
        $this->assertCount(0, $updates());
        $this->apiJson('PATCH', $uri, self::USER, []);
        $this->assertCount(0, $updates());

        $this->apiJson('PATCH', $uri, self::USER, ['clip' => null]);
        $this->assertCount(1, $updates());
    }

    public function testAssetsCanBeAddedWithAClip(): void
    {
        $video = $this->createReadableAssetWithSource('video/mp4');
        $image = $this->createReadableAssetWithSource('image/png');
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $uri = '/baskets/'.$basket->getId().'/assets';

        $this->apiJson('POST', $uri, self::USER, ['assets' => [
            ['id' => $video->getId(), 'clip' => self::CLIP],
            ['id' => $image->getId()],
        ]]);

        $clips = [];
        foreach ($this->members($this->apiJson('GET', $uri, self::USER)) as $item) {
            $clips[$item['asset']['id']] = $item['clip'] ?? null;
        }
        $this->assertEquals([
            $video->getId() => self::CLIP,
            $image->getId() => null,
        ], $clips);

        // A time range does not apply to an image
        $this->assertStatus(400, 'POST', $uri, self::USER, ['assets' => [
            ['id' => $image->getId(), 'clip' => ['timeRange' => ['s' => 0, 'e' => 1]]],
        ]]);
        $this->assertStatus(422, 'POST', $uri, self::USER, ['assets' => [
            ['id' => $video->getId(), 'clip' => ['timeRange' => ['s' => 3, 'e' => 1]]],
        ]]);
    }

    /**
     * @return array{Basket, string} the basket and the item ID
     */
    private function createBasketItem(?string $sourceType): array
    {
        $asset = null !== $sourceType ? $this->createReadableAssetWithSource($sourceType) : $this->createReadableAsset(self::USER);
        $basket = $this->createBasket(['name' => 'B', 'ownerId' => self::USER]);
        $this->apiJson('POST', '/baskets/'.$basket->getId().'/assets', self::USER, ['assets' => [['id' => $asset->getId()]]]);

        return [$basket, $this->getItems($basket)[0]['id']];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getItems(Basket $basket): array
    {
        return $this->members($this->apiJson('GET', '/baskets/'.$basket->getId().'/assets', self::USER));
    }

    /**
     * @return array<string, mixed>
     */
    private function getItem(Basket $basket, string $itemId): array
    {
        foreach ($this->getItems($basket) as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }

        $this->fail(sprintf('Basket item "%s" not listed', $itemId));
    }

    private function createReadableAssetWithSource(string $type): Asset
    {
        $asset = $this->createReadableAsset(self::USER);
        $em = self::getEntityManager();

        $file = new File();
        $file->setWorkspace($asset->getWorkspace());
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath('test/'.uniqid());
        $file->setType($type);
        $file->setSize(1234);
        $em->persist($file);
        $asset->setSource($file);
        $em->flush();

        return $asset;
    }

    private function createReadableAsset(string $userId, ?string $title = null): Asset
    {
        $workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => 'ws-owner']);
        $this->addUserOnWorkspace($userId, $workspace->getId());

        return $this->createAsset([
            'name' => $title,
            'workspace' => $workspace,
            'ownerId' => $userId,
        ]);
    }
}
