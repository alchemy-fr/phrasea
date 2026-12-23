<?php

declare(strict_types=1);

namespace App\Tests\Functional\AuditLog;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Share;
use App\Entity\Core\Workspace;
use App\Entity\Log\AuditLog;
use App\Model\AuditActorTypeEnum;
use App\Model\AuditLogActionEnum;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Service\Log\AuditLogRedactor;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Asset\AssetApiTestTrait;
use App\Tests\Functional\Api\Social\SocialTestTrait;

/**
 * GET /assets/{id}/audit-logs and its CSV export: for the users managing the permissions of the asset.
 *
 * The asset belongs to OTHER, who may edit its permissions without administrating its workspace.
 */
class AssetAuditLogApiTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use AuditLogTestTrait;
    use SocialTestTrait;

    private Workspace $workspace;
    private Asset $asset;
    private int $day = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->createOwnedWorkspace();
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
        $this->asset = $this->createAsset(['workspace' => $this->workspace, 'ownerId' => self::OTHER, 'name' => 'Sunset']);
        self::getPermissionManager()->updateOrCreateAce(
            AccessControlEntryInterface::TYPE_USER_VALUE,
            self::OTHER,
            'asset',
            $this->asset->getId(),
            0,
            [DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS],
        );
        $this->day = 0;
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($this->workspace, $this->asset);

        parent::tearDown();
    }

    public function testOnlyTheUsersManagingThePermissionsReadTheHistory(): void
    {
        $asset = $this->createAsset(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'public' => true]);
        $this->grantUserOnObject(self::OTHER, $asset, PermissionInterface::VIEW | PermissionInterface::EDIT);

        foreach (['/audit-logs', '/audit-logs/export'] as $path) {
            $uri = '/assets/'.$asset->getId().$path;
            $this->request('GET', $uri, null);
            $this->assertResponseStatusCodeSame(401);
            $this->request('GET', $uri, self::OTHER);
            $this->assertResponseStatusCodeSame(403);
            $this->request('GET', '/assets/11111111-1111-4111-8111-111111111111'.$path, self::OTHER);
            $this->assertResponseStatusCodeSame(404);
            $this->request('GET', $uri, self::OWNER);
            $this->assertResponseStatusCodeSame(200);
        }

        // The whole log stays for the admins
        $this->request('GET', '/audit-logs', self::OTHER);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheEntriesOfTheAssetAndOfItsReadableShares(): void
    {
        $mine = $this->createShare(self::OTHER, [$this->asset]);
        // Whoever may share every asset of a share reads it: this one holds an asset they may not share
        $foreign = $this->createShare(self::OWNER, [
            $this->asset,
            $this->createAsset(['workspace' => $this->workspace, 'ownerId' => self::OWNER]),
        ]);
        $sibling = $this->createAsset(['workspace' => $this->workspace, 'ownerId' => self::OTHER]);
        $this->purgeLogs();

        $ofAsset = $this->createLog(AuditLogActionEnum::ObjectUpdated);
        $this->createLog(AuditLogActionEnum::ObjectUpdated, objectId: $sibling->getId());
        $ofShare = $this->createLog(AuditLogActionEnum::ObjectUpdated, objectType: Share::OBJECT_INDEX, objectId: $mine->getId());
        $ofForeignShare = $this->createLog(AuditLogActionEnum::ObjectUpdated, objectType: Share::OBJECT_INDEX, objectId: $foreign->getId());

        $data = $this->getHistory();
        $this->assertSame(2, $data['totalItems']);
        $this->assertSame([$ofShare->getId(), $ofAsset->getId()], array_column($data['member'], 'id'));
        $this->assertSame('/audit-logs/'.$ofShare->getId(), $data['member'][0]['@id']);

        $this->assertSame(
            [$ofForeignShare->getId(), $ofShare->getId(), $ofAsset->getId()],
            array_column($this->getHistory(self::ADMIN)['member'], 'id'),
        );
    }

    public function testFilters(): void
    {
        $this->purgeLogs();
        $updated = $this->createLog(AuditLogActionEnum::ObjectUpdated);
        $downloaded = $this->createLog(AuditLogActionEnum::AssetDownloaded, userId: self::OWNER);
        $moved = $this->createLog(AuditLogActionEnum::AssetMoved);
        $other = $this->createLog(AuditLogActionEnum::AssetMoved, objectId: 'another-asset');

        $list = fn (string $query): array => array_column($this->getHistory(query: $query)['member'], 'id');
        $this->assertSame([$downloaded->getId()], $list('action[]=asset_downloaded'));
        $this->assertSame([$moved->getId(), $downloaded->getId()], $list('action[]=asset_downloaded&action[]=asset_moved'));
        $this->assertSame([$downloaded->getId()], $list('userId='.self::OWNER));
        $this->assertSame([], $list('actorType=system'));
        $this->assertSame([$moved->getId(), $downloaded->getId()], $list(http_build_query(['date' => ['after' => '2026-01-02T00:00:00+00:00']])));
        $this->assertSame([$downloaded->getId()], $list('limit=1&page=2'));
        // Neither is a parameter of this operation: they do not open other entries
        $this->assertSame(
            [$moved->getId(), $downloaded->getId(), $updated->getId()],
            $list('objectId='.$other->getObjectId().'&objectType=share&workspaceId='.$this->workspace->getId()),
        );
    }

    public function testWhatOnlyTheAdminsSee(): void
    {
        $public = $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Public']);
        $secret = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Secret',
            'policy' => $this->createAttributePolicy(['workspace' => $this->workspace, 'name' => 'secret', 'public' => false, 'editable' => false]),
        ]);
        $readable = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OTHER, 'name' => 'Readable']);
        $hidden = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'Hidden']);
        $this->purgeLogs();

        $change = static fn (AttributeDefinition $definition): array => [
            'definitionId' => $definition->getId(),
            'definitionName' => $definition->getName(),
            'locale' => null,
            'op' => 'set',
            'old' => 'previous',
            'new' => 'next',
        ];
        $suggestion = static fn (AttributeDefinition $definition): array => [
            'attributeId' => 'attribute',
            'definitionId' => $definition->getId(),
            'definitionName' => $definition->getName(),
            'locale' => 'en',
            'value' => 'suggested',
            'originVendor' => 'ai',
            'originVendorContext' => 'context',
        ];

        // action, whole data, data of a user who is not an admin
        $cases = [
            [
                AuditLogActionEnum::AssetAttributeChanged,
                ['changes' => [$change($public), $change($secret)]],
                ['changes' => [array_diff_key($change($public), ['old' => true, 'new' => true])]],
            ],
            [
                AuditLogActionEnum::AttributeSuggestionAccepted,
                ['suggestions' => [$suggestion($secret), $suggestion($public)], 'replaced' => ['previous']],
                ['suggestions' => [array_diff_key($suggestion($public), ['value' => true, 'originVendorContext' => true])]],
            ],
            [
                AuditLogActionEnum::AssetMoved,
                ['oldCollectionId' => $hidden->getId(), 'newCollectionId' => $readable->getId()],
                ['newCollectionId' => $readable->getId()],
            ],
            [
                AuditLogActionEnum::AssetAddedToCollection,
                ['collectionId' => $readable->getId(), 'collectionTitle' => 'Readable'],
                ['collectionId' => $readable->getId(), 'collectionTitle' => 'Readable'],
            ],
            [
                AuditLogActionEnum::AssetRemovedFromCollection,
                ['collectionId' => $hidden->getId(), 'collectionTitle' => 'Hidden'],
                [],
            ],
            [
                AuditLogActionEnum::AssetAddedToCollection,
                ['collectionId' => '11111111-1111-4111-8111-111111111111', 'collectionTitle' => 'Deleted since'],
                [],
            ],
            [
                AuditLogActionEnum::AssetDownloaded,
                ['exportId' => 'export', 'renditions' => ['web'], 'basketIds' => ['basket']],
                ['renditions' => ['web']],
            ],
            [
                AuditLogActionEnum::AssetDownloaded,
                ['renditionNames' => ['my-crop'], 'unknown' => 'value'],
                ['renditionNames' => ['my-crop']],
            ],
            [
                AuditLogActionEnum::AssetDownloaded,
                ['fileVersion' => ['id' => 'version', 'name' => 'First draft']],
                ['fileVersion' => ['id' => 'version', 'name' => 'First draft']],
            ],
            [
                AuditLogActionEnum::AssetDownloaded,
                ['renditions' => ['web'], 'shareId' => 'share'],
                ['renditions' => ['web'], 'shareId' => 'share'],
            ],
            [
                AuditLogActionEnum::PermissionGranted,
                ['userType' => 'user', 'userId' => self::OWNER, 'mask' => 1],
                ['userType' => 'user', 'userId' => self::OWNER, 'mask' => 1],
            ],
            [
                AuditLogActionEnum::ObjectUpdated,
                ['changes' => ['privacy' => [0, 5], 'ownerId' => ['before', 'after']]],
                ['changes' => ['privacy' => [0, 5], 'ownerId' => AuditLogRedactor::REDACTED_VALUES]],
            ],
            [AuditLogActionEnum::AssetSubstituted, ['fileId' => 'file'], []],
        ];
        foreach ($cases as [$action, $data]) {
            $this->createLog($action, data: $data);
        }

        $member = array_reverse($this->getHistory()['member']);
        $this->assertCount(count($cases), $member);
        foreach ($cases as $i => [$action, , $expected]) {
            $this->assertSame($action->getKey(), $member[$i]['action']);
            $this->assertEquals(self::withoutNulls($expected), self::withoutNulls($member[$i]['data']), $action->getKey());
            $this->assertArrayNotHasKey('ip', $member[$i]);
            $this->assertSame([], $member[$i]['meta'] ?? []);
        }

        $member = array_reverse($this->getHistory(self::ADMIN)['member']);
        foreach ($cases as $i => [$action, $data]) {
            $this->assertEquals(self::withoutNulls($data), self::withoutNulls($member[$i]['data']), $action->getKey());
            $this->assertSame('10.0.0.1', $member[$i]['ip']);
            $this->assertSame(['_route' => 'test'], $member[$i]['meta']);
        }

        // The export leaves out the same data
        $rows = $this->export();
        $this->assertCount(count($cases) + 1, $rows);
        $this->assertNotContains('ip', $rows[0]);
        foreach (array_reverse(array_slice($rows, 1)) as $i => $row) {
            $data = array_combine($rows[0], $row)['data'];
            $this->assertEquals(self::withoutNulls($cases[$i][2]), self::withoutNulls('' !== $data ? json_decode($data, true, 512, JSON_THROW_ON_ERROR) : []));
        }
    }

    public function testTheExport(): void
    {
        $this->purgeLogs();
        $this->createLog(AuditLogActionEnum::ObjectUpdated, label: '=HYPERLINK("https://example.com")');
        foreach (['+1', '-1', '@SUM(A1)', "\tTab", "\rReturn"] as $label) {
            $this->createLog(AuditLogActionEnum::ObjectUpdated, label: $label);
        }
        $downloaded = $this->createLog(AuditLogActionEnum::AssetDownloaded, label: 'Sunset, "quoted"');

        $rows = $this->export(self::ADMIN);
        $this->assertSame(['date', 'action', 'actorType', 'user', 'userId', 'impersonatorId', 'objectType', 'objectId', 'objectLabel', 'correlationId', 'data', 'ip'], $rows[0]);
        $this->assertSame([
            '2026-01-07T10:00:00+00:00',
            'asset_downloaded',
            'user',
            'alice',
            self::OTHER,
            '',
            'asset',
            $this->asset->getId(),
            'Sunset, "quoted"',
            '',
            '',
            '10.0.0.1',
        ], $rows[1]);
        $this->assertSame(
            ["'\rReturn", "'\tTab", "'@SUM(A1)", "'-1", "'+1", '\'=HYPERLINK("https://example.com")'],
            array_column(array_slice($rows, 2), 8),
        );

        // The filters of the list apply
        $rows = $this->export(query: 'action[]=asset_downloaded');
        $this->assertCount(2, $rows);
        $this->assertSame($downloaded->getObjectLabel(), $rows[1][8]);
    }

    public function testTheExportReadsEveryBatch(): void
    {
        $this->purgeLogs();
        $em = self::getEntityManager();
        // Batches of 500: the entries of the same second are split between two of them
        for ($i = 0; $i < 1001; ++$i) {
            $em->persist($this->buildLog(AuditLogActionEnum::ObjectUpdated, new \DateTimeImmutable('2026-01-01T10:00:00+00:00'), label: 'n'.$i));
        }
        $em->flush();

        $labels = array_column(array_slice($this->export(), 1), 8);
        $this->assertCount(1001, $labels);
        $this->assertCount(1001, array_unique($labels));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createLog(
        AuditLogActionEnum $action,
        array $data = [],
        int $objectType = Asset::OBJECT_INDEX,
        ?string $objectId = null,
        string $userId = self::OTHER,
        ?string $label = null,
    ): AuditLog {
        // One entry a day: their order is known
        $log = $this->buildLog($action, new \DateTimeImmutable(sprintf('2026-01-%02dT10:00:00+00:00', ++$this->day)), $data, $objectType, $objectId, $userId, $label);
        $em = self::getEntityManager();
        $em->persist($log);
        $em->flush();

        return $log;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildLog(
        AuditLogActionEnum $action,
        \DateTimeImmutable $date,
        array $data = [],
        int $objectType = Asset::OBJECT_INDEX,
        ?string $objectId = null,
        string $userId = self::OTHER,
        ?string $label = null,
    ): AuditLog {
        $log = new AuditLog($date);
        $log->setAction($action);
        $log->setActorType(AuditActorTypeEnum::User);
        $log->setUserId($userId);
        $log->setUserName('alice');
        $log->setObjectType($objectType);
        $log->setObjectId($objectId ?? $this->asset->getId());
        $log->setObjectLabel($label);
        $log->setWorkspaceId($this->workspace->getId());
        $log->setIp('10.0.0.1');
        $log->setMeta(['_route' => 'test']);
        $log->setData($data);

        return $log;
    }

    /**
     * @return array<string, mixed>
     */
    private function getHistory(string $userId = self::OTHER, string $query = ''): array
    {
        $response = $this->request('GET', '/assets/'.$this->asset->getId().'/audit-logs?'.$query, $userId);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    /**
     * @return list<list<string>>
     */
    private function export(string $userId = self::OTHER, string $query = ''): array
    {
        $response = $this->request('GET', '/assets/'.$this->asset->getId().'/audit-logs/export?'.$query, $userId);
        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseHeaderSame('Content-Type', 'text/csv; charset=utf-8');
        $this->assertStringContainsString('Sunset-history.csv', $response->getHeaders()['content-disposition'][0]);

        $stream = fopen('php://memory', 'r+');
        // The export is a StreamedResponse: its content is only captured by the kernel browser
        fwrite($stream, static::getClient()->getInternalResponse()->getContent());
        rewind($stream);
        $rows = [];
        while (false !== $row = fgetcsv($stream, escape: '')) {
            $rows[] = $row;
        }

        return $rows;
    }

    private static function withoutNulls(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return array_map(self::withoutNulls(...), array_filter($value, static fn (mixed $item): bool => null !== $item));
    }
}
