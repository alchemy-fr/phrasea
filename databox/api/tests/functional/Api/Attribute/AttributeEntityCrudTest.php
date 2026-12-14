<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Attribute;

use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * /attribute-entities: the values of an entity list (a controlled vocabulary).
 *
 * The list editors (workspace editors) manage the values. Members may propose new
 * values when the list allows it: they stay pending until approved, unless the
 * list approves new values automatically.
 */
final class AttributeEntityCrudTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private Workspace $workspace;
    private EntityList $list;

    /**
     * USER owns (hence edits) the workspace, OTHER is a mere member.
     *
     * @param array<string, mixed> $listOptions
     */
    private function setUpScene(array $listOptions = []): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::USER]);
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
        $this->list = $this->createEntityList(array_merge(['name' => 'Colors'], $listOptions));
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string>
     */
    private function listValues(?string $userId, array $query = []): array
    {
        $response = $this->api('GET', '/attribute-entities', $userId, options: ['query' => $query]);
        $this->assertResponseStatusCodeSame(200);

        return array_column($response->toArray()['member'], 'value');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function postEntity(string $userId, array $data, bool $reuse = false): array
    {
        return $this->api('POST', '/attribute-entities', $userId, array_merge([
            'list' => '/entity-lists/'.$this->list->getId(),
        ], $data), options: $reuse ? ['query' => ['reuse' => 'true']] : [])->toArray(false);
    }

    private function findEntity(string $id): ?AttributeEntity
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(AttributeEntity::class, $id);
    }

    public function testListOnlyShowsApprovedValuesAndOwnProposals(): void
    {
        $this->setUpScene();
        $this->createEntity($this->list, 'Approved');
        $this->createEntity($this->list, 'Pending by OTHER', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => self::OTHER]);
        $this->createEntity($this->list, 'Pending by someone', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => 'someone']);
        $this->createEntity($this->list, 'Rejected', ['status' => AttributeEntity::STATUS_REJECTED, 'creatorId' => 'someone']);

        $this->assertEqualsCanonicalizing(['Approved', 'Pending by OTHER'], $this->listValues(self::OTHER));

        // Without the list filter, whoever may edit the attributes of the workspace (USER owns it)
        // also sees its pending values, to pick them; a mere member does not
        $this->assertEqualsCanonicalizing(['Approved', 'Pending by OTHER', 'Pending by someone'], $this->listValues(self::USER));

        // A list editor filtering on the list sees every status
        $this->assertEqualsCanonicalizing(
            ['Approved', 'Pending by OTHER', 'Pending by someone', 'Rejected'],
            $this->listValues(self::USER, ['list' => $this->list->getId()]),
        );
        $this->assertEqualsCanonicalizing(
            ['Approved', 'Pending by OTHER', 'Pending by someone', 'Rejected'],
            $this->listValues(self::USER, ['list' => '/entity-lists/'.$this->list->getId()]),
        );
        // ...not a mere member
        $this->assertEqualsCanonicalizing(
            ['Approved', 'Pending by OTHER'],
            $this->listValues(self::OTHER, ['list' => $this->list->getId()]),
        );
    }

    public function testListIsRestrictedToReadableWorkspaces(): void
    {
        $this->setUpScene();
        $this->createEntity($this->list, 'Mine');
        $foreignWorkspace = $this->createOtherWorkspace();
        $foreignList = $this->createEntityList(['name' => 'Foreign', 'workspace' => $foreignWorkspace]);
        $this->createEntity($foreignList, 'Foreign value');

        $this->assertSame(['Mine'], $this->listValues(self::OTHER));
        $this->assertEqualsCanonicalizing(['Mine', 'Foreign value'], $this->listValues(self::ADMIN));
        $this->assertSame([], $this->listValues(null), 'anonymous only reads public workspaces');

        $this->api('GET', '/attribute-entities', self::OTHER, options: ['query' => [
            'workspace' => '/workspaces/'.$foreignWorkspace->getId(),
        ]]);
        $this->assertResponseStatusCodeSame(403);

        $this->api('GET', '/attribute-entities', self::OTHER, options: ['query' => [
            'workspace' => '9b2a7f5e-0000-4000-8000-000000000000',
        ]]);
        $this->assertResponseStatusCodeSame(400);

        $this->api('GET', '/attribute-entities', self::OTHER, options: ['query' => [
            'list' => '9b2a7f5e-0000-4000-8000-000000000000',
        ]]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testListFiltersAndOrder(): void
    {
        $this->setUpScene();
        $otherList = $this->createEntityList(['name' => 'Shapes']);
        $this->createEntity($this->list, 'Dark blue');
        $this->createEntity($this->list, 'Red');
        $this->createEntity($this->list, 'Light blue');
        $this->createEntity($otherList, 'Blue square');

        $this->assertSame(['Dark blue', 'Light blue', 'Red'], $this->listValues(self::OTHER, [
            'list' => $this->list->getId(),
            'order' => ['value' => 'asc'],
        ]));
        $this->assertSame(['Red', 'Light blue', 'Dark blue'], $this->listValues(self::OTHER, [
            'list' => $this->list->getId(),
            'order' => ['value' => 'desc'],
        ]));
        $this->assertSame(['Blue square', 'Dark blue', 'Light blue'], $this->listValues(self::OTHER, [
            'value' => 'BLUE',
            'order' => ['value' => 'asc'],
        ]));
    }

    public function testListOrdersTheSiblingsByPositionThenValue(): void
    {
        $this->setUpScene(['isHierarchy' => true]);
        $americas = $this->createEntity($this->list, 'Americas');
        $parent = '/attribute-entities/'.$americas->getId();
        // Each added at the end of the children: their positions go against the order of their values
        $this->postEntity(self::USER, ['value' => 'Canada', 'parent' => $parent]);
        $this->postEntity(self::USER, ['value' => 'Brazil', 'parent' => $parent]);

        $this->assertSame(['Canada', 'Brazil'], $this->listValues(self::USER, [
            'parent' => $americas->getId(),
            'order' => ['position' => 'asc', 'value' => 'asc'],
        ]));
        // The query string does not change the precedence of the sorts
        $this->assertSame(['Canada', 'Brazil'], $this->listValues(self::USER, [
            'parent' => $americas->getId(),
            'order' => ['value' => 'asc', 'position' => 'asc'],
        ]));
    }

    public function testListFiltersByIds(): void
    {
        $this->setUpScene();
        $red = $this->createEntity($this->list, 'Red');
        $this->createEntity($this->list, 'Green');
        $blue = $this->createEntity($this->list, 'Blue');
        $pending = $this->createEntity($this->list, 'Pending by someone', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => 'someone']);
        $ids = [$red->getId(), $blue->getId(), $pending->getId()];

        $this->assertEqualsCanonicalizing(['Red', 'Blue'], $this->listValues(self::OTHER, ['ids' => $ids]));
        $this->assertEqualsCanonicalizing(['Red', 'Blue', 'Pending by someone'], $this->listValues(self::USER, ['ids' => $ids]));

        $this->api('GET', '/attribute-entities', self::OTHER, options: ['query' => ['ids' => ['not-an-id']]]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testListFiltersByStatusesNoteAndSorts(): void
    {
        $this->setUpScene();
        $em = self::getEntityManager();
        $approved = $this->createEntity($this->list, 'Approved', ['no_flush' => true]);
        $approved->setNote('zeta');
        $pending = $this->createEntity($this->list, 'Pending', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => 'someone', 'no_flush' => true]);
        $pending->setNote('alpha');
        $this->createEntity($this->list, 'Rejected', ['status' => AttributeEntity::STATUS_REJECTED, 'creatorId' => 'someone', 'no_flush' => true]);
        $this->createEntity($this->list, 'Approved without note', ['no_flush' => true]);
        $em->flush();

        $listId = $this->list->getId();
        $this->assertEqualsCanonicalizing(['Approved', 'Pending', 'Approved without note'], $this->listValues(self::USER, [
            'list' => $listId,
            'status' => [AttributeEntity::STATUS_APPROVED, AttributeEntity::STATUS_PENDING],
        ]));
        $this->assertSame(['Pending'], $this->listValues(self::USER, [
            'list' => $listId,
            'status' => AttributeEntity::STATUS_PENDING,
        ]));
        $this->assertSame(['Pending'], $this->listValues(self::USER, [
            'list' => $listId,
            'note' => 'alp',
        ]));

        $this->assertSame(['Rejected', 'Pending'], array_slice($this->listValues(self::USER, [
            'list' => $listId,
            'order' => ['status' => 'desc'],
        ]), 0, 2));
        $this->assertSame(['Pending', 'Approved'], $this->listValues(self::USER, [
            'list' => $listId,
            'note' => 'a',
            'order' => ['note' => 'asc'],
        ]));
        $this->assertSame(['Approved', 'Pending'], $this->listValues(self::USER, [
            'list' => $listId,
            'note' => 'a',
            'order' => ['note' => 'desc'],
        ]));
        $this->assertCount(4, $this->listValues(self::USER, [
            'list' => $listId,
            'order' => ['updatedAt' => 'desc'],
        ]));
    }

    public function testGetItem(): void
    {
        $this->setUpScene();
        $entity = $this->createEntity($this->list, 'Red', [
            'translations' => ['fr' => 'Rouge'],
            'synonyms' => ['en' => ['Crimson']],
        ]);

        $this->api('GET', '/attribute-entities/'.$entity->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains([
            '@type' => 'attribute-entity',
            'id' => $entity->getId(),
            'value' => 'Red',
            'status' => AttributeEntity::STATUS_APPROVED,
            'translations' => ['fr' => 'Rouge'],
            'synonyms' => ['en' => ['Crimson']],
        ]);
    }

    public function testGetItemIsRestricted(): void
    {
        $this->setUpScene();
        $pending = $this->createEntity($this->list, 'Pending', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => 'someone']);
        $foreignList = $this->createEntityList(['name' => 'Foreign', 'workspace' => $this->createOtherWorkspace()]);
        $foreign = $this->createEntity($foreignList, 'Foreign value');

        $this->api('GET', '/attribute-entities/'.$foreign->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(403);
        $this->api('GET', '/attribute-entities/'.$foreign->getId());
        $this->assertResponseStatusCodeSame(401);
        $this->api('GET', '/attribute-entities/'.$pending->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(403);

        // The list editor moderates the proposals of others
        $this->api('GET', '/attribute-entities/'.$pending->getId(), self::USER);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testAnEditorCreatesApprovedValues(): void
    {
        $this->setUpScene();
        // A regional locale is accepted once the workspace enables it
        $this->workspace->setEnabledLocales(['fr', 'en', 'de', 'fr_FR']);
        self::getEntityManager()->flush();

        $data = $this->postEntity(self::USER, [
            'value' => 'Red',
            'translations' => ['fr-FR' => 'Rouge', 'de' => ''],
            'synonyms' => ['en' => ['Crimson', 'Scarlet']],
            'color' => '#ff0000',
            'emoji' => '🔴',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Red', $data['value']);
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $data['status']);
        $this->assertSame(['fr_FR' => 'Rouge'], $data['translations'], 'locales are normalized and empty translations dropped');
        $this->assertSame(['en' => ['Crimson', 'Scarlet']], $data['synonyms']);
        $this->assertSame('#ff0000', $data['color']);
        $this->assertSame('🔴', $data['emoji']);

        $entity = $this->findEntity($data['id']);
        $this->assertSame(self::USER, $entity->getCreatorId());
        $this->assertSame($this->workspace->getId(), $entity->getWorkspaceId(), 'the workspace is taken from the list');
    }

    public function testAMemberCannotAddValuesToAClosedList(): void
    {
        $this->setUpScene(['allowNewValues' => false]);

        $this->postEntity(self::OTHER, ['value' => 'Red']);
        $this->assertResponseStatusCodeSame(403);

        $this->api('POST', '/attribute-entities', null, [
            'list' => '/entity-lists/'.$this->list->getId(),
            'value' => 'Red',
        ]);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testOnlyMembersProposeValuesToAnOpenList(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::USER]);
        $this->list = $this->createEntityList(['name' => 'Colors', 'allowNewValues' => true]);

        $this->postEntity(self::OTHER, ['value' => 'Spam']);
        $this->assertResponseStatusCodeSame(403);

        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
        $this->postEntity(self::OTHER, ['value' => 'Red']);
        $this->assertResponseStatusCodeSame(201);
    }

    public function testAMemberProposalIsPendingUntilApproved(): void
    {
        $this->setUpScene(['allowNewValues' => true, 'approveNewValues' => false]);

        // Even when trying to force the status
        $data = $this->postEntity(self::OTHER, ['value' => 'Red', 'status' => AttributeEntity::STATUS_APPROVED]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $data['status']);
        $this->assertSame(self::OTHER, $this->findEntity($data['id'])->getCreatorId());

        // The editor approves it
        $this->api('PATCH', '/attribute-entities/'.$data['id'], self::USER, ['status' => AttributeEntity::STATUS_APPROVED]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $this->findEntity($data['id'])->getStatus());
    }

    public function testAMemberProposalIsApprovedWhenTheListApprovesNewValues(): void
    {
        $this->setUpScene(['allowNewValues' => true, 'approveNewValues' => true]);

        $data = $this->postEntity(self::OTHER, ['value' => 'Red']);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $data['status']);
    }

    public function testAHomonymIsCreatedUnlessReuseIsAsked(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $red = $this->createEntity($this->list, 'Red', ['no_flush' => true]);
        $red->setExternalId('ext-1');
        self::getEntityManager()->flush();

        // An import or a synchronization tells its homonyms apart by fields the comparison ignores
        $data = $this->postEntity(self::USER, ['value' => 'Red', 'externalId' => 'ext-2']);
        $this->assertResponseStatusCodeSame(201);
        $this->assertNotSame($red->getId(), $data['id']);
        $this->assertSame('ext-2', $this->findEntity($data['id'])->getExternalId());
    }

    public function testAValueAlreadyInTheListIsReusedWhenAsked(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $red = $this->createEntity($this->list, 'Red');

        $data = $this->postEntity(self::OTHER, ['value' => '  Red '], true);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($red->getId(), $data['id']);
        $this->assertSame($red->getId(), $this->postEntity(self::USER, ['value' => 'Red', 'color' => '#ff0000'], true)['id']);
        $this->assertNull($this->findEntity($red->getId())->getColor(), 'the existing value is left as it is');

        // The value a member proposed is shared with whoever may read it, pending as it is
        $proposal = $this->postEntity(self::OTHER, ['value' => 'Teal'], true);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $proposal['status']);
        $this->assertSame($proposal['id'], $this->postEntity(self::USER, ['value' => 'Teal'], true)['id']);

        $this->assertCount(2, self::getEntityManager()->getRepository(AttributeEntity::class)->findBy(['list' => $this->list->getId()]));
    }

    public function testAPendingValueTheUserMayNotReadIsNotReused(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $hidden = $this->createEntity($this->list, 'Teal', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => 'someone']);

        $data = $this->postEntity(self::OTHER, ['value' => 'Teal'], true);
        $this->assertResponseStatusCodeSame(201);
        $this->assertNotSame($hidden->getId(), $data['id']);
        $this->assertSame(self::OTHER, $this->findEntity($data['id'])->getCreatorId());
    }

    public function testARejectedValueIsNotProposedAgain(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $this->createEntity($this->list, 'Spam', ['status' => AttributeEntity::STATUS_REJECTED]);

        $this->postEntity(self::OTHER, ['value' => 'Spam'], true);
        $this->assertResponseStatusCodeSame(422);
        $this->postEntity(self::USER, ['value' => 'Spam'], true);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testAValueIsReusedAtItsLevelOfTheHierarchyOnly(): void
    {
        $this->setUpScene(['allowNewValues' => true, 'isHierarchy' => true]);
        $europe = $this->createEntity($this->list, 'Europe');
        $paris = $this->createEntity($this->list, 'Paris', ['no_flush' => true]);
        $paris->setParent($europe);
        $paris->setHierarchyDepth(1);
        self::getEntityManager()->flush();
        $parent = '/attribute-entities/'.$europe->getId();

        $this->assertSame($paris->getId(), $this->postEntity(self::OTHER, ['value' => 'Paris', 'parent' => $parent], true)['id']);

        // A homonym of another level is another value
        $data = $this->postEntity(self::OTHER, ['value' => 'Paris'], true);
        $this->assertResponseStatusCodeSame(201);
        $this->assertNotSame($paris->getId(), $data['id']);
        $this->assertNull($this->findEntity($data['id'])->getParent());

        // A member adds a value under the level it browses, after its siblings
        $data = $this->postEntity(self::OTHER, ['value' => 'Lyon', 'parent' => $parent], true);
        $this->assertResponseStatusCodeSame(201);
        $lyon = $this->findEntity($data['id']);
        $this->assertSame([$europe->getId(), 1, 1], [$lyon->getParentId(), $lyon->getHierarchyDepth(), $lyon->getPosition()]);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $lyon->getStatus());
    }

    public function testCreateValidation(): void
    {
        $this->setUpScene();
        $this->createEntity($this->list, 'Red');
        $otherList = $this->createEntityList(['name' => 'Others']);

        // Homonyms are allowed: the same name twice in a list, told apart by their note
        $data = $this->postEntity(self::USER, ['value' => 'Red', 'note' => 'the darker one']);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('the darker one', $data['note']);

        $this->postEntity(self::USER, ['value' => '']);
        $this->assertResponseStatusCodeSame(422);

        $this->postEntity(self::USER, ['value' => 'Blue', 'color' => 'not-a-color']);
        $this->assertResponseStatusCodeSame(422);

        $this->postEntity(self::USER, ['value' => 'Blue', 'emoji' => '🔵🔵']);
        $this->assertResponseStatusCodeSame(422);

        $this->postEntity(self::USER, ['value' => 'Blue', 'synonyms' => ['en' => [str_repeat('a', 101)]]]);
        $this->assertResponseStatusCodeSame(422);

        // The translation and synonym keys become fields of the asset index mapping: only the
        // known locales and those of the workspace (fr, en, de) are accepted
        $data = $this->postEntity(self::USER, ['value' => 'Blue', 'translations' => ['zz' => 'Bleu']]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('translations', $data['violations'][0]['propertyPath']);

        $this->postEntity(self::USER, ['value' => 'Blue', 'translations' => ['fr_CA' => 'Bleu']]);
        $this->assertResponseStatusCodeSame(422);

        $this->postEntity(self::USER, ['value' => 'Blue', 'translations' => ['_' => 'Bleu']]);
        $this->assertResponseStatusCodeSame(422);

        $data = $this->postEntity(self::USER, ['value' => 'Blue', 'synonyms' => ['fake-locale' => ['Azure']]]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('synonyms', $data['violations'][0]['propertyPath']);

        // "_" holds the synonyms gathered by a merge; "it" is a known locale the workspace does not enable
        $data = $this->postEntity(self::USER, ['value' => 'Blue', 'translations' => ['it' => 'Blu'], 'synonyms' => ['_' => ['Azure'], 'EN' => ['Navy']]]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(['_' => ['Azure'], 'en' => ['Navy']], $data['synonyms'], 'synonym locales are normalized');

        // The same value is accepted in another list
        $this->api('POST', '/attribute-entities', self::USER, [
            'list' => '/entity-lists/'.$otherList->getId(),
            'value' => 'Red',
        ]);
        $this->assertResponseStatusCodeSame(201);
    }

    public function testTheWorkspaceMustMatchTheListOne(): void
    {
        $this->setUpScene();
        $otherWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);

        $this->api('POST', '/attribute-entities', self::USER, [
            'workspace' => '/workspaces/'.$otherWorkspace->getId(),
            'list' => '/entity-lists/'.$this->list->getId(),
            'value' => 'Red',
        ]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testAnEditorUpdatesAndDeletesAnyValue(): void
    {
        $this->setUpScene();
        $entity = $this->createEntity($this->list, 'Red', ['creatorId' => 'someone']);
        $iri = '/attribute-entities/'.$entity->getId();

        $this->api('PATCH', $iri, self::USER, ['value' => 'Dark red', 'translations' => ['fr' => 'Rouge foncé']]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains(['value' => 'Dark red', 'translations' => ['fr' => 'Rouge foncé']]);

        $this->api('PATCH', $iri, self::USER, ['color' => '#880000']);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains(['value' => 'Dark red', 'color' => '#880000']);

        $this->api('DELETE', $iri, self::USER);
        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findEntity($entity->getId()));
    }

    public function testAMemberCannotChangeAnApprovedValue(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $mine = $this->createEntity($this->list, 'Mine', ['creatorId' => self::OTHER]);
        $iri = '/attribute-entities/'.$mine->getId();

        $this->api('PATCH', $iri, self::OTHER, ['value' => 'Changed']);
        $this->assertResponseStatusCodeSame(403);
        $this->api('PATCH', $iri, self::OTHER, ['value' => 'Changed']);
        $this->assertResponseStatusCodeSame(403);
        $this->api('DELETE', $iri, self::OTHER);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testACreatorManagesItsPendingProposal(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $mine = $this->createEntity($this->list, 'Mine', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => self::OTHER]);
        $notMine = $this->createEntity($this->list, 'Not mine', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => 'someone']);

        $this->api('PATCH', '/attribute-entities/'.$notMine->getId(), self::OTHER, ['value' => 'Changed']);
        $this->assertResponseStatusCodeSame(403);
        $this->api('DELETE', '/attribute-entities/'.$notMine->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(403);

        $this->api('PATCH', '/attribute-entities/'.$mine->getId(), self::OTHER, ['value' => 'Mine, fixed']);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains(['value' => 'Mine, fixed']);

        $this->api('DELETE', '/attribute-entities/'.$mine->getId(), self::OTHER);
        $this->assertResponseStatusCodeSame(204);
    }

    public function testACreatorCannotApproveItsOwnProposal(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $mine = $this->createEntity($this->list, 'Mine', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => self::OTHER]);

        $this->api('PATCH', '/attribute-entities/'.$mine->getId(), self::OTHER, ['status' => AttributeEntity::STATUS_APPROVED]);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $this->findEntity($mine->getId())->getStatus());
    }

    public function testACreatorCannotMoveItsProposalToAnotherList(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $closed = $this->createEntityList(['name' => 'Closed', 'allowNewValues' => false]);
        $mine = $this->createEntity($this->list, 'Mine', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => self::OTHER]);

        $this->api('PATCH', '/attribute-entities/'.$mine->getId(), self::OTHER, [
            'list' => '/entity-lists/'.$closed->getId(),
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($this->list->getId(), $this->findEntity($mine->getId())->getList()->getId());

        // The list editors do
        $this->api('PATCH', '/attribute-entities/'.$mine->getId(), self::USER, [
            'list' => '/entity-lists/'.$closed->getId(),
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame($closed->getId(), $this->findEntity($mine->getId())->getList()->getId());
    }

    public function testAnEntityCannotBeMovedToAListOfAnotherWorkspace(): void
    {
        $this->setUpScene();
        $entity = $this->createEntity($this->list, 'Red');
        $foreignWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);
        $foreignList = $this->createEntityList(['name' => 'Foreign', 'workspace' => $foreignWorkspace]);

        $this->api('PATCH', '/attribute-entities/'.$entity->getId(), self::USER, [
            'list' => '/entity-lists/'.$foreignList->getId(),
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame($this->list->getId(), $this->findEntity($entity->getId())->getList()->getId());
    }

    public function testMergeRequiresTheEditPermission(): void
    {
        $this->setUpScene(['allowNewValues' => true]);
        $main = $this->createEntity($this->list, 'Main');
        $other = $this->createEntity($this->list, 'Other');
        $pending = $this->createEntity($this->list, 'Pending', ['status' => AttributeEntity::STATUS_PENDING, 'creatorId' => self::OTHER]);

        $this->api('PUT', '/attribute-entities/'.$main->getId().'/merge', null, ['ids' => [$other->getId()]]);
        $this->assertResponseStatusCodeSame(401);

        $this->api('PUT', '/attribute-entities/'.$main->getId().'/merge', self::OTHER, ['ids' => [$other->getId()]]);
        $this->assertResponseStatusCodeSame(403);

        // A creator may edit its pending proposal, but not delete the approved values merged into it
        $this->api('PUT', '/attribute-entities/'.$pending->getId().'/merge', self::OTHER, ['ids' => [$other->getId()]]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertNotNull($this->findEntity($other->getId()));
    }

    public function testMergeValidation(): void
    {
        $this->setUpScene();
        $main = $this->createEntity($this->list, 'Main');

        $this->api('PUT', '/attribute-entities/'.$main->getId().'/merge', self::USER, ['ids' => []]);
        $this->assertResponseStatusCodeSame(422);

        $this->api('PUT', '/attribute-entities/'.$main->getId().'/merge', self::USER, []);
        $this->assertResponseStatusCodeSame(422);

        $this->api('PUT', '/attribute-entities/9b2a7f5e-0000-4000-8000-000000000000/merge', self::USER, ['ids' => [$main->getId()]]);
        $this->assertResponseStatusCodeSame(404);
    }
}
