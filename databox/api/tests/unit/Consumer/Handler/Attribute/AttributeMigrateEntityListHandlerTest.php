<?php

declare(strict_types=1);

namespace App\Tests\Unit\Consumer\Handler\Attribute;

use Alchemy\ESBundle\Indexer\IndexPersister;
use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\ESBundle\Message\ESIndex;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Consumer\Handler\Attribute\AttributeDefinitionReindexAssets;
use App\Consumer\Handler\Attribute\AttributeMigrateFromEntityList;
use App\Consumer\Handler\Attribute\AttributeMigrateFromEntityListHandler;
use App\Consumer\Handler\Attribute\AttributeMigrateToEntityList;
use App\Consumer\Handler\Attribute\AttributeMigrateToEntityListHandler;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\Workspace;
use App\Repository\Core\AttributeDefinitionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The migrations of the values to and from an entity list reindex the assets
 * once the values are converted, when the message asks for it. The entities
 * created by the migration to a list are always indexed.
 */
final class AttributeMigrateEntityListHandlerTest extends TestCase
{
    private const string CREATED_ENTITY_ID = '5f0c1c1e-0d4b-4c55-9d0c-0a9f3f1f7f11';

    /**
     * @var list<string>
     */
    private array $events = [];

    /**
     * @var list<object>
     */
    private array $dispatched = [];

    /**
     * @return array<string, array{bool}>
     */
    public static function getReindexCases(): array
    {
        return [
            'reindex' => [true],
            'no reindex' => [false],
        ];
    }

    #[DataProvider('getReindexCases')]
    public function testMigrationToEntityList(bool $reindexAssets): void
    {
        $definition = $this->createDefinition(EntityAttributeType::NAME);

        $em = $this->createEntityManager();
        $em->method('wrapInTransaction')->willReturnCallback(function (callable $func) use ($em): mixed {
            $result = $func($em);
            $this->events[] = 'commit';

            return $result;
        });

        $bus = $this->createBus();
        $searchIndexer = new SearchIndexer($bus, $em, new NullLogger(), new IndexPersister([]), [], false);
        $handler = new AttributeMigrateToEntityListHandler($em, $this->createRepository($definition), $searchIndexer, $bus);
        $handler(new AttributeMigrateToEntityList($definition->getId(), $reindexAssets));

        $this->assertSame(['sql', 'sql', 'commit', 'dispatch', ...($reindexAssets ? ['dispatch'] : [])], $this->events);

        $index = array_shift($this->dispatched);
        $this->assertInstanceOf(ESIndex::class, $index);
        $this->assertSame([AttributeEntity::class => [Operation::Insert->value => [self::CREATED_ENTITY_ID]]], $index->getObjects());
        $this->assertDispatched($definition, $reindexAssets);
    }

    #[DataProvider('getReindexCases')]
    public function testMigrationFromEntityList(bool $reindexAssets): void
    {
        $definition = $this->createDefinition(TextAttributeType::NAME);
        $list = $definition->getEntityList();

        $em = $this->createEntityManager();
        $em->method('find')->with(EntityList::class, $list->getId())->willReturn($list);

        $handler = new AttributeMigrateFromEntityListHandler($em, $this->createRepository($definition), $this->createBus());
        $handler(new AttributeMigrateFromEntityList($definition->getId(), $list->getId(), $reindexAssets));

        $this->assertDispatched($definition, $reindexAssets);
        if ($reindexAssets) {
            $this->assertSame(['sql', 'dispatch'], $this->events);
        }
    }

    public function testMessagesAlreadyQueuedReindexTheAssets(): void
    {
        $this->assertTrue((new AttributeMigrateToEntityList('id'))->reindexAssets);
        $this->assertTrue((new AttributeMigrateFromEntityList('id', 'list'))->reindexAssets);
    }

    private function assertDispatched(AttributeDefinition $definition, bool $reindexAssets): void
    {
        if (!$reindexAssets) {
            $this->assertSame([], $this->dispatched);

            return;
        }

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(AttributeDefinitionReindexAssets::class, $this->dispatched[0]);
        $this->assertSame($definition->getId(), $this->dispatched[0]->id);
    }

    private function createDefinition(string $type): AttributeDefinition
    {
        $workspace = new Workspace();
        $list = new EntityList();
        $list->setWorkspace($workspace);

        $definition = new AttributeDefinition();
        $definition->setWorkspace($workspace);
        $definition->setType($type);
        $definition->setEntityList($list);

        return $definition;
    }

    private function createEntityManager(): EntityManagerInterface&MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(function (): mixed {
            $this->events[] = 'sql';

            return $this->createStub(Result::class);
        });
        $connection->method('fetchFirstColumn')->willReturnCallback(function (): array {
            $this->events[] = 'sql';

            return [self::CREATED_ENTITY_ID];
        });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return $em;
    }

    private function createRepository(AttributeDefinition $definition): AttributeDefinitionRepository
    {
        $repository = $this->createMock(AttributeDefinitionRepository::class);
        $repository->method('find')->with($definition->getId())->willReturn($definition);

        return $repository;
    }

    private function createBus(): MessageBusInterface
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->events[] = 'dispatch';
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }
}
