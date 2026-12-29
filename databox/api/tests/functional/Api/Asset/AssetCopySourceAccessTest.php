<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\RenditionPolicy;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;

/**
 * POST /assets/copy: the copy is a new asset of the user holding the source file, so the source
 * is copied by whoever gets its content only (see FileVoter::READ_CONTENT), where a reference
 * to the asset only needs to edit it.
 */
final class AssetCopySourceAccessTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use RenditionTestTrait;

    public function testAnAssetIsCopiedByWhoGetsTheContentOfItsSource(): void
    {
        [$asset, $policy, $collection] = $this->createAssetWithAPrivateSource();
        $withoutSource = $this->createAsset(['ownerId' => self::OWNER]);
        $count = $this->countAssets();

        // The owner of the asset is no exception, and nothing is copied when one asset is refused
        $this->copy([$withoutSource, $asset], $collection, self::OWNER);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($count, $this->countAssets());

        $this->copy([$withoutSource], $collection, self::OWNER);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(++$count, $this->countAssets());

        $this->grantUserOnObject(self::OWNER, $policy, PermissionInterface::CHILD_VIEW);
        $this->copy([$asset], $collection, self::OWNER);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(++$count, $this->countAssets());
    }

    public function testAnAssetIsNotCopiedToAnotherWorkspaceWithoutTheContentOfItsSource(): void
    {
        [$asset] = $this->createAssetWithAPrivateSource();
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        self::getEntityManager()->flush();
        $this->addUserOnWorkspace(self::OTHER, $asset->getWorkspaceId());
        $destination = '/workspaces/'.$this->createAnotherWorkspace('of-other', self::OTHER)->getId();

        $this->request('GET', '/assets/'.$asset->getId(), self::OTHER);
        $this->assertResponseIsSuccessful();

        foreach ([false, true] as $byReference) {
            $this->request('POST', '/assets/copy', self::OTHER, [
                'ids' => [$asset->getId()],
                'destination' => $destination,
                'byReference' => $byReference,
            ]);
            $this->assertResponseStatusCodeSame(403);
        }

        // In another workspace a reference is a copy, for the owner of the asset as well
        $this->request('POST', '/assets/copy', self::OWNER, [
            'ids' => [$asset->getId()],
            'destination' => '/workspaces/'.$this->createAnotherWorkspace('of-owner', self::OWNER)->getId(),
            'byReference' => true,
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnAssetIsReferencedWithoutTheContentOfItsSource(): void
    {
        [$asset, , $collection] = $this->createAssetWithAPrivateSource();
        $count = $this->countAssets();

        $this->copy([$asset], $collection, self::OWNER, byReference: true);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame($count, $this->countAssets());
        $collections = $this->reloadAsset($asset->getId())->getCollections();
        $this->assertCount(1, $collections);
        $this->assertSame($collection->getId(), $collections->first()->getCollection()->getId());
    }

    /**
     * An asset of OWNER whose only rendition used as source follows a private policy,
     * and a collection of its workspace OWNER can add assets to.
     *
     * @return array{0: Asset, 1: RenditionPolicy, 2: Collection}
     */
    private function createAssetWithAPrivateSource(): array
    {
        $workspace = $this->createOwnedWorkspace('custom_owner');
        $this->addUserOnWorkspace(self::OWNER, $workspace->getId());

        $source = $this->createFile($workspace);
        $asset = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setSource($source);
        self::getEntityManager()->flush();

        $policy = $this->createRenditionPolicy($workspace, 'Private', public: false);
        $definition = $this->createRenditionDefinition($workspace, $policy, 'original', ['useAsSource' => true]);
        $this->createAssetRendition($asset, $definition, $source);

        $collection = $this->createCollection(['workspace' => $workspace]);
        $this->grantUserOnObject(self::OWNER, $collection, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);

        return [$asset, $policy, $collection];
    }

    /**
     * @param Asset[] $assets
     */
    private function copy(array $assets, Collection $collection, string $userId, bool $byReference = false): void
    {
        $this->request('POST', '/assets/copy', $userId, [
            'ids' => array_map(static fn (Asset $asset): string => $asset->getId(), $assets),
            'destination' => '/collections/'.$collection->getId(),
            'byReference' => $byReference,
        ]);
    }

    private function countAssets(): int
    {
        return self::getEntityManager()->getRepository(Asset::class)->count([]);
    }
}
