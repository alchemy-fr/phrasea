<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Collection;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface as Privacy;
use App\Tests\Functional\AbstractSearchTestCase;
use Elastica\Document;

/**
 * GET /collections (Elasticsearch for admins and for any parent/query filter,
 * the collection_access table for the root collections of regular users).
 */
final class CollectionListTest extends AbstractSearchTestCase
{
    use CollectionListTestTrait;

    public function testAdminListsRootCollectionsWithTheirChildren(): void
    {
        $workspace = $this->createTestWorkspace();
        $b = $this->createCollection(['workspace' => $workspace, 'name' => 'b root']);
        $a = $this->createCollection(['workspace' => $workspace, 'name' => 'A root']);
        foreach (['A2', 'A1', 'A3'] as $name) {
            $child = $this->createCollection(['workspace' => $workspace, 'name' => $name, 'parent' => $a]);
        }
        $this->createCollection(['workspace' => $workspace, 'name' => 'Deep', 'parent' => $child]);
        $this->reindex();

        $response = $this->request('GET', '/collections', self::ADMIN);
        $this->assertResponseStatusCodeSame(200);
        $data = $response->toArray();
        $this->assertSame(2, $data['totalItems']);
        // Sorted by name, case insensitive
        $this->assertSame(['A root', 'b root'], array_column($data['member'], 'name'));

        [$first, $second] = $data['member'];
        $this->assertSame(['A1', 'A2', 'A3'], array_column($first['children'], 'name'));
        $this->assertSame([], $second['children']);
        // Children are embedded on one level only
        foreach ($first['children'] as $child) {
            $this->assertArrayNotHasKey('children', $child);
        }
        // List items carry their capabilities, but not the read-only fields
        $this->assertArrayHasKey('capabilities', $first);
        $this->assertArrayNotHasKey('owner', $first);
        $this->assertArrayNotHasKey('absolutePath', $first);
        $this->assertSame($b->getId(), $second['id']);

        $response = $this->request('GET', '/collections?childrenLimit=2', self::ADMIN);
        $this->assertSame(['A1', 'A2'], array_column($response->toArray()['member'][0]['children'], 'name'));
    }

    public function testChildCreatedThroughApiIsEmbeddedInItsParent(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root']);
        $this->reindex();

        $this->assertSame([[]], array_column($this->list(self::ADMIN, []), 'children'));

        $this->request('POST', '/collections', self::USER, [
            'json' => [
                'name' => 'New child',
                'parent' => '/collections/'.$root->getId(),
            ],
        ]);
        $this->assertResponseStatusCodeSame(201);
        self::waitForESIndex('collection');

        $members = $this->list(self::ADMIN, []);
        $this->assertSame(['Root'], array_column($members, 'name'));
        $this->assertSame(['New child'], array_column($members[0]['children'], 'name'));
    }

