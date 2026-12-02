<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Collection;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\WorkspaceItemPrivacyInterface as Privacy;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * GET /collections of the root collections for regular users and anonymous: read from the
 * collection_access table, not from Elasticsearch (see CollectionListTest).
 */
final class CollectionRootListTest extends AbstractDataboxTestCase
{
    use CollectionListTestTrait;

    public function testWorkspacesFilterOnUserRootCollections(): void
    {
        $ws1 = $this->createTestWorkspace(['members' => [self::USER]]);
        $ws2 = $this->createTestWorkspace(['members' => [self::USER]]);
        $c1 = $this->createCollection(['workspace' => $ws1, 'name' => 'In 1', 'ownerId' => self::USER]);
        $c2 = $this->createCollection(['workspace' => $ws2, 'name' => 'In 2', 'ownerId' => self::USER]);
        // collection_access is not computed on SQLite
        $this->createCollectionAccess($c1, self::USER, Privacy::SECRET);
        $this->createCollectionAccess($c2, self::USER, Privacy::SECRET);

        $this->assertSame(['In 1', 'In 2'], $this->listOrderedNames(self::USER, []));

        $response = $this->request('GET', '/collections', self::USER, [
            'query' => ['workspaces' => [$ws2->getId()]],
        ]);
        $this->assertSame(['In 2'], array_column($response->toArray()['member'], 'name'));

        // Workspaces the user is not allowed in are ignored
        $ws3 = $this->createTestWorkspace();
        $c3 = $this->createCollection(['workspace' => $ws3, 'name' => 'In 3', 'ownerId' => self::USER]);
        $this->createCollectionAccess($c3, self::USER, Privacy::SECRET);
        $response = $this->request('GET', '/collections', self::USER, [
            'query' => ['workspaces' => [$ws3->getId()]],
        ]);
        $this->assertSame([], $response->toArray()['member']);
    }

    public function testScalarWorkspacesFilterOnUserRootCollections(): void
    {
        $ws1 = $this->createTestWorkspace(['members' => [self::USER]]);
        $ws2 = $this->createTestWorkspace(['members' => [self::USER]]);
        $c1 = $this->createCollection(['workspace' => $ws1, 'name' => 'In 1', 'ownerId' => self::USER]);
        $c2 = $this->createCollection(['workspace' => $ws2, 'name' => 'In 2', 'ownerId' => self::USER]);
        $this->createCollectionAccess($c1, self::USER, Privacy::SECRET);
        $this->createCollectionAccess($c2, self::USER, Privacy::SECRET);

        // A plain string is accepted on the root listing (no Elasticsearch) as well
        $this->assertSame(['In 2'], $this->listNames(self::USER, ['workspaces' => $ws2->getId()]));
    }

    public function testOwnerRootsAreInNaturalOrder(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        foreach ($this->createNamedCollections($workspace, ['ownerId' => self::USER]) as $collection) {
            // collection_access is not computed on SQLite
            $this->createCollectionAccess($collection, self::USER, Privacy::SECRET);
        }

        $members = $this->list(self::USER, []);
        $this->assertSame(self::SORTED_NAMES, array_column($members, 'name'));
        $this->assertOrderedByDisplayName($members);
    }

