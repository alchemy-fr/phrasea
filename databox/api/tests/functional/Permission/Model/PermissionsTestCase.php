<?php

declare(strict_types=1);

namespace App\Tests\Functional\Permission\Model;

/**
 * Main invariant structure:
 *
 * Workspace "Sandbox" (owned by root)
 * |- Asset "Lost-root" (owned by root)
 * |- Asset "Lost-alice" (owned by alice)
 * |- Asset "Lost-bob" (owned by bob)
 * |- Collection "A" (owned by alice)
 * |  |- Asset "InA-root" (owned by root)
 * |  |- Asset "InA-alice" (owned by alice)
 * |  |- Asset "InA-bob" (owned by bob)
 * |  |- Collection "B" (owned by bob)
 * |  |  |- Asset "InB-root" (owned by root)
 * |  |  |- Asset "InB-alice" (owned by alice)
 * |  |  |- Asset "InB-bob" (owned by bob)
 *
 * Users:
 * - root: Owner of the workspace so should actually be able to do everything
 * - alice
 * - bob
 * - carol
 */
class PermissionsTestCase
{
    /**
     * @param list<int|string> $root
     * @param list<int|string> $a
     * @param list<int|string> $b
     * @param list<int|string> $lostRoot
     * @param list<int|string> $lostAlice
     * @param list<int|string> $lostBob
     * @param list<int|string> $inARoot
     * @param list<int|string> $inAAlice
     * @param list<int|string> $inABob
     * @param list<int|string> $inBRoot
     * @param list<int|string> $inBAlice
     * @param list<int|string> $inBBob
     */
    public function __construct(
        public string $name,
        // Username of user which we are testing permissions
        public string $username,
        public bool $inWorkspace = true,
        // Workspace permissions
        public array $root = [],

        // Collection "A" permissions
        public array $a = [],

        // Collection "B" permissions
        public array $b = [],

        // Asset "Lost-root"
        public array $lostRoot = [],

        // Asset "Lost-alice"
        public array $lostAlice = [],

        // Asset "Lost-bob"
        public array $lostBob = [],

        // Asset "InA-root"
        public array $inARoot = [],

        // Asset "InA-alice"
        public array $inAAlice = [],

        // Asset "InA-bob"
        public array $inABob = [],

        // Asset "InB-root"
        public array $inBRoot = [],

        // Asset "InB-alice"
        public array $inBAlice = [],

        // Asset "InB-bob"
        public array $inBBob = [],

        // Expectations of what user can do
        public bool $canViewRoot = true,
        public bool $canEditRoot = false,
        public bool $canDeleteRoot = false,
        public bool $canCreateCollectionInRoot = false,
        public bool $canCreateAssetInRoot = false,
        public bool $canViewA = false,
        public bool $canEditA = false,
        public bool $canEditPermA = false,
        public bool $canDeleteA = false,
        public bool $canCreateCollectionUnderA = false,
        public bool $canCreateAssetInA = false,
        public bool $canViewB = false,
        public bool $canEditB = false,
        public bool $canEditPermB = false,
        public bool $canDeleteB = false,
        public bool $canCreateCollectionUnderB = false,
        public bool $canCreateAssetInB = false,

        public AssetPermissions $assetLostRoot = new AssetPermissions(),
        public AssetPermissions $assetLostAlice = new AssetPermissions(),
        public AssetPermissions $assetLostBob = new AssetPermissions(),

        public AssetPermissions $assetInARoot = new AssetPermissions(),
        public AssetPermissions $assetInAAlice = new AssetPermissions(),
        public AssetPermissions $assetInABob = new AssetPermissions(),

        public AssetPermissions $assetInBRoot = new AssetPermissions(),
        public AssetPermissions $assetInBAlice = new AssetPermissions(),
        public AssetPermissions $assetInBBob = new AssetPermissions(),
    ) {
    }
}