    public function testMovedCollectionIsListedUnderItsNewParent(): void
    {
        [$source, $moved, $target] = $this->createMoveFixtures();

        $this->request('PUT', '/collections/'.$moved->getId().'/move/'.$target->getId(), self::USER, [
            'json' => [],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');

        $this->assertSame(['Moved'], $this->listNames(self::USER, ['parent' => $target->getId()]));
        $this->assertSame([], $this->listNames(self::USER, ['parent' => $source->getId()]));

        $this->request('PUT', '/collections/'.$moved->getId().'/move/root', self::USER, [
            'json' => [],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');

        $this->assertSame([], $this->listNames(self::USER, ['parent' => $target->getId()]));
        $this->assertSame(['Moved', 'Source', 'Target'], $this->listNames(self::ADMIN, []));
    }

    public function testMovedCollectionIsEmbeddedInItsNewParent(): void
    {
        [$source, $moved, $target] = $this->createMoveFixtures();

        $this->request('PUT', '/collections/'.$moved->getId().'/move/'.$target->getId(), self::USER, [
            'json' => [],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');

        $members = $this->list(self::ADMIN, []);
        $this->assertSame(['Source', 'Target'], array_column($members, 'name'));
        $this->assertSame(['Moved'], array_column($members[1]['children'], 'name'));
        $this->assertFalse($this->getIndexedHasChildren($source));
        $this->assertTrue($this->getIndexedHasChildren($target));
    }

    /**
     * @return Collection[] Source, Moved (child of Source) and Target (a leaf)
     */
    private function createMoveFixtures(): array
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $source = $this->createCollection(['workspace' => $workspace, 'name' => 'Source']);
        $moved = $this->createCollection(['workspace' => $workspace, 'name' => 'Moved', 'parent' => $source]);
        $target = $this->createCollection(['workspace' => $workspace, 'name' => 'Target']);
        $this->reindex();

        return [$source, $moved, $target];
    }

    public function testPagination(): void
    {
        $workspace = $this->createTestWorkspace();
        foreach (['C', 'A', 'B'] as $name) {
            $this->createCollection(['workspace' => $workspace, 'name' => $name, 'no_flush' => true]);
        }
        self::getEntityManager()->flush();
        $this->reindex();

        $response = $this->request('GET', '/collections?limit=2', self::ADMIN);
        $data = $response->toArray();
        $this->assertSame(3, $data['totalItems']);
        $this->assertSame(['A', 'B'], array_column($data['member'], 'name'));
        $this->assertArrayHasKey('next', $data['view']);

        $response = $this->request('GET', '/collections?limit=2&page=2', self::ADMIN);
        $this->assertSame(['C'], array_column($response->toArray()['member'], 'name'));
    }

    public function testWorkspacesFilter(): void
    {
        $ws1 = $this->createTestWorkspace();
        $ws2 = $this->createTestWorkspace();
        $this->createCollection(['workspace' => $ws1, 'name' => 'In 1']);
        $this->createCollection(['workspace' => $ws2, 'name' => 'In 2']);
        $this->reindex();

        $response = $this->request('GET', '/collections', self::ADMIN, [
            'query' => ['workspaces' => [$ws2->getId()]],
        ]);
        $this->assertSame(['In 2'], array_column($response->toArray()['member'], 'name'));

        // A plain string is accepted as well
        $response = $this->request('GET', '/collections?workspaces='.$ws1->getId(), self::ADMIN);
        $this->assertSame(['In 1'], array_column($response->toArray()['member'], 'name'));
    }

    public function testDeepListsTheDescendantsOfTheParent(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root']);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Child', 'parent' => $root]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Grand child', 'parent' => $child]);
        $this->reindex();

        $this->assertSame(['Child'], $this->listNames(self::USER, ['parent' => $root->getId(), 'deep' => 'false']));
        $this->assertSame(['Child', 'Grand child'], $this->listNames(self::USER, ['parent' => $root->getId(), 'deep' => 'true']));
        $this->assertSame(['Child'], $this->listNames(self::USER, ['parent' => $root->getId(), 'query' => 'child', 'deep' => 'false']));

        $this->request('GET', '/collections', self::USER, ['query' => ['parent' => $root->getId(), 'deep' => 'maybe']]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testParentFilterListsDirectChildrenOnly(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root']);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Child', 'parent' => $root]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Grand child', 'parent' => $child]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Other root']);
        $this->reindex();

        $response = $this->request('GET', '/collections', self::USER, [
            'query' => ['parent' => $root->getId()],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $data = $response->toArray();
        $this->assertSame(['Child'], array_column($data['member'], 'name'));
        $this->assertSame(['Grand child'], array_column($data['member'][0]['children'], 'name'));

        // "parents" with a single value is equivalent
        $response = $this->request('GET', '/collections', self::USER, [
            'query' => ['parents' => [$child->getId()]],
        ]);
        $this->assertSame(['Grand child'], array_column($response->toArray()['member'], 'name'));
    }

    public function testParentFilterAppliesPermissions(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        // The parent itself needs not be readable
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Secret child', 'parent' => $root]);
        $mine = $this->createCollection(['workspace' => $workspace, 'name' => 'My child', 'parent' => $root, 'ownerId' => self::USER]);
        $shared = $this->createCollection(['workspace' => $workspace, 'name' => 'Shared child', 'parent' => $root]);
        $open = $this->createCollection(['workspace' => $workspace, 'name' => 'Open child', 'parent' => $root]);
        $this->setCollectionPrivacy($open, Privacy::PUBLIC_IN_WORKSPACE);
        $this->grantUserOnObject(self::USER, $shared, PermissionInterface::VIEW);
        $this->reindex();

        $this->assertSame(['My child', 'Open child', 'Shared child'], $this->listNames(self::USER, ['parent' => $root->getId()]));
        $this->assertSame(['My child', 'Open child', 'Secret child', 'Shared child'], $this->listNames(self::ADMIN, ['parent' => $root->getId()]));
        // Not a member of the workspace
        $this->assertSame([], $this->listNames(self::OTHER, ['parent' => $root->getId()]));
        $this->assertSame([], $this->listNames(self::ANONYMOUS, ['parent' => $root->getId()]));
    }

    public function testChildrenInheritTheVisibilityOfTheirAncestors(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root']);
        $this->setCollectionPrivacy($root, Privacy::PRIVATE_IN_WORKSPACE);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Secret child', 'parent' => $root]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Secret grand child', 'parent' => $child]);
        $shared = $this->createCollection(['workspace' => $workspace, 'name' => 'Shared root']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Child of shared', 'parent' => $shared]);
        $this->grantUserOnObject(self::USER, $shared, PermissionInterface::VIEW);
        $this->reindex();

        $this->assertSame(['Secret child'], $this->listNames(self::USER, ['parent' => $root->getId()]));
        $this->assertSame(['Secret grand child'], $this->listNames(self::USER, ['parent' => $child->getId()]));
        $this->assertSame(['Child of shared'], $this->listNames(self::USER, ['parent' => $shared->getId()]));
        $this->assertSame([], $this->listNames(self::OTHER, ['parent' => $shared->getId()]));
    }

    public function testUnknownParent(): void
    {
        $this->markTestIncomplete('BUG: CollectionSearch::applyFilters() (src/Elasticsearch/CollectionSearch.php:118) drops unknown parent IDs: the empty bool query matches everything and no pathDepth filter is applied, so "?parent=<unknown>" lists every collection of every depth');

        // @phpstan-ignore deadCode.unreachable (reproduction of the bug, runs once it is fixed)
        $workspace = $this->createTestWorkspace();
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Child', 'parent' => $root]);
        $this->reindex();

        $this->assertSame([], $this->listNames(self::ADMIN, ['parent' => '00000000-0000-4000-8000-000000000000']));
    }

    public function testQuerySearchesDescendantsOfParent(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Holidays']);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Summer holidays', 'parent' => $root]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Beach holidays', 'parent' => $child]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Work', 'parent' => $child]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Other holidays']);
        $this->reindex();

        $response = $this->request('GET', '/collections', self::USER, [
            'query' => ['parent' => $root->getId(), 'query' => 'holidays'],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $members = $response->toArray()['member'];
        $this->assertSame(['Beach holidays', 'Summer holidays'], array_column($members, 'name'));
        $this->assertStringContainsString('[hl]', $members[0]['nameHighlight']);
    }

    public function testQuerySearchesNestedCollections(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Holidays']);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Summer holidays', 'parent' => $root]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Beach holidays', 'parent' => $child]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Work', 'parent' => $child]);
        $this->reindex();

        $this->assertSame(['Beach holidays', 'Holidays', 'Summer holidays'], $this->listNames(self::USER, ['query' => 'holidays']));
        $this->assertSame(['Holidays'], $this->listNames(self::USER, ['query' => 'holidays', 'deep' => 'false']));

        $members = $this->list(self::USER, ['query' => 'summer']);
        $this->assertSame(['Summer holidays'], array_column($members, 'name'));
        $this->assertSame('[hl]Summer[/hl] holidays', $members[0]['nameHighlight']);
    }

    public function testQueryOnNestedCollectionsAppliesPermissions(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Project root']);
        $this->setCollectionPrivacy($root, Privacy::PRIVATE_IN_WORKSPACE);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Project inherited', 'parent' => $root]);
        $secretRoot = $this->createCollection(['workspace' => $workspace, 'name' => 'Secret root']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Project secret', 'parent' => $secretRoot]);
        $shared = $this->createCollection(['workspace' => $workspace, 'name' => 'Project shared', 'parent' => $secretRoot]);
        $this->grantUserOnObject(self::USER, $shared, PermissionInterface::VIEW);
        $this->reindex();

        $this->assertSame(['Project inherited', 'Project root', 'Project shared'], $this->listNames(self::USER, ['query' => 'project']));
        $this->assertSame(['Project inherited', 'Project root', 'Project secret', 'Project shared'], $this->listNames(self::ADMIN, ['query' => 'project']));
        $this->assertSame([], $this->listNames(self::OTHER, ['query' => 'project']));
        $this->assertSame([], $this->listNames(self::ANONYMOUS, ['query' => 'project']));
    }

    /**
     * "query" is a search-as-you-type: the last word matches as a prefix, every word is required.
     */
    public function testQueryMatchesWordPrefixes(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Demo user']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'User guide']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Academic']);
        $this->reindex();

        $this->assertSame(['Demo user'], $this->listNames(self::USER, ['query' => 'dem']));
        $this->assertSame(['Demo user'], $this->listNames(self::USER, ['query' => 'DEMO us']));
        $this->assertSame(['Demo user', 'User guide'], $this->listNames(self::USER, ['query' => 'use']));
        $this->assertSame(['User guide'], $this->listNames(self::USER, ['query' => 'user gu']));
        $this->assertSame([], $this->listNames(self::USER, ['query' => 'emo']));
        $this->assertSame([], $this->listNames(self::USER, ['query' => 'demo guide']));

        $members = $this->list(self::USER, ['query' => 'dem']);
        $this->assertSame('[hl]Dem[/hl]o user', $members[0]['nameHighlight']);
        $members = $this->list(self::USER, ['query' => 'DEMO us']);
        $this->assertSame('[hl]Demo[/hl] [hl]us[/hl]er', $members[0]['nameHighlight']);
    }