    public function testRootsSharedWithUserOrGroupAreInNaturalOrder(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER, self::OTHER]]);
        foreach ($this->createNamedCollections($workspace) as $i => $collection) {
            if (0 === $i % 2) {
                $this->grantUserOnObject(self::USER, $collection, PermissionInterface::VIEW);
                $this->createCollectionAccess($collection, self::USER, Privacy::SECRET);
            } else {
                $this->grantGroupOnObject(self::GROUP, $collection, PermissionInterface::VIEW);
                $this->createCollectionAccess($collection, self::GROUP, Privacy::SECRET);
            }
        }
        [$sharedWithUser, $sharedWithGroup] = self::splitSharedNames();

        $this->assertSame($sharedWithUser, $this->listOrderedNames(self::USER, [], ['groups' => []]));
        $this->assertSame($sharedWithGroup, $this->listOrderedNames(self::OTHER, [], ['groups' => [self::GROUP]]));
        $this->assertSame(self::SORTED_NAMES, $this->listOrderedNames(self::USER, [], ['groups' => [self::GROUP]]));
    }

    public function testPublicRootsAreInNaturalOrderForAnonymous(): void
    {
        $workspace = $this->createTestWorkspace(['public' => true]);
        foreach ($this->createNamedCollections($workspace, ['public' => true]) as $collection) {
            $this->createCollectionAccess($collection, null, Privacy::PUBLIC);
        }

        $members = $this->list(self::ANONYMOUS, []);
        $this->assertSame(self::SORTED_NAMES, array_column($members, 'name'));
        $this->assertOrderedByDisplayName($members);
    }

    public function testTrashedRootIsNotListedForUsers(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        $kept = $this->createCollection(['workspace' => $workspace, 'name' => 'Kept', 'ownerId' => self::USER]);
        $trashed = $this->createCollection(['workspace' => $workspace, 'name' => 'Trashed', 'ownerId' => self::USER]);
        $shared = $this->createCollection(['workspace' => $workspace, 'name' => 'Shared trashed']);
        $this->grantUserOnObject(self::USER, $shared, PermissionInterface::VIEW);
        foreach ([$kept, $trashed, $shared] as $collection) {
            $this->createCollectionAccess($collection, self::USER, Privacy::SECRET);
        }
        $this->assertSame(['Kept', 'Shared trashed', 'Trashed'], $this->listOrderedNames(self::USER, []));

        foreach ([$trashed->getId(), $shared->getId()] as $id) {
            $this->findCollection($id)->setDeletedAt(new \DateTimeImmutable());
            self::getEntityManager()->flush();
        }

        $this->assertSame(['Kept'], $this->listOrderedNames(self::USER, []));
    }

    public function testTrashedPublicRootIsNotListedForAnonymous(): void
    {
        $workspace = $this->createTestWorkspace(['public' => true]);
        $kept = $this->createCollection(['workspace' => $workspace, 'name' => 'Kept', 'public' => true]);
        $trashed = $this->createCollection(['workspace' => $workspace, 'name' => 'Trashed', 'public' => true]);
        foreach ([$kept, $trashed] as $collection) {
            $this->createCollectionAccess($collection, null, Privacy::PUBLIC);
        }
        $this->assertSame(['Kept', 'Trashed'], $this->listOrderedNames(self::ANONYMOUS, []));

        $this->findCollection($trashed->getId())->setDeletedAt(new \DateTimeImmutable());
        self::getEntityManager()->flush();

        $this->assertSame(['Kept'], $this->listOrderedNames(self::ANONYMOUS, []));
    }

    /**
     * Same thresholds as the READ of CollectionVoter: below "public", a collection
     * is only listed to authenticated users.
     */
    public function testAnonymousOnlyListsPublicRoots(): void
    {
        $workspace = $this->createTestWorkspace(['public' => true, 'members' => [self::USER]]);
        foreach ([Privacy::PRIVATE_IN_WORKSPACE, Privacy::PUBLIC_IN_WORKSPACE, Privacy::PRIVATE, Privacy::PUBLIC_FOR_USERS, Privacy::PUBLIC] as $privacy) {
            $collection = $this->createCollection(['workspace' => $workspace, 'name' => Privacy::KEYS[$privacy], 'no_flush' => true]);
            $collection->setPrivacy($privacy);
            $this->createCollectionAccess($collection, null, $privacy);
        }

        $this->assertSame(['public'], $this->listNames(self::ANONYMOUS, []));
        $this->assertSame(
            ['private', 'private_in_workspace', 'public', 'public_for_users', 'public_in_workspace'],
            $this->listNames(self::USER, []),
        );
    }
}
