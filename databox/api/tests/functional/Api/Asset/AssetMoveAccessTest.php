<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * POST /assets/move: the rights on an asset come from its reference collection, so an asset is
 * moved to another one by whoever may delete it only, where editing it is not enough.
 */
final class AssetMoveAccessTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;

    public function testAnAssetIsMovedByWhoMayDeleteIt(): void
    {
        [$asset, $from, $destination] = $this->createAssetAndACollectionOfTheUser();
        $this->grantUserOnObject(self::OWNER, $asset, PermissionInterface::VIEW | PermissionInterface::OPERATOR);

        $capabilities = $this->request('GET', '/assets/'.$asset->getId(), self::OWNER)->toArray()['capabilities'];
        $this->assertTrue($capabilities['edit']);
        $this->assertFalse($capabilities['delete']);

        $this->move($asset, $destination);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($from->getId(), $this->reloadAsset($asset->getId())->getReferenceCollection()?->getId());

        $this->grantUserOnObject(self::OWNER, $asset, PermissionInterface::VIEW | PermissionInterface::OPERATOR | PermissionInterface::DELETE);
        $this->move($asset, $destination);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame($destination->getId(), $this->reloadAsset($asset->getId())->getReferenceCollection()?->getId());
    }

    public function testAnAssetIsMovedByWhoMayDeleteTheAssetsOfItsCollection(): void
    {
        [$asset, $from, $destination] = $this->createAssetAndACollectionOfTheUser();
        $this->grantUserOnObject(self::OWNER, $from, PermissionInterface::VIEW | PermissionInterface::CHILD_VIEW | PermissionInterface::CHILD_OPERATOR);

        $this->move($asset, $destination);
        $this->assertResponseStatusCodeSame(403);

        $this->grantUserOnObject(self::OWNER, $from, PermissionInterface::VIEW | PermissionInterface::CHILD_VIEW | PermissionInterface::CHILD_OPERATOR | PermissionInterface::CHILD_DELETE);
        $this->move($asset, $destination);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame($destination->getId(), $this->reloadAsset($asset->getId())->getReferenceCollection()?->getId());
    }

    /**
     * An asset of someone else in a collection, and another collection of the same workspace
     * that OWNER owns and may add assets to: what it holds is theirs to delete and share.
     *
     * @return array{0: Asset, 1: Collection, 2: Collection}
     */
    private function createAssetAndACollectionOfTheUser(): array
    {
        $workspace = $this->createOwnedWorkspace('custom_owner');
        $this->addUserOnWorkspace(self::OWNER, $workspace->getId());

        $from = $this->createCollection(['workspace' => $workspace, 'name' => 'From']);
        $destination = $this->createCollection(['workspace' => $workspace, 'name' => 'To', 'ownerId' => self::OWNER]);
        $this->grantUserOnObject(self::OWNER, $destination, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);

        $asset = $this->createAsset(['workspace' => $workspace, 'collectionId' => $from->getId()]);

        return [$asset, $from, $destination];
    }

    private function move(Asset $asset, Collection $destination): void
    {
        $this->request('POST', '/assets/move', self::OWNER, [
            'ids' => [$asset->getId()],
            'destination' => '/collections/'.$destination->getId(),
        ]);
    }
}