    /**
     * The partial highlight relies on edge n-grams of a limited length: a longer word typed in full
     * is highlighted as a whole word.
     */
    public function testQueryHighlightsLongWordsInFull(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Photographies anciennes']);
        $this->reindex();

        $members = $this->list(self::USER, ['query' => 'photog']);
        $this->assertSame('[hl]Photog[/hl]raphies anciennes', $members[0]['nameHighlight']);
        $members = $this->list(self::USER, ['query' => 'photographies']);
        $this->assertSame('[hl]Photographies[/hl] anciennes', $members[0]['nameHighlight']);
    }

    public function testQuerySearchesRootCollectionsByName(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Holidays 2024']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Work']);
        $this->reindex();

        $this->assertSame(['Holidays 2024'], $this->listNames(self::USER, ['query' => 'holidays']));
        $this->assertSame([], $this->listNames(self::OTHER, ['query' => 'holidays']));
    }

    /**
     * "query" also matches any translation of the name (accent-insensitive), and highlights the
     * displayed name, which is the translation in the user locale.
     */
    public function testQuerySearchesTranslatedNames(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Caption',
            'translations' => ['name' => ['fr' => 'Légende', 'de' => 'Bildunterschrift']],
        ]);
        $this->createCollection([
            'workspace' => $workspace,
            'name' => 'Emptied',
            'translations' => ['name' => ['fr' => '']],
        ]);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Work']);
        $this->reindex();

        $this->assertSame(['Caption'], $this->listNames(self::USER, ['query' => 'Légende']));
        $this->assertSame(['Caption'], $this->listNames(self::USER, ['query' => 'legende']));
        $this->assertSame(['Caption'], $this->listNames(self::USER, ['query' => 'bildunterschrift']));
        $this->assertSame(['Emptied'], $this->listNames(self::USER, ['query' => 'emptied']));
        $this->assertSame([], $this->listNames(self::USER, ['query' => 'fr']));
        $this->assertSame([], $this->listNames(self::OTHER, ['query' => 'legende']));

        $members = $this->request('GET', '/collections', self::USER, [
            'query' => ['query' => 'legende'],
            'headers' => ['X-Data-Locale' => 'fr'],
        ])->toArray()['member'];
        $this->assertSame('Légende', $members[0]['displayName']);
        $this->assertSame('[hl]Légende[/hl]', $members[0]['nameHighlight']);

        $members = $this->request('GET', '/collections', self::USER, [
            'query' => ['query' => 'leg'],
            'headers' => ['X-Data-Locale' => 'fr'],
        ])->toArray()['member'];
        $this->assertSame('[hl]Lég[/hl]ende', $members[0]['nameHighlight']);

        // The displayed name does not match: no highlight
        $members = $this->request('GET', '/collections', self::USER, [
            'query' => ['query' => 'legende'],
            'headers' => ['X-Data-Locale' => 'en', 'Accept-Language' => 'en'],
        ])->toArray()['member'];
        $this->assertSame('Caption', $members[0]['displayName']);
        $this->assertArrayNotHasKey('nameHighlight', $members[0]);
    }

    public function testTrashedCollectionsAreListedInTrashOnly(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $trashed = $this->createCollection(['workspace' => $workspace, 'name' => 'Trashed']);
        $this->createCollection(['workspace' => $workspace, 'name' => 'Kept']);
        $this->reindex();

        $this->request('POST', '/collections/delete-multiple', self::USER, [
            'json' => ['ids' => [$trashed->getId()]],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');

        $this->assertSame(['Kept'], $this->listNames(self::ADMIN, []));
        $this->assertSame(['Trashed'], $this->listNames(self::ADMIN, ['query' => 'in:trash']));
        $this->assertSame(['Kept', 'Trashed'], $this->listNames(self::ADMIN, ['query' => 'in:all']));

        $this->request('POST', '/collections/restore-multiple', self::USER, [
            'json' => ['ids' => [$trashed->getId()]],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');

        $this->assertSame([], $this->listNames(self::ADMIN, ['query' => 'in:trash']));
        $this->assertSame(['Kept', 'Trashed'], $this->listNames(self::ADMIN, []));
    }

    /**
     * A collection in the trash is only readable with the DELETE permission (see CollectionVoter).
     */
    public function testTrashOnlyListsTheCollectionsTheUserMayDelete(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        $readable = $this->createCollection(['workspace' => $workspace, 'name' => 'Readable']);
        $this->setCollectionPrivacy($readable, Privacy::PUBLIC_IN_WORKSPACE);
        $mine = $this->createCollection(['workspace' => $workspace, 'name' => 'Mine', 'ownerId' => self::USER]);
        $this->reindex();

        $this->assertSame(['Mine', 'Readable'], $this->listNames(self::USER, ['query' => 'in:all']));

        $this->request('POST', '/collections/delete-multiple', self::ADMIN, [
            'json' => ['ids' => [$readable->getId(), $mine->getId()]],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');

        $this->assertSame(['Mine'], $this->listNames(self::USER, ['query' => 'in:trash']));
        $this->assertSame(['Mine'], $this->listNames(self::USER, ['query' => 'in:all']));
        $this->assertSame(['Mine', 'Readable'], $this->listNames(self::ADMIN, ['query' => 'in:trash']));
        $this->assertSame([], $this->listNames(self::OTHER, ['query' => 'in:trash']));
    }

    /**
     * The voter has the last word over the index: a document granting more than the
     * database (stale index) does not expose the collection.
     */
    public function testStaleDocumentDoesNotExposeTheCollection(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        $secret = $this->createCollection(['workspace' => $workspace, 'name' => 'Secret']);
        $secretRoot = $this->createCollection(['workspace' => $workspace, 'name' => 'Secret root']);
        $secretChild = $this->createCollection(['workspace' => $workspace, 'name' => 'Secret child', 'parent' => $secretRoot]);
        $this->reindex();

        $this->assertSame([], $this->listNames(self::USER, ['query' => 'secret']));

        $index = self::$documentIndices['collection'];
        foreach ([$secret, $secretChild] as $collection) {
            $data = $index->getDocument($collection->getId())->getData();
            $data['users'][] = self::USER;
            $index->addDocument(new Document($collection->getId(), $data));
        }
        self::waitForESIndex('collection');

        $response = $this->request('GET', '/collections', self::USER, [
            'query' => ['query' => 'secret'],
        ]);
        $data = $response->toArray();
        $this->assertSame([], $data['member']);
        // The total remains the one of Elasticsearch
        $this->assertSame(2, $data['totalItems']);

        $this->assertSame([], $this->listNames(self::USER, ['parent' => $secretRoot->getId()]));
        $this->assertSame(['Secret', 'Secret child', 'Secret root'], $this->listNames(self::ADMIN, ['query' => 'secret']));
    }

    /**
     * The "hasChildren" flag of a document ignores the children in the trash.
     */
    public function testTrashedChildrenAreNotCountedAsChildren(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $parent = $this->createCollection(['workspace' => $workspace, 'name' => 'Parent']);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Child', 'parent' => $parent]);
        $this->reindex();
        $this->assertTrue($this->getIndexedHasChildren($parent));

        $this->request('POST', '/collections/delete-multiple', self::USER, [
            'json' => ['ids' => [$child->getId()]],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');
        $this->assertFalse($this->getIndexedHasChildren($parent));
        $this->assertSame(['Parent'], $this->listNames(self::ADMIN, []));

        $this->request('POST', '/collections/restore-multiple', self::USER, [
            'json' => ['ids' => [$child->getId()]],
        ]);
        $this->assertResponseStatusCodeSame(204);
        self::waitForESIndex('collection');
        $this->assertTrue($this->getIndexedHasChildren($parent));
        $this->assertSame(['Child'], array_column($this->list(self::ADMIN, [])[0]['children'], 'name'));
    }

    public function testAdminRootsAreInNaturalOrder(): void
    {
        $workspace = $this->createTestWorkspace();
        $this->createNamedCollections($workspace);
        $this->reindex();

        $members = $this->list(self::ADMIN, []);
        $this->assertSame(self::SORTED_NAMES, array_column($members, 'name'));
        $this->assertOrderedByDisplayName($members);

        // Same order across pages
        $this->assertSame(array_slice(self::SORTED_NAMES, 5, 5), $this->listOrderedNames(self::ADMIN, ['limit' => 5, 'page' => 2]));
    }

    public function testChildrenAreInNaturalOrder(): void
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER, self::OTHER]]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root', 'ownerId' => self::USER]);
        $this->createNamedCollections($workspace, ['parent' => $root, 'ownerId' => self::USER]);
        $sharedRoot = $this->createCollection(['workspace' => $workspace, 'name' => 'Shared root']);
        foreach ($this->createNamedCollections($workspace, ['parent' => $sharedRoot]) as $i => $collection) {
            if (0 === $i % 2) {
                $this->grantUserOnObject(self::USER, $collection, PermissionInterface::VIEW);
            } else {
                $this->grantGroupOnObject(self::GROUP, $collection, PermissionInterface::VIEW);
            }
        }
        $this->reindex();

        $members = $this->list(self::USER, ['parent' => $root->getId()]);
        $this->assertSame(self::SORTED_NAMES, array_column($members, 'name'));
        $this->assertOrderedByDisplayName($members);
        $this->assertSame(self::SORTED_NAMES, $this->listOrderedNames(self::ADMIN, ['parent' => $root->getId()]));

        [$sharedWithUser, $sharedWithGroup] = self::splitSharedNames();
        $this->assertSame($sharedWithUser, $this->listOrderedNames(self::USER, ['parent' => $sharedRoot->getId()], ['groups' => []]));
        $this->assertSame($sharedWithGroup, $this->listOrderedNames(self::OTHER, ['parent' => $sharedRoot->getId()], ['groups' => [self::GROUP]]));
        $this->assertSame(self::SORTED_NAMES, $this->listOrderedNames(self::USER, ['parent' => $sharedRoot->getId()], ['groups' => [self::GROUP]]));

        // Children embedded in their root
        $members = $this->list(self::ADMIN, []);
        $this->assertSame(['Root', 'Shared root'], array_column($members, 'name'));
        $this->assertSame(self::SORTED_NAMES, array_column($members[0]['children'], 'name'));
        $this->assertOrderedByDisplayName($members[0]['children']);
        $this->assertSame(self::SORTED_NAMES, array_column($members[1]['children'], 'name'));
    }

    /**
     * The order is the one of the displayed name, in the locale of the user.
     */
    public function testTranslatedNamesAreSortedAsDisplayed(): void
    {
        $root = $this->createTranslatedCollections([
            ['Caption', ['fr' => 'Légende']],
            ['Zoo', ['fr' => 'Animaux']],
            ['Beach', null],
        ]);

        foreach ([
            'fr' => ['Animaux', 'Beach', 'Légende'],
            'fr-CA' => ['Animaux', 'Beach', 'Légende'],
            'en' => ['Beach', 'Caption', 'Zoo'],
        ] as $locale => $expected) {
            $headers = ['X-Data-Locale' => $locale];
            foreach ([
                [self::ADMIN, []],
                [self::USER, []],
                [self::USER, ['parent' => $root->getId()]],
            ] as [$userId, $query]) {
                $members = $this->list($userId, $query, $headers);
                $this->assertSame($expected, self::withoutRoot(array_column($members, 'displayName')), $locale);
                $this->assertOrderedByDisplayName($members, $locale);
            }
        }
    }

    public function testTranslatedNamesInTheWorkspaceFallbackLocales(): void
    {
        $root = $this->createTranslatedCollections([
            ['Alpha', ['en' => 'Xylo']],
            ['Mike', ['en_US' => 'Charlie']],
            ['Beta', null],
            ['Zulu', null],
        ], ['de', 'en']);

        // "it" falls back to the workspace locales: "en" of Alpha, the first "en_*" of Mike
        foreach (['it', 'en'] as $locale) {
            $headers = ['X-Data-Locale' => $locale, 'Accept-Language' => $locale];
            foreach ([
                [self::ADMIN, []],
                [self::USER, []],
                [self::USER, ['parent' => $root->getId()]],
            ] as [$userId, $query]) {
                $members = $this->list($userId, $query, $headers);
                $this->assertSame(['Beta', 'Mike', 'Alpha', 'Zulu'], self::withoutRoot(array_column($members, 'name')), $locale);
                $this->assertOrderedByDisplayName($members, $locale);
            }
        }
    }

    /**
     * The Elasticsearch sort script picks the translation of the displayed name (LocaleUtil::getBestLocale()).
     */
    public function testSortScriptPicksTheDisplayedTranslation(): void
    {
        $root = $this->createTranslatedCollections([
            ['n1', ['fr' => 'f1', 'fr_FR' => 'h5', 'en_US' => 'u3', 'en_GB' => 'g4', 'de' => 'd2']],
            ['n2', ['de' => 'd5', 'en_GB' => 'g1', 'en_US' => 'u4', 'fr_FR' => 'h2', 'fr' => 'f3']],
            ['n3', ['en_US' => 'u1', 'fr_FR' => 'h3', 'de' => 'd4']],
            ['n4', ['fr_FR' => 'h4', 'en_GB' => 'g5', 'fr' => 'f2']],
            ['n5', ['en_GB' => 'g2', 'en_US' => 'u5', 'fr' => 'f5', 'de' => 'd1']],
            ['n6', ['fr' => 'f4', 'de' => 'd3', 'en_US' => 'u2']],
            ['n7', ['fr_FR' => 'h1', 'de' => 'd6']],
            ['n8', ['fr' => 'f6', 'fr_CA' => 'c0']],
            ['n0', null],
        ]);

        $orders = [];
        foreach (['', 'fr', 'fr_CA', 'en', 'en, fr-FR', 'en, en-GB', 'de-AT'] as $languages) {
            $headers = '' !== $languages ? ['Accept-Language' => $languages] : [];
            foreach ([
                [self::ADMIN, []],
                [self::USER, []],
                [self::USER, ['parent' => $root->getId()]],
            ] as [$userId, $query]) {
                $members = $this->list($userId, $query, $headers);
                $this->assertCount([] === $query ? 10 : 9, $members);
                $this->assertOrderedByDisplayName($members, $languages);
                $orders[implode(',', array_column($members, 'displayName'))] = true;
            }
        }
        // The languages do pick different translations
        $this->assertGreaterThan(10, count($orders));
    }

    /**
     * A collection created through the API is listed at the place the client inserts it at.
     */
    public function testOrderAfterCreationIsTheOrderAfterReload(): void
    {
        $workspace = $this->createTestWorkspace(['ownerId' => self::USER]);
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root', 'ownerId' => self::USER]);
        $this->createCollectionAccess($root, self::USER, Privacy::SECRET);
        $this->reindex();

        $headers = ['X-Data-Locale' => 'fr'];
        $children = [];
        $roots = [];
        foreach (['Lot 10', 'lot 2', 'Été 2024', 'ete 2023', 'Zèbre', 'Lot 1', 'Lot 1'] as $i => $name) {
            $translations = 0 === $i ? ['name' => ['fr' => 'Avant tout']] : null;
            $children[] = $this->request('POST', '/collections', self::USER, [
                'headers' => $headers,
                'json' => [
                    'name' => $name,
                    'parent' => '/collections/'.$root->getId(),
                    'translations' => $translations,
                ],
            ])->toArray();
            $this->assertResponseStatusCodeSame(201);
            $roots[] = $this->request('POST', '/collections', self::USER, [
                'headers' => $headers,
                'json' => [
                    'name' => $name,
                    'workspace' => '/workspaces/'.$workspace->getId(),
                    'translations' => $translations,
                ],
            ])->toArray();
            $this->assertResponseStatusCodeSame(201);
        }
        foreach ($roots as $created) {
            // collection_access is not computed on SQLite
            $this->createCollectionAccess($this->findCollection($created['id']), self::USER, Privacy::SECRET);
        }
        self::waitForESIndex('collection');

        $expected = array_column($this->sortLikeTheClient($children), 'id');
        $this->assertSame('Avant tout', $this->sortLikeTheClient($children)[0]['displayName']);
        $this->assertSame($expected, array_column($this->list(self::USER, ['parent' => $root->getId()], $headers), 'id'));

        $members = $this->list(self::USER, [], $headers);
        $this->assertSame(
            array_column($this->sortLikeTheClient([...$roots, ...array_filter($members, static fn (array $m): bool => $m['id'] === $root->getId())]), 'id'),
            array_column($members, 'id'),
        );
    }

    private function getIndexedHasChildren(Collection $collection): bool
    {
        return self::$documentIndices['collection']->getDocument($collection->getId())->getData()['hasChildren'];
    }

    private function reindex(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('collection');
    }

    /**
     * Creates the same collections as roots (readable by USER through collection_access) and as children of a "Root".
     *
     * @param array<array{0: string, 1: array<string, string>|null}> $cases           name and name translations
     * @param list<string>|null                                      $localeFallbacks
     *
     * @return Collection the "Root" collection
     */
    private function createTranslatedCollections(array $cases, ?array $localeFallbacks = null): Collection
    {
        $workspace = $this->createTestWorkspace(['members' => [self::USER]]);
        if (null !== $localeFallbacks) {
            $workspace->setLocaleFallbacks($localeFallbacks);
            self::getEntityManager()->flush();
        }
        $root = $this->createCollection(['workspace' => $workspace, 'name' => 'Root', 'ownerId' => self::USER]);
        $this->createCollectionAccess($root, self::USER, Privacy::SECRET);
        foreach ([null, $root] as $parent) {
            foreach ($cases as [$name, $translations]) {
                $collection = $this->createCollection([
                    'workspace' => $workspace,
                    'name' => $name,
                    'ownerId' => self::USER,
                    'parent' => $parent,
                    'translations' => null !== $translations ? ['name' => $translations] : null,
                ]);
                if (null === $parent) {
                    $this->createCollectionAccess($collection, self::USER, Privacy::SECRET);
                }
            }
        }
        $this->reindex();

        return $root;
    }

    /**
     * @param string[] $names
     *
     * @return string[]
     */
    private static function withoutRoot(array $names): array
    {
        return array_values(array_filter($names, static fn (string $name): bool => 'Root' !== $name));
    }
}
