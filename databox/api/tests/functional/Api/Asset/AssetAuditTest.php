<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Phrasea\Expose\ExposeIntegration;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Social\SocialTestTrait;
use App\Tests\Functional\Integration\Expose\ExposeTestTrait;

/**
 * GET /assets/{id}/audit: where an asset is distributed.
 */
class AssetAuditTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use ExposeTestTrait;
    use SocialTestTrait;

    private const string STRANGER = 'eeeeeeee-fc1a-492b-9e76-c2e8e6979786';

    public function testOnlyTheUsersManagingThePermissionsAuditTheAsset(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER, 'public' => true]);
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $this->grantUserOnObject(self::OTHER, $asset, PermissionInterface::VIEW | PermissionInterface::EDIT | PermissionInterface::OPERATOR);
        $uri = self::assetIri($asset).'/audit';

        $this->request('GET', $uri, null);
        $this->assertResponseStatusCodeSame(401);
        $this->request('GET', $uri, self::OTHER);
        $this->assertResponseStatusCodeSame(403);
        foreach ([self::OWNER, self::ADMIN] as $userId) {
            $this->request('GET', $uri, $userId);
            $this->assertResponseStatusCodeSame(200);
        }
        $this->request('GET', '/assets/11111111-1111-4111-8111-111111111111/audit', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testATrashedOrQuarantinedAssetIsAudited(): void
    {
        $asset = $this->createAsset(['workspace' => $this->createOwnedWorkspace(), 'ownerId' => self::OWNER]);
        $asset->setStatus(AssetStatusEnum::Quarantined);
        $asset->setDeletedAt(new \DateTimeImmutable());
        $this->createShare(self::OWNER, [$asset]);

        $audit = $this->getAudit($asset, self::OWNER);
        $this->assertTrue($audit['access']['conditions']['deleted']);
        $this->assertSame(AssetStatusEnum::Quarantined->value, $audit['access']['conditions']['status']);
        // The link stays open, without the asset
        $this->assertSame('active', $audit['shares'][0]['status']);
        $this->assertFalse($audit['shares'][0]['delivered']);
    }

    public function testShares(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER]);
        $sibling = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER]);

        $active = $this->createShare(self::OWNER, [$asset, $sibling], ['name' => 'active', 'password' => 'secret']);
        $active->addRenditionDefinition($this->createRenditionDefinition($workspace, 'web', true));
        $past = new \DateTimeImmutable('-1 day');
        $future = new \DateTimeImmutable('+1 day');
        $this->createShare(self::OWNER, [$asset], ['name' => 'scheduled', 'startsAt' => $future]);
        $this->createShare(self::OWNER, [$asset], ['name' => 'expired', 'expiresAt' => $past]);
        $this->createShare(self::OWNER, [$asset], ['name' => 'disabled', 'enabled' => false, 'expiresAt' => $past]);
        // Whoever may share every asset of a share reads it: this one holds an asset out of reach
        $outOfReach = $this->createAsset(['workspace' => $this->createAnotherWorkspace('foreign', self::STRANGER), 'ownerId' => self::STRANGER]);
        $foreign = $this->createShare(self::STRANGER, [$asset, $outOfReach], ['name' => 'foreign']);
        $this->createShare(self::OWNER, [$sibling], ['name' => 'unrelated']);

        $response = $this->request('GET', self::assetIri($asset).'/audit', self::OWNER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringNotContainsString($foreign->getToken(), $response->getContent());

        $shares = array_column($response->toArray()['shares'], null, 'name');
        $statuses = array_column($shares, 'status', 'name');
        ksort($statuses);
        $this->assertSame([
            'active' => 'active',
            'disabled' => 'disabled',
            'expired' => 'expired',
            'foreign' => 'active',
            'scheduled' => 'not_started',
        ], $statuses);

        $this->assertStringEndsWith('/s/'.$active->getId().'/'.$active->getToken(), $shares['active']['url']);
        $this->assertTrue($shares['active']['hasPassword']);
        $this->assertTrue($shares['active']['delivered']);
        $this->assertTrue($shares['active']['renditionsRestricted']);
        $this->assertSame(['web'], $shares['active']['renditionDefinitions']);
        $this->assertSame(2, $shares['active']['assetCount']);
        $this->assertSame(self::OWNER, $shares['active']['owner']['id']);
        $this->assertArrayNotHasKey('url', $shares['foreign']);
    }

    public function testBaskets(): void
    {
        $asset = $this->createAsset(['workspace' => $this->createOwnedWorkspace(), 'ownerId' => self::OWNER]);
        $mine = $this->createBasket(['name' => 'Mine', 'ownerId' => self::OWNER]);
        $this->addToBasket($mine, $asset);
        $this->addToBasket($mine, $asset);
        $this->addToBasket($this->createBasket(['name' => 'Hidden basket', 'ownerId' => self::STRANGER]), $asset);
        $this->createBasket(['name' => 'Empty', 'ownerId' => self::OWNER]);

        $response = $this->request('GET', self::assetIri($asset).'/audit', self::OWNER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringNotContainsString('Hidden basket', $response->getContent());

        $audit = $response->toArray();
        $this->assertSame(['Mine'], array_column($audit['baskets'], 'name'));
        $this->assertSame(self::OWNER, $audit['baskets'][0]['owner']['id']);
        $this->assertArrayHasKey('addedAt', $audit['baskets'][0]);
        $this->assertSame(1, $audit['hiddenBasketCount']);
        $this->assertSame([], $audit['publications']);
    }

    public function testPublicationStates(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $integration = $this->createExposeIntegration($workspace, self::OWNER);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER]);
        $asset->setSource($this->createSourceFile($workspace, 'photo.jpg'));

        $this->publish($integration, $workspace, $asset, 'published');
        $this->publish($integration, $workspace, $asset, 'refused', static fn (array $items): array => [
            'skipped' => array_map(static fn (BasketAsset $item): array => ['basketAssetId' => $item->getId(), 'reason' => 'Too large'], $items),
        ]);
        $this->publish($integration, $workspace, $asset, 'half-refused', static fn (array $items): array => [
            'skipped' => [['basketAssetId' => $items[0]->getId(), 'reason' => 'Too large']],
        ]);
        $this->publish($integration, $workspace, $asset, 'truncated', static fn (): array => [
            'skipped' => [['basketAssetId' => 'another', 'reason' => 'Too large']],
            'skippedTotal' => 60,
        ]);

        $publications = array_column($this->getAudit($asset, self::OWNER)['publications'], null, 'title');
        $states = array_column($publications, 'state', 'title');
        ksort($states);
        $this->assertSame([
            'half-refused' => 'published',
            'published' => 'published',
            'refused' => 'refused',
            'truncated' => 'unknown',
        ], $states);
        $this->assertSame('Too large', $publications['refused']['reason']);
        $this->assertSame('https://expose.phrasea.test/pub-published', $publications['published']['url']);
        $this->assertSame(self::OWNER, $publications['published']['user']['id']);
        $this->assertSame('Basket published', $publications['published']['basket']['name']);
    }

    public function testAnAssetWithoutSourceIsNotPublished(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER]);
        $this->publish($this->createExposeIntegration($workspace, self::OWNER), $workspace, $asset, 'title');

        $this->assertSame(['not_published'], array_column($this->getAudit($asset, self::OWNER)['publications'], 'state'));
    }

    public function testThePublicationOfAHiddenBasketDoesNotNameIt(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $integration = $this->createExposeIntegration($workspace, self::OWNER);
        $integration->setConfig(['unknownOption' => true]);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER]);
        $basket = $this->publish($integration, $workspace, $asset, 'title', ownerId: self::STRANGER);

        $response = $this->request('GET', self::assetIri($asset).'/audit', self::OWNER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringNotContainsString($basket->getId(), $response->getContent());
        $this->assertStringNotContainsString('Basket title', $response->getContent());

        $audit = $response->toArray();
        $this->assertSame([], $audit['baskets']);
        $this->assertSame(1, $audit['hiddenBasketCount']);
        $this->assertCount(1, $audit['publications']);
        $this->assertArrayNotHasKey('basket', $audit['publications'][0]);
        // The configuration of the integration is unreadable
        $this->assertArrayNotHasKey('url', $audit['publications'][0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getAudit(Asset $asset, string $userId): array
    {
        $response = $this->request('GET', self::assetIri($asset).'/audit', $userId);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    private function addToBasket(Basket $basket, Asset $asset): BasketAsset
    {
        $item = new BasketAsset();
        $item->setBasket($basket);
        $item->setAsset($asset);
        $item->setOwnerId($basket->getOwnerId());
        $item->setPosition(0);
        $em = self::getEntityManager();
        $em->persist($item);
        $em->flush();

        return $item;
    }

    /**
     * A basket holding the asset twice, synchronized with a publication.
     *
     * @param (callable(BasketAsset[]): array<string, mixed>)|null $data
     */
    private function publish(
        WorkspaceIntegration $integration,
        Workspace $workspace,
        Asset $asset,
        string $title,
        ?callable $data = null,
        string $ownerId = self::OWNER,
    ): Basket {
        $basket = $this->createBasket(['name' => 'Basket '.$title, 'ownerId' => $ownerId]);
        $items = [$this->addToBasket($basket, $asset), $this->addToBasket($basket, $asset)];

        $integrationData = new IntegrationData();
        $integrationData->setIntegration($integration);
        $integrationData->setName(ExposeIntegration::DATA_PUBLICATION_ID);
        $integrationData->setUserId($ownerId);
        $integrationData->setObject($basket);
        $integrationData->setValue(json_encode([
            'id' => 'pub-'.$title,
            'title' => $title,
            ...(null !== $data ? $data($items) : []),
        ], JSON_THROW_ON_ERROR));
        $em = self::getEntityManager();
        $em->persist($integrationData);
        $em->flush();

        return $basket;
    }
}
