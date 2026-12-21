<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Attribute;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Attribute\AttributeInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Entity\Core\AssetPolicy\AssetPolicyUser;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\EntityListAudit;
use App\Entity\Core\Workspace;
use App\OperationTask\OperationTaskCancelledException;
use App\OperationTask\OperationTaskPusher;
use App\OperationTask\OperationTaskRegistry;
use App\OperationTask\RunContext;
use App\OperationTask\Task\AuditEntityListTask;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Service\Asset\Attribute\AttributeEntity\Audit\DuplicateTermDetector;
use App\Service\Asset\Attribute\AttributeEntity\Audit\TermScorer;
use App\Tests\Functional\AbstractSearchTestCase;
use App\Tests\Functional\InterceptedTransports;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * POST /entity-lists/{id}/audit, then GET /entity-lists/{id}/audit: the report of the requester on the
 * approved values of the list, counted in the asset index with their rights.
 */
final class EntityListAuditTest extends AbstractSearchTestCase
{
    use AttributeApiTestTrait;

    private Workspace $workspace;
    private EntityList $list;
    private AttributeDefinition $definition;
    private AttributeEntity $dog;
    private AttributeEntity $dogs;
    private AttributeEntity $cat;

    /**
     * USER owns the workspace (hence manages the list), OTHER is a mere member until granted the list values.
     */
    private function setUpScene(): void
    {
        $this->workspace = $this->createWorkspace(['ownerId' => self::USER]);
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
        $this->list = $this->createEntityList(['name' => 'Animals', 'workspace' => $this->workspace]);
        $this->definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Animals',
            'slug' => 'animals',
            'multiple' => true,
            'type' => EntityAttributeType::NAME,
            'list' => $this->list,
        ]);

        $this->dog = $this->createEntity($this->list, 'Dog');
        $this->dogs = $this->createEntity($this->list, 'dogs');
        $this->cat = $this->createEntity($this->list, 'Cat');
        $this->createEntity($this->list, 'Bird', ['status' => AttributeEntity::STATUS_PENDING]);
        $this->createEntity($this->list, '—', ['placeholder' => true]);
    }

    /**
     * @param list<array{0: AttributeEntity, 1?: int, 2?: int, 3?: ?string}> $values entity, origin, status, user accepting it
     */
    private function createSceneAsset(array $values, bool $public = true, ?string $collectionId = null, bool $embedding = false): Asset
    {
        $em = self::getEntityManager();
        $asset = $this->createAsset([
            'workspace' => $this->workspace,
            'public' => $public,
            'ownerId' => 'custom_owner',
            'collectionId' => $collectionId,
            'attributes' => array_map(fn (array $v): array => [
                'definition' => $this->definition,
                'value' => $v[0]->getId(),
                'origin' => $v[1] ?? Attribute::ORIGIN_HUMAN,
                'status' => $v[2] ?? Attribute::STATUS_VALID,
                'originVendor' => Attribute::ORIGIN_MACHINE === ($v[1] ?? Attribute::ORIGIN_HUMAN) ? 'ai.describer' : null,
            ], $values),
        ]);
        foreach ($values as $i => $v) {
            if (null !== ($v[3] ?? null)) {
                $attribute = $em->getRepository(Attribute::class)->findOneBy(['asset' => $asset->getId(), 'value' => $v[0]->getId(), 'origin' => Attribute::ORIGIN_MACHINE]);
                $attribute->setOriginUserId($v[3]);
            }
        }
        if ($embedding) {
            $vector = array_fill(0, AssetEmbedding::DIMS, 0.0);
            $vector[0] = 1.0;
            $assetEmbedding = new AssetEmbedding();
            $assetEmbedding->setAsset($asset);
            $assetEmbedding->setModel('clip');
            $assetEmbedding->setVector($vector);
            $em->persist($assetEmbedding);
        }
        $em->flush();

        return $asset;
    }

    private function hideFromOther(string $collectionId): void
    {
        $em = self::getEntityManager();
        $policy = new AssetPolicy();
        $policy->setWorkspace($this->workspace);
        $policy->setOwnerId(self::USER);
        $policy->setName('Hide');
        $policy->setConditions([['field' => 'collection', 'operator' => '=', 'value' => $collectionId]]);
        $policy->setActions([[
            'action' => AssetPolicyManager::ACTION_HIDE_ATTRIBUTE,
            'definitionId' => $this->definition->getId(),
        ]]);
        $user = new AssetPolicyUser();
        $user->setPolicy($policy);
        $user->setUserType(AssetPolicyUser::TYPE_USER);
        $user->setUserId(self::OTHER);
        $policy->getUsers()->add($user);
        $em->persist($policy);
        $em->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function audit(string $userId): array
    {
        $taskId = $this->api('POST', '/entity-lists/'.$this->list->getId().'/audit', $userId, [])->toArray()['taskId'];
        $this->assertResponseStatusCodeSame(202);

        $task = $this->api('GET', '/entity-lists/'.$this->list->getId().'/audit-tasks/'.$taskId, $userId)->toArray();
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task['status'], (string) $task['output']);

        return $this->getReport($userId);
    }

    /**
     * @return array<string, mixed>
     */
    private function getReport(string $userId): array
    {
        $response = $this->api('GET', '/entity-lists/'.$this->list->getId().'/audit', $userId);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, array<string, mixed>>
     */
    private static function termsById(array $report): array
    {
        return array_column($report['terms'], null, 'id');
    }

    public function testAuditWithTheRightsOfTheRequester(): void
    {
        $this->setUpScene();
        $secret = $this->createCollection(['workspace' => $this->workspace, 'public' => true, 'name' => 'Secret']);
        $this->hideFromOther($secret->getId());

        for ($i = 0; $i < 6; ++$i) {
            $this->createSceneAsset([[$this->dog]], embedding: true);
        }
        // Hidden from OTHER
        $this->createSceneAsset([[$this->dog]], collectionId: $secret->getId(), embedding: true);
        // Private: read by the workspace owner (USER), not by its members
        $this->createSceneAsset([[$this->dog], [$this->dogs]], public: false);
        // An AI value accepted by USER, another one not accepted (written as is), and declined suggestions
        $this->createSceneAsset([[$this->cat, Attribute::ORIGIN_MACHINE, Attribute::STATUS_VALID, self::USER]]);
        $this->createSceneAsset([[$this->cat, Attribute::ORIGIN_MACHINE]]);
        for ($i = 0; $i < 5; ++$i) {
            $this->createSceneAsset([[$this->cat, Attribute::ORIGIN_MACHINE, Attribute::STATUS_DECLINED]]);
        }
        $pendingAsset = $this->createSceneAsset([[$this->cat, Attribute::ORIGIN_MACHINE, Attribute::STATUS_REVIEW_PENDING]]);
        self::populateSearchIndices();

        // A declined suggestion is indexed as such, never as a value
        $suggestion = self::getEntityManager()->getRepository(Attribute::class)->findOneBy(['asset' => $pendingAsset->getId(), 'status' => Attribute::STATUS_REVIEW_PENDING]);
        $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::USER, ['decision' => 'decline']);
        $this->assertResponseStatusCodeSame(200);
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
        $source = self::$documentIndices['asset']->getDocument($pendingAsset->getId())->getData();
        $this->assertEquals([['definitionId' => $this->definition->getId(), 'value' => $this->cat->getId()]], $source[AttributeInterface::DECLINED_VALUES_FIELD]);
        $this->assertEmpty($source[AttributeInterface::VALUES_FIELD] ?? null);

        $report = $this->audit(self::USER);
        $this->assertSame(1, $report['definitionCount']);
        $this->assertTrue($report['diversityMeasured']);
        $terms = self::termsById($report);
        $this->assertEqualsCanonicalizing([$this->dog->getId(), $this->dogs->getId(), $this->cat->getId()], array_keys($terms), 'no pending value nor placeholder');

        $dog = $terms[$this->dog->getId()];
        $this->assertSame([8, 8, 0, 0], [$dog['values'], $dog['examples'], $dog['accepted'], $dog['declined']]);
        $this->assertSame(1.0, (float) $dog['similarity']);
        $this->assertSame(0.0, (float) $dog['diversity']);
        $this->assertNull($dog['acceptance']);
        $this->assertSame([TermScorer::ALERT_LOW_DIVERSITY, TermScorer::ALERT_DUPLICATE], $dog['alerts']);
        // (0.5 × 8/20 + 0.25 × 0) / 0.75
        $this->assertSame(27, $dog['score']);
        $this->assertFalse($dog['removed']);

        $cat = $terms[$this->cat->getId()];
        $this->assertSame([2, 1, 1, 6], [$cat['values'], $cat['examples'], $cat['accepted'], $cat['declined']]);
        $this->assertEqualsWithDelta(1 / 7, $cat['acceptance'], 0.001);
        $this->assertNull($cat['diversity']);
        $this->assertSame([TermScorer::ALERT_FEW_EXAMPLES, TermScorer::ALERT_OFTEN_DECLINED], $cat['alerts']);

        $this->assertSame([TermScorer::ALERT_FEW_EXAMPLES, TermScorer::ALERT_DUPLICATE], $terms[$this->dogs->getId()]['alerts']);
        $this->assertSame([['ids' => [$this->dog->getId(), $this->dogs->getId()], 'reasons' => [DuplicateTermDetector::REASON_SAME_FORM]]], $report['duplicates']);
        $this->assertSame(2, $report['summary'][TermScorer::ALERT_DUPLICATE]);
        $this->assertSame(2, $report['summary'][TermScorer::ALERT_FEW_EXAMPLES]);

        // OTHER may not audit the list until granted its values
        $this->api('POST', '/entity-lists/'.$this->list->getId().'/audit', self::OTHER, []);
        $this->assertResponseStatusCodeSame(403);
        $this->api('GET', '/entity-lists/'.$this->list->getId().'/audit', self::OTHER);
        $this->assertResponseStatusCodeSame(403);

        $this->grantUserOnObject(self::OTHER, $this->list, PermissionInterface::EDIT);
        // The report of USER is not theirs
        $this->api('GET', '/entity-lists/'.$this->list->getId().'/audit', self::OTHER);
        $this->assertResponseStatusCodeSame(204);

        $otherTerms = self::termsById($this->audit(self::OTHER));
        $this->assertSame(6, $otherTerms[$this->dog->getId()]['examples'], 'neither the value hidden from OTHER nor the private asset count');
        $this->assertSame([TermScorer::ALERT_UNUSED, TermScorer::ALERT_DUPLICATE], $otherTerms[$this->dogs->getId()]['alerts'], 'the private asset is not counted');

        // Each one keeps their report
        $this->assertSame(8, self::termsById($this->getReport(self::USER))[$this->dog->getId()]['examples']);
        $this->assertSame(2, self::getEntityManager()->getRepository(EntityListAudit::class)->count(['list' => $this->list->getId()]));

        // A value merged or deleted since the report is flagged as such
        $em = self::getEntityManager();
        $em->remove($em->find(AttributeEntity::class, $this->dogs->getId()));
        $em->flush();
        $terms = self::termsById($this->getReport(self::USER));
        $this->assertTrue($terms[$this->dogs->getId()]['removed']);
        $this->assertFalse($terms[$this->dog->getId()]['removed']);

        // The reports go with their list
        $this->api('DELETE', '/entity-lists/'.$this->list->getId(), self::USER);
        $this->assertResponseStatusCodeSame(204);
        $em->clear();
        $this->assertSame(0, $em->getRepository(EntityListAudit::class)->count([]));
    }

    public function testTheTaskIsRestrictedToItsRequester(): void
    {
        $this->setUpScene();
        $this->grantUserOnObject(self::OTHER, $this->list, PermissionInterface::EDIT);

        $taskId = $this->api('POST', '/entity-lists/'.$this->list->getId().'/audit', self::USER, [])->toArray()['taskId'];
        $this->api('GET', '/entity-lists/'.$this->list->getId().'/audit-tasks/'.$taskId, self::OTHER);
        $this->assertResponseStatusCodeSame(404);
        $other = $this->createEntityList(['name' => 'Other', 'workspace' => self::getEntityManager()->find(Workspace::class, $this->workspace->getId())]);
        $this->api('GET', '/entity-lists/'.$other->getId().'/audit-tasks/'.$taskId, self::USER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testARunningAuditIsAnsweredInsteadOfANewOne(): void
    {
        $this->setUpScene();
        $this->grantUserOnObject(self::OTHER, $this->list, PermissionInterface::EDIT);
        $transports = InterceptedTransports::intercept(self::getContainer(), 'task');
        try {
            $url = '/entity-lists/'.$this->list->getId().'/audit';
            $first = $this->api('POST', $url, self::USER, [])->toArray()['taskId'];
            $this->assertSame($first, $this->api('POST', $url, self::USER, [])->toArray()['taskId']);
            $this->assertResponseStatusCodeSame(202);
            $this->assertNotSame($first, $this->api('POST', $url, self::OTHER, [])->toArray()['taskId'], 'not the audit of another user');

            $task = $this->api('GET', $url.'-tasks/'.$first, self::USER)->toArray();
            $this->assertSame(OperationTask::STATUS_PENDING, $task['status']);
        } finally {
            $transports->reset();
            InterceptedTransports::stop(self::getContainer(), 'task');
        }
    }

    public function testACancelledAuditKeepsThePreviousReport(): void
    {
        $this->setUpScene();
        self::populateSearchIndices();
        $previous = $this->audit(self::USER);

        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId(self::USER);
        $task->setTask(AuditEntityListTask::NAME);
        $task->setStatus(OperationTask::STATUS_IN_PROGRESS);
        $payload = [
            'listId' => $this->list->getId(),
            'userId' => self::USER,
            'groupIds' => [],
            'definitionIds' => [$this->definition->getId()],
        ];
        $task->setPayload($payload);
        $em->persist($task);
        $em->flush();
        $em->getConnection()->update('operation_task', ['status' => OperationTask::STATUS_CANCELLED], ['id' => $task->getId()]);

        try {
            self::getService(OperationTaskRegistry::class)->getTask(AuditEntityListTask::NAME)->handle($payload, new RunContext($task, $em, self::getService(OperationTaskPusher::class), new BufferedOutput(), new NullOutput()));
            $this->fail('The audit should have stopped');
        } catch (OperationTaskCancelledException) {
        }

        $this->assertSame($previous['generatedAt'], $this->getReport(self::USER)['generatedAt']);
    }

    public function testTheDepthsNoAttributeAcceptsAreLeftOut(): void
    {
        $this->workspace = $this->createWorkspace(['ownerId' => self::USER]);
        $this->list = $this->createEntityList(['name' => 'Places', 'workspace' => $this->workspace, 'isHierarchy' => true]);
        $definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'City',
            'type' => EntityAttributeType::NAME,
            'list' => $this->list,
            'no_flush' => true,
        ]);
        $definition->setEntityHierarchyDepthMin(1);
        $france = $this->createEntity($this->list, 'France');
        $paris = $this->createEntity($this->list, 'Paris', ['parent' => $france]);
        self::populateSearchIndices();

        $this->api('GET', '/entity-lists/'.$this->list->getId().'/audit', self::USER);
        $this->assertResponseStatusCodeSame(204);

        $terms = $this->audit(self::USER)['terms'];
        $this->assertSame([$paris->getId()], array_column($terms, 'id'));
        $this->assertSame(['France'], $terms[0]['path']);
    }
}
