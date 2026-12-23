<?php

declare(strict_types=1);

namespace App\Tests\Functional\Automation;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Attribute\Type\TextAttributeType;
use App\Automation\Action\AddToCollectionAction;
use App\Automation\Action\AttributeAction;
use App\Automation\Action\AutomationActionInterface;
use App\Automation\Action\MoveToCollectionAction;
use App\Automation\AutomationActionState;
use App\Automation\AutomationBatch;
use App\Automation\AutomationRunContext;
use App\Automation\UserContextSwitcher;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAsset;
use App\Entity\Core\Workspace;
use App\Model\AutomationTriggerEnum;
use App\Service\Workspace\WorkspaceCreator;
use App\Tests\Functional\AbstractDataboxTestCase;

final class AutomationActionsTest extends AbstractDataboxTestCase
{
    private const string OWNER = KeycloakClientTestMock::USER_UID;
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = $this->createWorkspace(['ownerId' => self::OWNER]);
    }

    /**
     * @param array<string, mixed> $config
     * @param Asset[]              $assets
     */
    private function process(string $actionClass, array $config, array $assets, string $userId = self::OWNER): AutomationActionState
    {
        /** @var AutomationActionInterface $action */
        $action = self::getService($actionClass);
        $state = new AutomationActionState($actionClass::TYPE);
        $em = self::getEntityManager();
        $em->clear();
        $assets = array_map(fn (Asset $asset): Asset => $em->find(Asset::class, $asset->getId()), $assets);

        self::getService(UserContextSwitcher::class)->runAs($userId, function () use ($action, $config, $assets, $state): void {
            $state->beginBatch();
            $action->processBatch(new AutomationBatch($assets, $action->validateConfig($config), $state, new AutomationRunContext(
                runId: 'run',
                automationId: 'automation',
                automationName: 'Test',
                savedSearchId: 'search',
                savedSearchName: 'Search',
                ownerId: self::OWNER,
                trigger: AutomationTriggerEnum::Manual,
                dryRun: false,
            )));
        });
        $em->clear();

        return $state;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function validate(string $actionClass, array $config, string $userId = self::OWNER): array
    {
        /** @var AutomationActionInterface $action */
        $action = self::getService($actionClass);

        return self::getService(UserContextSwitcher::class)->runAs($userId, fn (): array => $action->validateConfig($config));
    }

    private function createOwnedAsset(string $name, ?Collection $collection = null, ?Workspace $workspace = null): Asset
    {
        return $this->createAsset([
            'workspace' => $workspace ?? $this->workspace,
            'ownerId' => self::OWNER,
            'name' => $name,
            'collectionId' => $collection?->getId(),
        ]);
    }

    private function createSecondWorkspace(): Workspace
    {
        $workspace = new Workspace();
        $workspace->setName('Other');
        $workspace->setSlug('other-ws');
        $workspace->setOwnerId(self::OWNER);
        $workspace->setEnabledLocales(['en']);
        self::getService(WorkspaceCreator::class)->createWorkspace($workspace);
        $this->addUserOnWorkspace(self::OWNER, $workspace->getId());
        self::getEntityManager()->flush();

        return $workspace;
    }

    /**
     * @return list<string>
     */
    private function getCollectionIds(string $assetId): array
    {
        $em = self::getEntityManager();
        $em->clear();
        $ids = array_map(
            fn (CollectionAsset $ca): string => $ca->getCollection()->getId(),
            $em->getRepository(CollectionAsset::class)->findBy(['asset' => $assetId]),
        );
        sort($ids);

        return $ids;
    }

    public function testMoveToCollection(): void
    {
        $from = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'From']);
        $to = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'To']);
        $moved = $this->createOwnedAsset('Moved', $from);
        $alreadyThere = $this->createOwnedAsset('Already there', $to);
        $otherWorkspace = $this->createOwnedAsset('Elsewhere', workspace: $this->createSecondWorkspace());

        $state = $this->process(MoveToCollectionAction::class, ['collectionId' => '/collections/'.$to->getId()], [$moved, $alreadyThere, $otherWorkspace]);

        $this->assertSame(2, $state->getProcessed());
        $this->assertSame(1, $state->getSkipped());
        $this->assertSame(0, $state->getFailed());
        $this->assertSame([['assetId' => $otherWorkspace->getId(), 'message' => 'The asset cannot be moved to another workspace']], $state->getErrors());
        // AssetMove is handled synchronously in the test environment
        $this->assertSame([$to->getId()], $this->getCollectionIds($moved->getId()));
        $this->assertSame([$to->getId()], $this->getCollectionIds($alreadyThere->getId()));
    }

    public function testMoveValidationChecksThePermissions(): void
    {
        $to = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'To']);

        $this->expectException(ValidationException::class);
        $this->validate(MoveToCollectionAction::class, ['collectionId' => $to->getId()], self::OTHER);
    }

    public function testMoveRequiresAnExistingCollection(): void
    {
        try {
            $this->validate(MoveToCollectionAction::class, ['collectionId' => 'not-an-id']);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            $this->assertSame('collectionId', $e->getConstraintViolationList()->get(0)->getPropertyPath());
        }
    }

    public function testAddToCollection(): void
    {
        $from = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'From']);
        $to = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'To']);
        $asset = $this->createOwnedAsset('Asset', $from);
        $alreadyIn = $this->createOwnedAsset('Already in', $to);

        $state = $this->process(AddToCollectionAction::class, ['collectionId' => $to->getId()], [$asset, $alreadyIn]);
        $this->assertSame(2, $state->getProcessed());
        $this->assertSame(0, $state->getSkipped());

        $expected = [$from->getId(), $to->getId()];
        sort($expected);
        $this->assertSame($expected, $this->getCollectionIds($asset->getId()));
        $this->assertSame([$to->getId()], $this->getCollectionIds($alreadyIn->getId()));

        // Idempotent
        $state = $this->process(AddToCollectionAction::class, ['collectionId' => $to->getId()], [$asset]);
        $this->assertSame(1, $state->getProcessed());
        $this->assertSame($expected, $this->getCollectionIds($asset->getId()));
    }

    public function testAddToCollectionIsSkippedWithoutPermission(): void
    {
        $to = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'To']);
        $asset = $this->createOwnedAsset('Asset');

        // The configuration was valid for its author, the rights changed since
        $config = $this->validate(AddToCollectionAction::class, ['collectionId' => $to->getId()]);
        $state = new AutomationActionState(AddToCollectionAction::TYPE);
        $em = self::getEntityManager();
        $asset = $em->find(Asset::class, $asset->getId());
        self::getService(UserContextSwitcher::class)->runAs(self::OTHER, function () use ($config, $asset, $state): void {
            $state->beginBatch();
            self::getService(AddToCollectionAction::class)->processBatch(new AutomationBatch([$asset], $config, $state, new AutomationRunContext(
                runId: 'run',
                automationId: 'automation',
                automationName: 'Test',
                savedSearchId: 'search',
                savedSearchName: null,
                ownerId: self::OTHER,
                trigger: AutomationTriggerEnum::Schedule,
                dryRun: false,
            )));
        });

        $this->assertSame(0, $state->getProcessed());
        $this->assertSame(1, $state->getSkipped());
        $this->assertSame(0, $state->getFailed());
        $this->assertSame([], $this->getCollectionIds($asset->getId()));
    }

    public function testAttribute(): void
    {
        $definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Status',
            'type' => TextAttributeType::NAME,
        ]);
        $asset = $this->createOwnedAsset('Asset');
        $otherWorkspace = $this->createOwnedAsset('Elsewhere', workspace: $this->createSecondWorkspace());

        $state = $this->process(AttributeAction::class, [
            'definitionId' => $definition->getId(),
            'action' => 'set',
            'value' => 'Archived',
        ], [$asset, $otherWorkspace]);

        $this->assertSame(1, $state->getProcessed(), json_encode($state->getErrors()));
        $this->assertSame(1, $state->getSkipped());

        $em = self::getEntityManager();
        $attributes = $em->getRepository(Attribute::class)->findBy(['asset' => $asset->getId(), 'definition' => $definition->getId()]);
        $this->assertCount(1, $attributes);
        $this->assertSame('Archived', $attributes[0]->getValue());
        $this->assertSame([], $em->getRepository(Attribute::class)->findBy(['asset' => $otherWorkspace->getId(), 'definition' => $definition->getId()]));

        // Idempotent
        $state = $this->process(AttributeAction::class, [
            'definitionId' => $definition->getId(),
            'action' => 'set',
            'value' => 'Archived',
        ], [$asset]);
        $this->assertSame(1, $state->getProcessed());
        $this->assertCount(1, $em->getRepository(Attribute::class)->findBy(['asset' => $asset->getId(), 'definition' => $definition->getId()]));
    }

    public function testAttributeFailsOnlyTheAssetsLeftOutOfTheBounds(): void
    {
        $definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Keywords',
            'multiple' => true,
            'no_flush' => true,
        ]);
        $definition->setMinEntries(1);
        $definition->setMaxEntries(2);
        self::getEntityManager()->flush();
        $withValues = fn (string $name, array $values): Asset => $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OWNER,
            'name' => $name,
            'attributes' => array_map(static fn (string $value): array => ['definition' => $definition, 'value' => $value], $values),
        ]);
        $full = $withValues('Full', ['a', 'b']);
        $free = $withValues('Free', ['a']);
        $empty = $this->createOwnedAsset('Empty');

        $state = $this->process(AttributeAction::class, [
            'definitionId' => $definition->getId(),
            'action' => 'add',
            'value' => 'c',
        ], [$full, $free, $empty]);

        $this->assertSame(2, $state->getProcessed(), json_encode($state->getErrors()));
        $this->assertSame(1, $state->getFailed());
        $this->assertSame(
            [['assetId' => $full->getId(), 'message' => 'Attribute "Keywords" accepts 2 values at most']],
            $state->getErrors(),
        );

        $values = fn (Asset $asset): array => array_map(
            fn (Attribute $attribute): string => $attribute->getValue(),
            self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $asset->getId(), 'definition' => $definition->getId()]),
        );
        $this->assertEqualsCanonicalizing(['a', 'b'], $values($full));
        $this->assertEqualsCanonicalizing(['a', 'c'], $values($free));
        $this->assertSame(['c'], $values($empty));

        // Emptying a mandatory attribute fails every asset, without stopping the run
        $state = $this->process(AttributeAction::class, [
            'definitionId' => $definition->getId(),
            'action' => 'delete',
        ], [$full, $free]);
        $this->assertSame(0, $state->getProcessed());
        $this->assertSame(2, $state->getFailed());
        $this->assertCount(2, $values($full));
        $this->assertTrue(self::getEntityManager()->isOpen());
    }

    public function testAttributeValidation(): void
    {
        $definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Status',
            'type' => TextAttributeType::NAME,
        ]);

        $this->assertSame([
            'definitionId' => $definition->getId(),
            'action' => 'delete',
            'locale' => null,
        ], $this->validate(AttributeAction::class, ['definitionId' => $definition->getId(), 'action' => 'delete']));

        foreach ([
            'unknown definition' => [['definitionId' => '00000000-0000-4000-8000-000000000000'], 'definitionId'],
            'unknown action' => [['definitionId' => $definition->getId(), 'action' => 'explode'], 'action'],
            'add on a single value' => [['definitionId' => $definition->getId(), 'action' => 'add', 'value' => 'x'], 'action'],
            'replace without text' => [['definitionId' => $definition->getId(), 'action' => 'replace'], 'value'],
        ] as $case => [$config, $path]) {
            try {
                $this->validate(AttributeAction::class, $config);
                $this->fail(sprintf('Expected a validation error for "%s"', $case));
            } catch (ValidationException $e) {
                $this->assertSame($path, $e->getConstraintViolationList()->get(0)->getPropertyPath(), $case);
            }
        }
    }

    public function testAttributeAddsAndRemovesEntityValues(): void
    {
        $definitionId = $this->getOrCreateTagsDefinition($this->workspace)->getId();
        $keep = $this->findOrCreateTagEntity('Keep', $this->workspace);
        $add = $this->findOrCreateTagEntity('Add', $this->workspace);
        $remove = $this->findOrCreateTagEntity('Remove', $this->workspace);
        $asset = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OWNER,
            'name' => 'Tagged',
            'tags' => [$keep->getId(), $remove->getId()],
        ]);
        $otherWorkspace = $this->createOwnedAsset('Elsewhere', workspace: $this->createSecondWorkspace());

        $addConfig = ['definitionId' => $definitionId, 'action' => 'add', 'value' => $add->getId()];
        $removeConfig = ['definitionId' => $definitionId, 'action' => 'delete', 'value' => [$remove->getId()]];
        $state = $this->process(AttributeAction::class, $addConfig, [$asset, $otherWorkspace]);
        $this->assertSame(1, $state->getProcessed(), json_encode($state->getErrors()));
        $this->assertSame(1, $state->getSkipped());
        $this->assertSame(1, $this->process(AttributeAction::class, $removeConfig, [$asset])->getProcessed());

        $values = fn (): array => array_map(
            fn (Attribute $attribute): string => $attribute->getValue(),
            self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $asset->getId(), 'definition' => $definitionId]),
        );
        $this->assertEqualsCanonicalizing([$keep->getId(), $add->getId()], $values());

        // Idempotent
        $this->assertSame(1, $this->process(AttributeAction::class, $addConfig, [$asset])->getProcessed());
        $this->assertSame(1, $this->process(AttributeAction::class, $removeConfig, [$asset])->getProcessed());
        $this->assertEqualsCanonicalizing([$keep->getId(), $add->getId()], $values());
    }

    public function testAttributeDeleteValuesAreValidated(): void
    {
        $definitionId = $this->getOrCreateTagsDefinition($this->workspace)->getId();
        $tag = $this->findOrCreateTagEntity('Remove', $this->workspace);
        $foreignTag = $this->findOrCreateTagEntity('Foreign', $this->createSecondWorkspace());

        $this->assertSame([
            'definitionId' => $definitionId,
            'action' => 'delete',
            'locale' => null,
            'value' => [$tag->getId()],
        ], $this->validate(AttributeAction::class, ['definitionId' => $definitionId, 'action' => 'delete', 'value' => $tag->getId()]));

        foreach ([
            'empty list' => [],
            'entity of another list' => [$foreignTag->getId()],
            'unknown entity' => ['00000000-0000-4000-8000-000000000000'],
        ] as $case => $value) {
            try {
                $this->validate(AttributeAction::class, ['definitionId' => $definitionId, 'action' => 'delete', 'value' => $value]);
                $this->fail(sprintf('Expected a validation error for "%s"', $case));
            } catch (ValidationException $e) {
                $this->assertSame('value', $e->getConstraintViolationList()->get(0)->getPropertyPath(), $case);
            }
        }
    }
}
