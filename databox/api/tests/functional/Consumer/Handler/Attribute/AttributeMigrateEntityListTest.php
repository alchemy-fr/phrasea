<?php

declare(strict_types=1);

namespace App\Tests\Functional\Consumer\Handler\Attribute;

use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Consumer\Handler\Attribute\AttributeMigrateFromEntityList;
use App\Consumer\Handler\Attribute\AttributeMigrateFromEntityListHandler;
use App\Consumer\Handler\Attribute\AttributeMigrateToEntityList;
use App\Consumer\Handler\Attribute\AttributeMigrateToEntityListHandler;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use Elastica\Index;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/**
 * Conversion of the stored values when the type of an attribute changes to or from an entity list.
 */
final class AttributeMigrateEntityListTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    public function testTextsBecomeEntitiesOfTheList(): void
    {
        $list = $this->createEntityList(['name' => 'Products', 'approveNewValues' => true]);
        $boot = $this->createEntity($list, 'Boot');
        $definition = $this->createAttributeDefinition(['name' => 'Product', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $first = $this->createValue($definition, 'Dress');
        $second = $this->createValue($definition, 'Dress');
        $existing = $this->createValue($definition, 'Boot');
        $converted = $this->createValue($definition, $boot->getId());

        $this->migrateToEntityList($definition);

        $entities = $this->getListEntities($list);
        $this->assertSame(['Boot', 'Dress'], array_keys($entities));
        $this->assertSame($entities['Dress']->getId(), $this->getValue($first));
        $this->assertSame($entities['Dress']->getId(), $this->getValue($second));
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $entities['Dress']->getStatus());
        $this->assertSame($boot->getId(), $this->getValue($existing));
        $this->assertSame($boot->getId(), $this->getValue($converted));

        // A second delivery of the message changes nothing
        $this->migrateToEntityList($definition);
        $this->assertSame(['Boot', 'Dress'], array_keys($this->getListEntities($list)));
        $this->assertSame($entities['Dress']->getId(), $this->getValue($first));
    }

    public function testTheApprovedHomonymIsPreferred(): void
    {
        $list = $this->createEntityList(['name' => 'People']);
        $this->createEntity($list, 'Alice', ['status' => AttributeEntity::STATUS_PENDING]);
        $approved = $this->createEntity($list, 'Alice', ['status' => AttributeEntity::STATUS_APPROVED]);
        $this->createEntity($list, 'Alice', ['status' => AttributeEntity::STATUS_REJECTED]);
        $definition = $this->createAttributeDefinition(['name' => 'Person', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $attribute = $this->createValue($definition, 'Alice');

        $this->migrateToEntityList($definition);

        $this->assertSame($approved->getId(), $this->getValue($attribute));
    }

    public function testTheEntitiesCreatedAreIndexed(): void
    {
        $list = $this->createEntityList(['name' => 'Products']);
        $definition = $this->createAttributeDefinition(['name' => 'Product', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $this->createValue($definition, 'Dress');
        $this->createValue($definition, 'Boot');

        $this->migrateToEntityList($definition);

        $entities = $this->getListEntities($list);
        $this->assertSame(['Boot', 'Dress'], array_keys($entities));
        /** @var Index $index */
        $index = self::getContainer()->get('fos_elastica.index.attribute_entity');
        foreach ($entities as $value => $entity) {
            $document = $index->getDocument($entity->getId())->getData();
            $this->assertSame($value, $document['value']);
            $this->assertSame($list->getId(), $document['listId']);
        }
    }

    /**
     * @return array<string, array{bool, int}>
     */
    public static function getStatusCases(): array
    {
        return [
            'approved automatically' => [true, AttributeEntity::STATUS_APPROVED],
            'to be approved' => [false, AttributeEntity::STATUS_PENDING],
        ];
    }

    #[DataProvider('getStatusCases')]
    public function testTheStatusOfTheEntitiesCreatedFollowsTheList(bool $approveNewValues, int $expectedStatus): void
    {
        $list = $this->createEntityList(['name' => 'Products', 'approveNewValues' => $approveNewValues]);
        $definition = $this->createAttributeDefinition(['name' => 'Product', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $this->createValue($definition, 'Dress');

        $this->migrateToEntityList($definition);

        $this->assertSame($expectedStatus, $this->getListEntities($list)['Dress']->getStatus());
    }

    public function testAPlaceholderIsNeverChosen(): void
    {
        $list = $this->createEntityList(['name' => 'Places']);
        $placeholder = $this->createEntity($list, 'Paris', ['placeholder' => true]);
        $definition = $this->createAttributeDefinition(['name' => 'Place', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $attribute = $this->createValue($definition, 'Paris');

        $this->migrateToEntityList($definition);

        $em = self::getEntityManager();
        $em->clear();
        $created = $em->getRepository(AttributeEntity::class)->findBy(['list' => $list->getId(), 'placeholder' => false]);
        $this->assertCount(1, $created);
        $this->assertNotSame($placeholder->getId(), $created[0]->getId());
        $this->assertSame($created[0]->getId(), $this->getValue($attribute));
    }

    public function testARejectedEntityIsReused(): void
    {
        $list = $this->createEntityList(['name' => 'Products']);
        $rejected = $this->createEntity($list, 'Dress', ['status' => AttributeEntity::STATUS_REJECTED]);
        $definition = $this->createAttributeDefinition(['name' => 'Product', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $attribute = $this->createValue($definition, 'Dress');

        $this->migrateToEntityList($definition);

        $this->assertSame(['Dress'], array_keys($this->getListEntities($list)));
        $this->assertSame($rejected->getId(), $this->getValue($attribute));
    }

    public function testOtherDefinitionsAndListsAreLeftAsTheyAre(): void
    {
        $list = $this->createEntityList(['name' => 'Products']);
        $otherList = $this->createEntityList(['name' => 'Clothes']);
        $otherEntity = $this->createEntity($otherList, 'Dress');
        $definition = $this->createAttributeDefinition(['name' => 'Product', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $otherDefinition = $this->createAttributeDefinition(['name' => 'Label', 'type' => TextAttributeType::NAME]);
        $attribute = $this->createValue($definition, 'Dress');
        $otherAttribute = $this->createValue($otherDefinition, 'Dress');

        $this->migrateToEntityList($definition);

        $entities = $this->getListEntities($list);
        $this->assertSame(['Dress'], array_keys($entities));
        $this->assertSame($entities['Dress']->getId(), $this->getValue($attribute));
        $this->assertSame('Dress', $this->getValue($otherAttribute));
        $otherEntities = $this->getListEntities($otherList);
        $this->assertSame(['Dress'], array_keys($otherEntities));
        $this->assertSame($otherEntity->getId(), $otherEntities['Dress']->getId());
    }

    public function testEntitiesBecomeTextsAndTextsAreKept(): void
    {
        $list = $this->createEntityList(['name' => 'Products']);
        $boot = $this->createEntity($list, 'Boot');
        $definition = $this->createAttributeDefinition(['name' => 'Product', 'type' => TextAttributeType::NAME]);
        $entityValue = $this->createValue($definition, $boot->getId());
        $textValue = $this->createValue($definition, 'Dress');

        self::getService(AttributeMigrateFromEntityListHandler::class)(
            new AttributeMigrateFromEntityList($definition->getId(), $list->getId(), false)
        );

        $this->assertSame('Boot', $this->getValue($entityValue));
        $this->assertSame('Dress', $this->getValue($textValue));
    }

    private function migrateToEntityList(AttributeDefinition $definition): void
    {
        // PostgreSQL function, missing from the SQLite database of the tests
        $connection = self::getEntityManager()->getConnection()->getNativeConnection();
        if ($connection instanceof \Pdo\Sqlite) {
            $connection->createFunction('gen_random_uuid', static fn (): string => Uuid::uuid4()->toString(), 0);
        } elseif ($connection instanceof \PDO && 'sqlite' === $connection->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
            $connection->sqliteCreateFunction('gen_random_uuid', static fn (): string => Uuid::uuid4()->toString(), 0);
        }

        self::getService(AttributeMigrateToEntityListHandler::class)(new AttributeMigrateToEntityList($definition->getId(), false));
    }

    private function createValue(AttributeDefinition $definition, string $value): string
    {
        $attribute = new Attribute();
        $attribute->setAsset($this->createAsset());
        $attribute->setDefinition($definition);
        $attribute->setOrigin(Attribute::ORIGIN_HUMAN);
        $attribute->setValue($value);
        $em = self::getEntityManager();
        $em->persist($attribute);
        $em->flush();

        return $attribute->getId();
    }

    private function getValue(string $attributeId): ?string
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(Attribute::class, $attributeId)?->getValue();
    }

    /**
     * @return array<string, AttributeEntity> by value
     */
    private function getListEntities(EntityList $list): array
    {
        $em = self::getEntityManager();
        $em->clear();
        $entities = [];
        foreach ($em->getRepository(AttributeEntity::class)->findBy(['list' => $list->getId()], ['value' => 'ASC']) as $entity) {
            $this->assertArrayNotHasKey($entity->getValue(), $entities, 'The list holds no homonym');
            $entities[$entity->getValue()] = $entity;
        }

        return $entities;
    }
}
