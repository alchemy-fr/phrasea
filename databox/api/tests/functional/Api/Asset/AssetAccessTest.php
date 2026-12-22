<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Api\Model\Output\Audit\AssetAccessGrantOutput;
use App\Elasticsearch\AssetPermissionComputer;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Entity\Log\AuditLog;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Service\Asset\Audit\AssetAccessExplainer;
use App\Service\Workspace\TermsManager;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\AuditLog\AuditLogTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Who may see an asset and why (GET /assets/{id}/audit), and what a given user may do on it
 * (GET /assets/{id}/audit-access).
 */
class AssetAccessTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use AuditLogTestTrait;

    private const string ALICE = 'aaaaaaaa-fc1a-492b-9e76-c2e8e6979786';
    private const string BOB = 'bbbbbbbb-fc1a-492b-9e76-c2e8e6979786';
    private const string CAROL = 'cccccccc-fc1a-492b-9e76-c2e8e6979786';
    private const string DAVE = 'dddddddd-fc1a-492b-9e76-c2e8e6979786';
    private const string GROUP = KeycloakClientTestMock::GROUP_UID;
    private const string OTHER_GROUP = '66666666-fc1a-492b-9e76-c2e8e6979786';

    /**
     * @param callable(self): Asset $createAsset
     */
    #[DataProvider('getSetups')]
    public function testTheViewersAreTheOnesOfTheIndex(callable $createAsset): void
    {
        $id = $createAsset($this)->getId();
        $asset = $this->reloadAsset($id);
        $expected = self::getService(AssetPermissionComputer::class)->getAssetPermissionFields($asset);

        $access = self::getService(AssetAccessExplainer::class)->explain($asset);

        $users = [];
        $groups = [];
        foreach ($access->grants as $grant) {
            if (!in_array(AssetAccessExplainer::VIEW, $grant->permissions, true)) {
                continue;
            }
            match ($grant->principal) {
                AssetAccessGrantOutput::PRINCIPAL_USER => $users[] = $grant->user->id,
                AssetAccessGrantOutput::PRINCIPAL_ALL_USERS => $users[] = AccessControlEntryInterface::USER_WILDCARD,
                AssetAccessGrantOutput::PRINCIPAL_GROUP => $groups[] = $grant->group->id,
                AssetAccessGrantOutput::PRINCIPAL_ALL_GROUPS => $groups[] = AccessControlEntryInterface::USER_WILDCARD,
                default => throw new \UnexpectedValueException($grant->principal),
            };
        }

        $this->assertSame($expected->privacy, $access->privacy);
        $this->assertSame(self::normalizeIds($expected->permissions->users), self::normalizeIds($users));
        $this->assertSame(self::normalizeIds($expected->permissions->groups), self::normalizeIds($groups));
    }

    /**
     * @return array<string, array{0: callable(self): Asset}>
     */
    public static function getSetups(): array
    {
        return [
            'an owner only' => [static fn (self $test): Asset => $test->createAsset([
                'workspace' => $test->createOwnedWorkspace(),
                'ownerId' => self::ALICE,
            ])],
            'grants on the asset and its workspace' => [static function (self $test): Asset {
                $workspace = $test->createOwnedWorkspace();
                $asset = $test->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE, 'public' => true]);
                $test->grantUserOnObject(self::BOB, $asset, PermissionInterface::VIEW);
                $test->grantUserOnObject(self::CAROL, $asset, PermissionInterface::EDIT);
                $test->grantGroupOnObject(self::GROUP, $asset, PermissionInterface::OWNER);
                $test->grantUserOnObject(self::DAVE, $workspace, PermissionInterface::CHILD_VIEW);
                $test->grantGroupOnObject(self::OTHER_GROUP, $workspace, PermissionInterface::VIEW);
                $test->grantUserOnObject(AccessControlEntryInterface::USER_WILDCARD, $asset, PermissionInterface::VIEW);

                return $asset;
            }],
            'a reference collection with a parent, and another one' => [static function (self $test): Asset {
                $workspace = $test->createOwnedWorkspace();
                $parent = $test->createCollection(['workspace' => $workspace, 'ownerId' => self::BOB]);
                $parent->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
                $collection = $test->createCollection(['workspace' => $workspace, 'ownerId' => self::CAROL, 'parent' => $parent]);
                $other = $test->createCollection(['workspace' => $workspace, 'ownerId' => self::DAVE]);
                $asset = $test->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE, 'collectionId' => $collection->getId()]);
                $test->addAssetToCollection($other->getId(), $asset->getId());
                $test->grantGroupOnObject(self::GROUP, $parent, PermissionInterface::CHILD_VIEW);
                $test->grantGroupOnObject(self::OTHER_GROUP, $other, PermissionInterface::VIEW);
                $test->grantUserOnObject(self::OTHER, $collection, PermissionInterface::CHILD_EDIT);

                return $asset;
            }],
            'a private collection does not open its assets' => [static function (self $test): Asset {
                $workspace = $test->createOwnedWorkspace();
                $collection = $test->createCollection(['workspace' => $workspace, 'ownerId' => self::BOB]);
                $collection->setPrivacy(WorkspaceItemPrivacyInterface::PRIVATE);

                return $test->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE, 'collectionId' => $collection->getId()]);
            }],
            'a trashed collection opens nothing' => [static function (self $test): Asset {
                $workspace = $test->createOwnedWorkspace();
                $trashed = $test->createCollection(['workspace' => $workspace, 'ownerId' => self::BOB, 'public' => true]);
                $asset = $test->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE]);
                $test->addAssetToCollection($trashed->getId(), $asset->getId());
                $trashed->setDeletedAt(new \DateTimeImmutable());
                self::getEntityManager()->flush();

                return $asset;
            }],
            'a trashed reference collection' => [static function (self $test): Asset {
                $workspace = $test->createOwnedWorkspace();
                $trashed = $test->createCollection(['workspace' => $workspace, 'ownerId' => self::BOB, 'public' => true]);
                $asset = $test->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE, 'collectionId' => $trashed->getId()]);
                $trashed->setDeletedAt(new \DateTimeImmutable());
                self::getEntityManager()->flush();

                return $asset;
            }],
            'a member of a story' => [static fn (self $test): Asset => $test->createStoryMember(false)],
            'an asset created in a story' => [static fn (self $test): Asset => $test->createStoryMember(true)],
        ];
    }

    public function testTheOriginOfEachAccess(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $parent = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::BOB, 'name' => 'Parent']);
        $parent->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        $collection = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::CAROL, 'name' => 'Collection', 'parent' => $parent]);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE, 'collectionId' => $collection->getId()]);
        $linked = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::DAVE, 'name' => 'Linked']);
        $this->addAssetToCollection($linked->getId(), $asset->getId());
        $this->grantGroupOnObject(self::GROUP, $asset, PermissionInterface::VIEW | PermissionInterface::EDIT);
        $this->grantGroupOnObject(self::OTHER_GROUP, $workspace, PermissionInterface::CHILD_VIEW | PermissionInterface::CHILD_SHARE);

        $access = $this->getAccess($asset);

        $this->assertSame(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE, $access['privacy']);
        $this->assertSame('Parent', $access['privacySource']['name']);
        $this->assertSame(AssetStatusEnum::Accepted->value, $access['conditions']['status']);
        $this->assertFalse($access['conditions']['termsRequired']);

        $ownerPermissions = ['view', 'edit_attributes', 'edit', 'share', 'delete', 'owner'];
        $this->assertSame([
            self::ALICE.' owner asset' => $ownerPermissions,
            self::GROUP.' ace asset' => ['view', 'edit_attributes'],
            self::CAROL.' owner collection Collection' => $ownerPermissions,
            self::BOB.' owner collection Parent' => $ownerPermissions,
            self::DAVE.' owner collection Linked' => ['view'],
            self::OWNER.' owner workspace' => [...$ownerPermissions, 'edit_permissions'],
            self::OTHER_GROUP.' ace workspace' => ['view', 'share'],
        ], array_intersect_key($this->summarize($access), array_flip([
            self::ALICE.' owner asset',
            self::GROUP.' ace asset',
            self::CAROL.' owner collection Collection',
            self::BOB.' owner collection Parent',
            self::DAVE.' owner collection Linked',
            self::OWNER.' owner workspace',
            self::OTHER_GROUP.' ace workspace',
        ])));
    }

    /**
     * What the audit tells a user holds is what the voters grant them.
     *
     * @param callable(self, Asset, Collection, Workspace): void $grant
     */
    #[DataProvider('getGrants')]
    public function testThePermissionsAreTheOnesTheVotersGrant(callable $grant): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $collection = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::ALICE]);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::ALICE, 'collectionId' => $collection->getId()]);
        $grant($this, $asset, $collection, $workspace);
        self::getEntityManager()->flush();

        $told = [];
        foreach ($this->getAccess($asset)['grants'] as $item) {
            if (self::OTHER === ($item['user']['id'] ?? null) || 'all_users' === $item['principal']) {
                array_push($told, ...$item['permissions']);
            }
        }

        $voted = array_keys(array_filter($this->getUserAccess($asset, self::OTHER)['permissions']));
        $told = array_values(array_unique(array_diff($told, ['owner'])));
        sort($told);
        sort($voted);
        $this->assertSame($voted, $told);
    }

    /**
     * @return iterable<string, array{0: callable(self, Asset, Collection, Workspace): void}>
     */
    public static function getGrants(): iterable
    {
        yield 'owner of the asset' => [static fn (self $test, Asset $asset) => $asset->setOwnerId(self::OTHER)];
        yield 'owner of the collection' => [static fn (self $test, Asset $asset, Collection $collection) => $collection->setOwnerId(self::OTHER)];
        yield 'owner of the workspace' => [static fn (self $test, Asset $asset, Collection $collection, Workspace $workspace) => $workspace->setOwnerId(self::OTHER)];

        foreach (['VIEW', 'EDIT', 'DELETE', 'OPERATOR', 'OWNER', 'SHARE', 'CHILD_VIEW', 'CHILD_EDIT', 'CHILD_DELETE', 'CHILD_OPERATOR', 'CHILD_OWNER', 'CHILD_SHARE'] as $name) {
            $permission = \constant(PermissionInterface::class.'::'.$name);
            // The right to read the workspace is kept
            yield $name.' on the workspace' => [static fn (self $test, Asset $asset, Collection $collection, Workspace $workspace) => $test->grantUserOnObject(self::OTHER, $workspace, PermissionInterface::VIEW | $permission)];
            yield $name.' on the collection' => [static fn (self $test, Asset $asset, Collection $collection) => $test->grantUserOnObject(self::OTHER, $collection, $permission)];
            yield $name.' on the asset' => [static fn (self $test, Asset $asset) => $test->grantUserOnObject(self::OTHER, $asset, $permission)];
        }

        yield 'delegated permissions of an owned asset' => [static function (self $test, Asset $asset): void {
            $asset->setOwnerId(self::OTHER);
            $test->delegatePermissions(self::OTHER, $asset);
        }];
        yield 'delegated permissions without the ownership' => [static fn (self $test, Asset $asset) => $test->delegatePermissions(self::OTHER, $asset)];
        yield 'permissions delegated to everybody' => [static function (self $test, Asset $asset): void {
            $asset->setOwnerId(self::OTHER);
            $test->delegatePermissions(AccessControlEntryInterface::USER_WILDCARD, $asset);
        }];
    }

    public function testAnUnreadableSourceIsNotNamed(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $secret = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::BOB, 'name' => 'Secret collection']);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OTHER]);
        $this->addAssetToCollection($secret->getId(), $asset->getId());
        $this->delegatePermissions(self::OTHER, $asset);

        $response = $this->request('GET', '/assets/'.$asset->getId().'/audit', self::OTHER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringNotContainsString('Secret collection', $response->getContent());
        $this->assertStringNotContainsString($secret->getId(), $response->getContent());

        $hidden = array_values(array_filter($response->toArray()['access']['grants'], static fn (array $grant): bool => $grant['source']['hidden']));
        $this->assertCount(1, $hidden);
        $this->assertSame('collection', $hidden[0]['source']['type']);
        $this->assertSame(self::BOB, $hidden[0]['user']['id']);
    }

    public function testTestingAUserTakesTheRightToManageThePermissions(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER, 'public' => true]);
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $uri = '/assets/'.$asset->getId().'/audit-access';

        $this->request('GET', $uri.'?userId='.self::ADMIN, null);
        $this->assertResponseStatusCodeSame(401);
        // The tested user manages the permissions, not the one who asks
        $this->request('GET', $uri.'?userId='.self::ADMIN, self::OTHER);
        $this->assertResponseStatusCodeSame(403);
        $this->request('GET', $uri, self::OWNER);
        $this->assertResponseStatusCodeSame(400);
        $this->request('GET', $uri.'?userId=nobody', self::OWNER);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testAUserAllowedToReadTheAsset(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER, 'public' => true]);
        $this->purgeLogs();

        $access = $this->getUserAccess($asset, self::OTHER);
        $this->assertTrue($access['available']);
        $this->assertFalse($access['admin']);
        $this->assertSame(self::OTHER, $access['user']['id']);
        $this->assertSame([
            'view' => true,
            'edit_attributes' => false,
            'edit' => false,
            'share' => false,
            'delete' => false,
            'edit_permissions' => false,
        ], $access['permissions']);
        $this->assertSame([], $access['denials']);

        $access = $this->getUserAccess($asset, self::ADMIN);
        $this->assertTrue($access['admin']);
        $this->assertNotContains(false, $access['permissions']);

        $this->assertSame(0, self::getEntityManager()->getRepository(AuditLog::class)->count([]));
    }

    /**
     * @param callable(self, Asset, Workspace): void $refuse
     * @param string[]                               $denials
     */
    #[DataProvider('getDenials')]
    public function testWhyAUserIsRefused(bool $member, callable $refuse, array $denials): void
    {
        $workspace = $this->createOwnedWorkspace();
        if ($member) {
            $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        }
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER, 'public' => true]);
        $refuse($this, $asset, $workspace);
        self::getEntityManager()->flush();

        $access = $this->getUserAccess($asset, self::OTHER);
        $this->assertFalse($access['permissions']['view']);
        $this->assertSame($denials, $access['denials']);
    }

    /**
     * @return array<string, array{0: bool, 1: callable(self, Asset, Workspace): void, 2: string[]}>
     */
    public static function getDenials(): array
    {
        return [
            'workspace' => [false, static function (): void {}, ['workspace']],
            'terms' => [true, static function (self $test, Asset $asset, Workspace $workspace): void {
                self::getService(TermsManager::class)->updateTerms($workspace, 'Accept these terms.');
            }, ['terms']],
            'attribute filter' => [true, static function (self $test, Asset $asset, Workspace $workspace): void {
                $test->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Category', 'slug' => 'category']);
                self::getAttributeFilterManager()->saveRule($workspace, [self::OTHER], [], 'category = "press"');
            }, ['attribute_filter']],
            'trash' => [true, static fn (self $test, Asset $asset) => $asset->setDeletedAt(new \DateTimeImmutable()), ['deleted']],
            'quarantine' => [true, static fn (self $test, Asset $asset) => $asset->setStatus(AssetStatusEnum::Pending), ['quarantine']],
            'no grant' => [true, static fn (self $test, Asset $asset) => $asset->setPrivacy(WorkspaceItemPrivacyInterface::SECRET), ['no_grant']],
        ];
    }

    public function testADisabledUserIsNotAvailable(): void
    {
        $asset = $this->createAsset(['workspace' => $this->createOwnedWorkspace(), 'ownerId' => self::OWNER, 'public' => true]);

        $access = $this->getUserAccess($asset, KeycloakClientTestMock::DISABLED_USER_UID);
        $this->assertFalse($access['available']);
        $this->assertArrayNotHasKey('permissions', $access);
        $this->assertSame([], $access['denials']);
    }

    public function testTheSecurityContextIsRestored(): void
    {
        $asset = $this->createAsset(['workspace' => $this->createOwnedWorkspace(), 'ownerId' => self::OWNER, 'public' => true]);

        $this->getUserAccess($asset, self::ADMIN, self::OWNER);

        $this->assertSame(self::OWNER, self::getService(TokenStorageInterface::class)->getToken()?->getUserIdentifier());
    }

    private function delegatePermissions(string $userId, Asset $asset): void
    {
        self::getPermissionManager()->updateOrCreateAce(
            AccessControlEntryInterface::TYPE_USER_VALUE,
            $userId,
            'asset',
            $asset->getId(),
            0,
            [DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS],
        );
    }

    /**
     * An asset in a story, which is itself in a collection.
     */
    private function createStoryMember(bool $asReference): Asset
    {
        $em = self::getEntityManager();
        $workspace = $this->createOwnedWorkspace();
        $collection = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::DAVE, 'public' => true]);
        $story = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::BOB, 'collectionId' => $collection->getId()]);
        $storyCollection = new Collection();
        $storyCollection->setWorkspace($workspace);
        $storyCollection->setOwnerId(self::CAROL);
        $em->persist($storyCollection);
        $story->setStoryCollection($storyCollection);
        $em->flush();
        $this->grantGroupOnObject(self::GROUP, $story, PermissionInterface::VIEW | PermissionInterface::OPERATOR);
        $this->grantUserOnObject(self::OTHER, $storyCollection, PermissionInterface::VIEW);

        $asset = $this->createAsset([
            'workspace' => $workspace,
            'ownerId' => self::ALICE,
            ...($asReference ? ['collectionId' => $storyCollection->getId()] : []),
        ]);
        if (!$asReference) {
            $this->addAssetToCollection($storyCollection->getId(), $asset->getId());
        }

        return $asset;
    }

    /**
     * @param string[] $ids
     *
     * @return string[]
     */
    private static function normalizeIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $access
     *
     * @return array<string, string[]> the permissions by principal, reason and source
     */
    private function summarize(array $access): array
    {
        $summary = [];
        foreach ($access['grants'] as $grant) {
            $key = implode(' ', array_filter([
                $grant['user']['id'] ?? $grant['group']['id'] ?? $grant['principal'],
                $grant['reason'],
                $grant['source']['type'],
                'collection' === $grant['source']['type'] ? $grant['source']['name'] : null,
            ]));
            $summary[$key] = $grant['permissions'];
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function getAccess(Asset $asset): array
    {
        $response = $this->request('GET', '/assets/'.$asset->getId().'/audit', self::ADMIN);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray()['access'];
    }

    /**
     * @return array<string, mixed>
     */
    private function getUserAccess(Asset $asset, string $userId, string $as = self::ADMIN): array
    {
        $response = $this->request('GET', '/assets/'.$asset->getId().'/audit-access?userId='.$userId, $as);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray();
    }
}
