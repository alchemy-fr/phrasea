<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Attribute;

use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * POST /attribute-entities/free-value: a value typed into an entity attribute field is added to
 * its list, under the level being browsed, when the list accepts new values from attribute fields;
 * never at a level the definition does not accept.
 */
final class AttributeEntityFreeValueTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private Workspace $workspace;
    private EntityList $list;
    private AttributeDefinition $definition;

    /**
     * USER owns (hence edits) the workspace and the list, OTHER is a mere member.
     */
    private function setUpScene(bool $allowNewValues = true, bool $otherIsMember = true, ?int $depthMin = null, ?int $depthMax = null, bool $allowInvalid = false): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::USER]);
        if ($otherIsMember) {
            $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
        }
        $this->list = $this->createEntityList(['name' => 'Places', 'isHierarchy' => true, 'allowNewValues' => $allowNewValues]);
        $this->definition = $this->createAttributeDefinition([
            'name' => 'Place',
            'type' => EntityAttributeType::NAME,
            'list' => $this->list,
            'allow_invalid' => $allowInvalid,
            'no_flush' => true,
        ]);
        $this->definition->setEntityHierarchyDepthMin($depthMin);
        $this->definition->setEntityHierarchyDepthMax($depthMax);
        self::getEntityManager()->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function postFreeValue(?string $userId, string $value, ?AttributeDefinition $definition = null, ?AttributeEntity $parent = null): array
    {
        return $this->api('POST', '/attribute-entities/free-value', $userId, [
            'definitionId' => ($definition ?? $this->definition)->getId(),
            'parentId' => $parent?->getId(),
            'value' => $value,
        ])->toArray(false);
    }

    private function createChild(AttributeEntity $parent, string $value): AttributeEntity
    {
        $child = $this->createEntity($this->list, $value, ['no_flush' => true]);
        $child->setParent($parent);
        $child->setHierarchyDepth($parent->getHierarchyDepth() + 1);
        self::getEntityManager()->flush();
        // The children of the parent are read from the database by the requests
        self::getEntityManager()->refresh($parent);

        return $child;
    }

    private function findEntity(string $id): AttributeEntity
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(AttributeEntity::class, $id);
    }

    public function testAMemberAddsAPendingValueAtTheRootOfAnOpenList(): void
    {
        $this->setUpScene();

        $data = $this->postFreeValue(self::OTHER, '  Atlantis ');
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Atlantis', $data['value']);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $data['status']);

        $entity = $this->findEntity($data['id']);
        $this->assertSame($this->list->getId(), $entity->getListId());
        $this->assertNull($entity->getParent());
        $this->assertSame(0, $entity->getHierarchyDepth());
        $this->assertSame(self::OTHER, $entity->getCreatorId());
    }

    public function testTheValueIsApprovedForAListEditorOrWhenTheListApprovesNewValues(): void
    {
        $this->setUpScene();
        $data = $this->postFreeValue(self::USER, 'Atlantis');
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $data['status']);

        $this->list->setApproveNewValues(true);
        self::getEntityManager()->flush();
        $data = $this->postFreeValue(self::OTHER, 'Lemuria');
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $data['status']);
    }

    public function testTheValueIsAddedUnderTheBrowsedLevel(): void
    {
        $this->setUpScene();
        $foreign = $this->createEntity($this->createEntityList(['name' => 'Others']), 'Foreign');
        $europe = $this->createEntity($this->list, 'Europe');
        $this->createChild($europe, 'Paris');

        $data = $this->postFreeValue(self::OTHER, 'Lyon', parent: $europe);
        $this->assertResponseStatusCodeSame(201);
        $lyon = $this->findEntity($data['id']);
        $this->assertSame($europe->getId(), $lyon->getParent()?->getId());
        $this->assertSame(1, $lyon->getHierarchyDepth());
        $this->assertSame(1, $lyon->getPosition(), 'after its siblings');

        // A parent of another list is refused
        $this->postFreeValue(self::OTHER, 'Lyon', parent: $foreign);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testNoValueIsAddedOutsideTheLevelsOfTheDefinition(): void
    {
        $this->setUpScene(depthMin: 1, depthMax: 1);
        $europe = $this->createEntity($this->list, 'Europe');
        $paris = $this->createChild($europe, 'Paris');

        // Not even an existing value
        $this->postFreeValue(self::USER, 'Europe');
        $this->assertResponseStatusCodeSame(422);
        $this->postFreeValue(self::USER, 'Atlantis');
        $this->assertResponseStatusCodeSame(422);
        $this->postFreeValue(self::USER, 'Montmartre', parent: $paris);
        $this->assertResponseStatusCodeSame(422);

        $data = $this->postFreeValue(self::USER, 'Lyon', parent: $europe);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(1, $this->findEntity($data['id'])->getHierarchyDepth());
    }

    public function testAValueAlreadyAtTheLevelIsReused(): void
    {
        $this->setUpScene();
        $root = $this->createEntity($this->list, 'Europe');
        $child = $this->createChild($root, 'Paris');

        $data = $this->postFreeValue(self::OTHER, 'Europe');
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($root->getId(), $data['id']);

        $data = $this->postFreeValue(self::OTHER, 'Paris', parent: $root);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($child->getId(), $data['id']);

        // A value of another level is not reused
        $data = $this->postFreeValue(self::OTHER, 'Paris');
        $this->assertResponseStatusCodeSame(201);
        $this->assertNotSame($child->getId(), $data['id']);
        $this->assertNull($this->findEntity($data['id'])->getParent());
    }

    public function testARejectedValueIsRefused(): void
    {
        $this->setUpScene();
        $this->createEntity($this->list, 'Spam', ['status' => AttributeEntity::STATUS_REJECTED]);

        $this->postFreeValue(self::OTHER, 'Spam');
        $this->assertResponseStatusCodeSame(422);
    }

    public function testOnlyAListAcceptingNewValuesTakesTypedValues(): void
    {
        // "Allow invalid values" does not open the list
        $this->setUpScene(allowNewValues: false, allowInvalid: true);

        $this->postFreeValue(self::USER, 'Atlantis');
        $this->assertResponseStatusCodeSame(403);
        $this->postFreeValue(self::OTHER, 'Atlantis');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheAttributesOfTheDefinitionMustBeEditable(): void
    {
        $this->setUpScene();
        $readOnly = $this->createAttributeDefinition([
            'name' => 'Read only place',
            'type' => EntityAttributeType::NAME,
            'list' => $this->list,
            'policy' => $this->createAttributePolicy(['name' => 'Read only', 'editable' => false]),
        ]);

        $this->postFreeValue(self::OTHER, 'Atlantis', $readOnly);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testOutsidersAndAnonymousCannotAddValues(): void
    {
        $this->setUpScene(otherIsMember: false);

        $this->postFreeValue(self::OTHER, 'Atlantis');
        $this->assertResponseStatusCodeSame(403);

        $this->postFreeValue(null, 'Atlantis');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testValidation(): void
    {
        $this->setUpScene();

        $this->postFreeValue(self::OTHER, '   ');
        $this->assertResponseStatusCodeSame(422);

        $this->api('POST', '/attribute-entities/free-value', self::OTHER, [
            'definitionId' => 'not-a-uuid',
            'value' => 'Atlantis',
        ]);
        $this->assertResponseStatusCodeSame(422);
    }
}
