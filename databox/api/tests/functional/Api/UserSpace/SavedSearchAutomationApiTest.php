<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\UserSpace;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\MessengerBundle\Transport\TestTransport;
use App\Automation\Action\AttributeAction;
use App\Automation\Action\ShareExportAction;
use App\Consumer\Handler\Automation\ResetAutomationCursor;
use App\Consumer\Handler\Automation\RunAutomation;
use App\Entity\Automation\AutomationRun;
use App\Entity\Automation\SavedSearchAutomation;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Entity\SavedSearch\SavedSearch;
use App\Model\AutomationScopeEnum;
use App\Model\SavedSearchPrivacyEnum;
use App\Tests\Functional\AbstractDataboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class SavedSearchAutomationApiTest extends AbstractDataboxTestCase
{
    use UserSpaceTestTrait;

    private function createSavedSearch(string $ownerId = self::USER): SavedSearch
    {
        $em = self::getEntityManager();
        $search = new SavedSearch();
        $search->setName('Red cats');
        $search->setOwnerId($ownerId);
        $search->setPrivacy(SavedSearchPrivacyEnum::Secret);
        $search->setData(['query' => 'cats']);
        $em->persist($search);
        $em->flush();

        return $search;
    }

    private function createTag(): AttributeEntity
    {
        $workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::USER]);

        return $this->findOrCreateTagEntity('Done', $workspace);
    }

    /**
     * @return array{type: string, config: array<string, mixed>}
     */
    private function tagAction(AttributeEntity $tag): array
    {
        return ['type' => AttributeAction::TYPE, 'config' => [
            'definitionId' => $this->getOrCreateTagsDefinition($tag->getWorkspace())->getId(),
            'action' => 'add',
            'value' => $tag->getId(),
        ]];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function payload(SavedSearch $savedSearch, AttributeEntity $tag, array $overrides = []): array
    {
        return array_merge([
            'savedSearch' => $savedSearch->getId(),
            'name' => 'Tag new cats',
            'schedule' => '*/5 * * * *',
            'timezone' => 'Europe/Paris',
            'scope' => 'new',
            'actions' => [
                $this->tagAction($tag),
            ],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function createAutomation(SavedSearch $savedSearch, AttributeEntity $tag, array $overrides = []): array
    {
        return $this->apiJson('POST', '/saved-search-automations', self::USER, $this->payload($savedSearch, $tag, $overrides));
    }

    public function testCreate(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();

        $data = $this->createAutomation($savedSearch, $tag);

        $this->assertSame('saved-search-automation', $data['@type']);
        $this->assertSame($savedSearch->getId(), $data['savedSearchId']);
        $this->assertSame('Tag new cats', $data['name']);
        $this->assertTrue($data['enabled']);
        $this->assertSame('*/5 * * * *', $data['schedule']);
        $this->assertSame('Europe/Paris', $data['timezone']);
        $this->assertSame('new', $data['scope']);
        $this->assertSame(1000, $data['maxAssetsPerRun']);
        $this->assertSame([
            ['type' => AttributeAction::TYPE, 'config' => [
                'definitionId' => $this->getOrCreateTagsDefinition($tag->getWorkspace())->getId(),
                'action' => 'add',
                'locale' => null,
                'value' => $tag->getId(),
            ]],
        ], $data['actions']);
        $this->assertSame(['edit' => true, 'delete' => true, 'run' => true], $data['capabilities']);
        $this->assertSame(self::USER, $data['createdBy']['id']);

        $nextRunAt = new \DateTimeImmutable($data['nextRunAt']);
        $this->assertGreaterThan(new \DateTimeImmutable(), $nextRunAt);
        $this->assertLessThanOrEqual(new \DateTimeImmutable('+5 minutes'), $nextRunAt);
        $this->assertSame(0, ((int) $nextRunAt->format('i')) % 5);

        $list = $this->apiJson('GET', '/saved-search-automations', self::USER, query: ['savedSearch' => $savedSearch->getId()]);
        $this->assertSame([$data['id']], $this->memberIds($list));

        // The capability is exposed on the saved search
        $this->assertTrue($this->apiJson('GET', '/saved-searches/'.$savedSearch->getId(), self::USER)['capabilities']['manageAutomations']);

        $uri = '/saved-search-automations/'.$data['id'];
        $this->assertSame(50, $this->apiJson('PATCH', $uri, self::USER, ['maxAssetsPerRun' => 50])['maxAssetsPerRun']);
        $this->assertSame(50, $this->apiJson('GET', $uri, self::USER)['maxAssetsPerRun']);
    }

    public function testUpdateRecomputesNextRun(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $id = $this->createAutomation($savedSearch, $tag)['id'];
        $uri = '/saved-search-automations/'.$id;

        // On demand only
        $data = $this->apiJson('PATCH', $uri, self::USER, ['schedule' => '']);
        $this->assertNull($data['schedule'] ?? null);
        $this->assertNull($data['nextRunAt'] ?? null);
        // Omitted fields are kept
        $this->assertSame('Tag new cats', $data['name']);
        $this->assertCount(1, $data['actions']);

        $data = $this->apiJson('PATCH', $uri, self::USER, ['schedule' => '0 8 * * *', 'enabled' => false]);
        $this->assertSame('0 8 * * *', $data['schedule']);
        $this->assertNull($data['nextRunAt'] ?? null);

        $data = $this->apiJson('PATCH', $uri, self::USER, ['enabled' => true, 'scope' => 'all', 'name' => 'Renamed']);
        $this->assertNotNull($data['nextRunAt']);
        $this->assertSame('all', $data['scope']);
        $this->assertSame('Renamed', $data['name']);

        $this->assertStatus(204, 'DELETE', $uri, self::USER);
        $this->assertStatus(404, 'GET', $uri, self::USER);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('getInvalidPayloads')]
    public function testValidation(array $overrides, string $expectedPath): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();

        $response = $this->api('POST', '/saved-search-automations', self::USER, $this->payload($savedSearch, $tag, $overrides));
        $this->assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $this->assertContains($expectedPath, array_column($response->toArray(false)['violations'] ?? [], 'propertyPath'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidPayloads(): array
    {
        return [
            'blank name' => [['name' => ''], 'name'],
            'invalid cron' => [['schedule' => 'every day'], 'schedule'],
            'too frequent' => [['schedule' => '* * * * *'], 'schedule'],
            'invalid timezone' => [['timezone' => 'Mars/Olympus'], 'timezone'],
            'invalid scope' => [['scope' => 'some'], 'scope'],
            'no action' => [['actions' => []], 'actions'],
            'zero max assets' => [['maxAssetsPerRun' => 0], 'maxAssetsPerRun'],
            'unknown action' => [['actions' => [['type' => 'teleport', 'config' => []]]], 'actions[0].type'],
            'invalid action config' => [['actions' => [['type' => AttributeAction::TYPE, 'config' => []]]], 'actions[0].config.definitionId'],
            'unknown definition' => [['actions' => [['type' => AttributeAction::TYPE, 'config' => ['definitionId' => '00000000-0000-4000-8000-000000000000']]]], 'actions[0].config.definitionId'],
            'two share exports' => [['actions' => [
                ['type' => ShareExportAction::TYPE, 'config' => []],
                ['type' => AttributeAction::TYPE, 'config' => []],
                ['type' => ShareExportAction::TYPE, 'config' => []],
            ]], 'actions[2].type'],
        ];
    }

    /**
     * The "Preview" definition every workspace is created with (of its public policy).
     */
    private function getPreviewRendition(Workspace $workspace): RenditionDefinition
    {
        return self::getEntityManager()->getRepository(RenditionDefinition::class)->findOneBy([
            'workspace' => $workspace->getId(),
            'key' => 'preview',
        ]);
    }

    /**
     * @return array{type: string, config: array<string, mixed>}
     */
    private static function shareExportAction(RenditionDefinition $definition): array
    {
        return ['type' => ShareExportAction::TYPE, 'config' => [
            'protocol' => 's3',
            's3' => ['bucket' => 'exports', 'accessKeyId' => 'AKIA', 'secretAccessKey' => 's3cr3t'],
            'renditionIds' => [$definition->getId()],
        ]];
    }

    /**
     * @param array<string, mixed> $json
     */
    private function assertViolation(string $expectedPath, string $method, string $uri, array $json): void
    {
        $response = $this->api($method, $uri, self::USER, $json);
        $this->assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $this->assertContains($expectedPath, array_column($response->toArray(false)['violations'] ?? [], 'propertyPath'), $response->getContent(false));
        // The kernel is not rebooted between requests: drop the changes the rejected request mapped onto the managed entities
        self::getEntityManager()->clear();
    }

    public function testWorkspace(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $workspace = $this->getOrCreateDefaultWorkspace();
        $preview = $this->getPreviewRendition($workspace);

        // Optional for the other actions
        $data = $this->createAutomation($savedSearch, $tag, ['workspaceId' => $workspace->getId()]);
        $this->assertSame($workspace->getId(), $data['workspaceId']);
        $uri = '/saved-search-automations/'.$data['id'];
        $this->assertSame($workspace->getId(), $this->apiJson('GET', $uri, self::USER)['workspaceId']);
        $this->assertNull($this->apiJson('PATCH', $uri, self::USER, ['workspaceId' => ''])['workspaceId'] ?? null);
        $this->assertNull($this->findAutomationEntity($data['id'])->getWorkspace());

        // Required by the share export
        $this->assertViolation('workspaceId', 'POST', '/saved-search-automations', $this->payload($savedSearch, $tag, [
            'workspaceId' => null,
            'actions' => [self::shareExportAction($preview)],
        ]));
        $this->assertViolation('actions[0].config.workspace', 'POST', '/saved-search-automations', $this->payload($savedSearch, $tag, [
            'actions' => [self::shareExportAction($preview)],
        ]));

        $data = $this->createAutomation($savedSearch, $tag, [
            'workspaceId' => $workspace->getId(),
            'actions' => [self::shareExportAction($preview)],
        ]);
        $this->assertSame($workspace->getId(), $data['workspaceId']);
        $this->assertSame([$preview->getId()], $data['actions'][0]['config']['renditionIds']);
        $this->assertSame([], $data['actions'][0]['config']['attributeIds']);
        $uri = '/saved-search-automations/'.$data['id'];

        // Its workspace cannot be removed
        $this->assertViolation('workspaceId', 'PATCH', $uri, ['workspaceId' => '']);
        $this->assertViolation('workspaceId', 'PATCH', $uri, ['workspaceId' => null]);

        // The renditions belong to the workspace of the automation
        $other = $this->createOtherWorkspace(self::USER, 'other');
        $otherPreview = $this->getPreviewRendition($other);
        $this->assertViolation('actions[0].config.renditionIds', 'PATCH', $uri, ['actions' => [self::shareExportAction($otherPreview)]]);
        // Changing the workspace checks the actions again
        $this->assertViolation('workspaceId', 'PATCH', $uri, ['workspaceId' => $other->getId()]);

        $data = $this->apiJson('PATCH', $uri, self::USER, [
            'workspaceId' => $other->getId(),
            'actions' => [self::shareExportAction($otherPreview)],
        ]);
        $this->assertSame($other->getId(), $data['workspaceId']);
        $this->assertSame([$otherPreview->getId()], $data['actions'][0]['config']['renditionIds']);
    }

    public function testWorkspaceNotReadable(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $other = $this->createOtherWorkspace(self::OTHER, 'other');

        $this->assertViolation('workspaceId', 'POST', '/saved-search-automations', $this->payload($savedSearch, $tag, ['workspaceId' => $other->getId()]));
        $this->assertViolation('workspaceId', 'POST', '/saved-search-automations', $this->payload($savedSearch, $tag, ['workspaceId' => '00000000-0000-4000-8000-000000000000']));
        $this->assertViolation('workspaceId', 'POST', '/saved-search-automations', $this->payload($savedSearch, $tag, ['workspaceId' => 'not-an-id']));
    }

    private function findAutomationEntity(string $id): SavedSearchAutomation
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(SavedSearchAutomation::class, $id);
    }

    public function testOnlyTheOwnerOfTheSavedSearchManagesItsAutomations(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        // An editor of the saved search must not act with the rights of its owner
        $this->grantUserOnObject(self::OTHER, $savedSearch, PermissionInterface::VIEW | PermissionInterface::EDIT | PermissionInterface::DELETE | PermissionInterface::OWNER);
        $this->assertFalse($this->apiJson('GET', '/saved-searches/'.$savedSearch->getId(), self::OTHER)['capabilities']['manageAutomations']);

        $this->assertStatus(403, 'POST', '/saved-search-automations', self::OTHER, $this->payload($savedSearch, $tag));
        $this->assertStatus(403, 'GET', '/saved-search-automations', self::OTHER, query: ['savedSearch' => $savedSearch->getId()]);
        $this->assertStatus(401, 'GET', '/saved-search-automations', null, query: ['savedSearch' => $savedSearch->getId()]);

        $id = $this->createAutomation($savedSearch, $tag)['id'];
        $uri = '/saved-search-automations/'.$id;
        $this->assertStatus(403, 'GET', $uri, self::OTHER);
        $this->assertStatus(403, 'PATCH', $uri, self::OTHER, ['name' => 'Hijack']);
        $this->assertStatus(403, 'POST', $uri.'/run', self::OTHER, ['dryRun' => false]);
        $this->assertStatus(403, 'POST', $uri.'/reset-cursor', self::OTHER, ['mode' => 'empty']);
        $this->assertStatus(403, 'GET', '/automation-runs', self::OTHER, query: ['automation' => $id]);
        $this->assertStatus(403, 'DELETE', $uri, self::OTHER);

        // Admins manage every automation
        $this->assertSame('By admin', $this->apiJson('PATCH', $uri, self::ADMIN, ['name' => 'By admin'])['name']);
    }

    public function testUnknownResources(): void
    {
        $this->assertStatus(404, 'GET', '/saved-search-automations', self::USER, query: ['savedSearch' => '00000000-0000-4000-8000-000000000000']);
        $this->assertStatus(404, 'POST', '/saved-search-automations/00000000-0000-4000-8000-000000000000/run', self::USER, ['dryRun' => true]);
        $this->assertStatus(404, 'GET', '/automation-runs', self::USER, query: ['automation' => '00000000-0000-4000-8000-000000000000']);
    }

    public function testRunCreatesAPendingRun(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $id = $this->createAutomation($savedSearch, $tag)['id'];

        $client = static::createClient();
        $client->disableReboot();
        $task = $this->interceptTransport('task');

        $response = $client->request('POST', '/saved-search-automations/'.$id.'/run', [
            'headers' => self::authHeaders(self::USER),
            'json' => ['dryRun' => true],
        ]);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $data = $response->toArray();
        $this->assertSame('automation-run', $data['@type']);
        $this->assertSame('pending', $data['status']);
        $this->assertSame('manual', $data['trigger']);
        $this->assertTrue($data['dryRun']);
        $this->assertFalse($data['limitReached']);
        $this->assertSame(self::USER, $data['initiator']['id']);
        $this->assertSame($id, $data['automationId']);

        $messages = array_values(array_filter(
            array_map(fn ($envelope): object => $envelope->getMessage(), $task->getSent()),
            fn (object $message): bool => $message instanceof RunAutomation,
        ));
        $this->assertCount(1, $messages);
        $this->assertSame($data['id'], $messages[0]->runId);

        $response = $client->request('GET', '/automation-runs', [
            'headers' => self::authHeaders(self::USER),
            'query' => ['automation' => $id],
        ]);
        $this->assertSame([$data['id']], array_column($response->toArray()['member'], 'id'));

        $run = self::getEntityManager()->find(AutomationRun::class, $data['id']);
        $this->assertInstanceOf(AutomationRun::class, $run);
    }

    public function testResetCursor(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $id = $this->createAutomation($savedSearch, $tag)['id'];

        $client = static::createClient();
        $client->disableReboot();
        $task = $this->interceptTransport('task');

        $response = $client->request('POST', '/saved-search-automations/'.$id.'/reset-cursor', [
            'headers' => self::authHeaders(self::USER),
            'json' => ['mode' => 'current'],
        ]);
        $this->assertSame(204, $response->getStatusCode(), $response->getContent(false));
        $sent = array_map(fn ($envelope): object => $envelope->getMessage(), $task->getSent());
        $this->assertCount(1, $sent);
        $this->assertInstanceOf(ResetAutomationCursor::class, $sent[0]);

        $response = $client->request('POST', '/saved-search-automations/'.$id.'/reset-cursor', [
            'headers' => self::authHeaders(self::USER),
            'json' => ['mode' => 'empty'],
        ]);
        $this->assertSame(204, $response->getStatusCode(), $response->getContent(false));

        $response = $client->request('POST', '/saved-search-automations/'.$id.'/reset-cursor', [
            'headers' => self::authHeaders(self::USER),
            'json' => ['mode' => 'whatever'],
        ]);
        $this->assertSame(422, $response->getStatusCode(), $response->getContent(false));
    }

    public function testOwnerChangeDisablesTheAutomations(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $id = $this->createAutomation($savedSearch, $tag)['id'];

        $em = self::getEntityManager();
        $savedSearch = $em->find(SavedSearch::class, $savedSearch->getId());
        $savedSearch->setOwnerId(self::OTHER);
        $em->flush();
        $em->clear();

        $automation = $em->find(SavedSearchAutomation::class, $id);
        $this->assertFalse($automation->isEnabled());
        $this->assertNull($automation->getNextRunAt());
        $this->assertSame(AutomationScopeEnum::New, $automation->getScope());
    }

    public function testCriteriaChangedByAnotherUserDisableTheAutomations(): void
    {
        $savedSearch = $this->createSavedSearch();
        $tag = $this->createTag();
        $id = $this->createAutomation($savedSearch, $tag)['id'];
        $this->grantUserOnObject(self::OTHER, $savedSearch, PermissionInterface::VIEW | PermissionInterface::EDIT);
        $uri = '/saved-searches/'.$savedSearch->getId();
        $isEnabled = function () use ($id): bool {
            $em = self::getEntityManager();
            $em->clear();

            return $em->find(SavedSearchAutomation::class, $id)->isEnabled();
        };

        // The owner chooses what their automations apply to
        $this->apiJson('PATCH', $uri, self::USER, ['data' => ['query' => 'dogs', 'sort' => ['name' => 'asc']]]);
        $this->assertTrue($isEnabled());

        // Another user may rename the search and save the same criteria again
        $this->apiJson('PATCH', $uri, self::OTHER, ['name' => 'Red dogs', 'data' => ['sort' => ['name' => 'asc'], 'query' => 'dogs']]);
        $this->assertTrue($isEnabled());

        $this->apiJson('PATCH', $uri, self::OTHER, ['data' => ['query' => 'everything']]);
        $this->assertFalse($isEnabled());
        $automation = self::getEntityManager()->find(SavedSearchAutomation::class, $id);
        $this->assertNull($automation->getNextRunAt());

        // Only the owner enables them again
        $this->apiJson('PATCH', '/saved-search-automations/'.$id, self::USER, ['enabled' => true]);
        $this->assertTrue($isEnabled());
    }

    private function interceptTransport(string $name): InMemoryTransport
    {
        /** @var TestTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.'.$name);

        return $transport->intercept();
    }
}
