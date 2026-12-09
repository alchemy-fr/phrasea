<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Rendition;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MetadataManipulatorBundle\MetadataManipulator;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use App\Consumer\Handler\Asset\AssetExportProcess;
use App\Consumer\Handler\Asset\AssetExportProcessHandler;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\AssetExport;
use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Entity\Core\AssetPolicy\AssetPolicyUser;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Model\ExportStatusEnum;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Service\Storage\TemporaryFiles;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST /asset-exports, GET /asset-exports/{id}.
 */
final class AssetExportApiTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string OWNER = KeycloakClientTestMock::USER_UID;
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    /**
     * Keeps the exports (heavy) and the indexing (p1) from being handled.
     */
    private function interceptExports(): InterceptedTransports
    {
        return InterceptedTransports::intercept(self::getContainer(), 'p1', 'heavy');
    }

    /**
     * @return array{0: string, 1: string} asset ID, rendition definition ID
     */
    private function createExportableAsset(): array
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $asset = $this->createAsset(['workspace' => $ws, 'ownerId' => self::OWNER]);
        $main = $defaults->renditionDefinitions['main'];
        $this->createAssetRendition($asset, $main, $this->createUrlFile($ws));

        return [$asset->getId(), $main->getId()];
    }

    public function testCreateRequiresAuthentication(): void
    {
        $this->jsonRequest('POST', '/asset-exports', null, ['assets' => ['x'], 'renditions' => ['y']]);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testCreateValidation(): void
    {
        $response = $this->jsonRequest('POST', '/asset-exports', self::OWNER, ['assets' => [], 'renditions' => []]);
        $this->assertResponseStatusCodeSame(422);
        $paths = array_column($response->toArray(false)['violations'], 'propertyPath');
        $this->assertEqualsCanonicalizing(['assets', 'renditions'], $paths);

        $this->jsonRequest('POST', '/asset-exports', self::OWNER, []);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testCreateIsDeniedOnAnUnreadableAsset(): void
    {
        [$assetId, $definitionId] = $this->createExportableAsset();

        $this->jsonRequest('POST', '/asset-exports', self::OTHER, ['assets' => [$assetId], 'renditions' => [$definitionId]]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, self::getEntityManager()->getRepository(AssetExport::class)->count([]));
    }

    public function testCreateWithAnUnknownAssetIsNotFound(): void
    {
        $this->markTestIncomplete('BUG: AssetExportProcessor uses DoctrineUtil::findStrict() without $throw404 (src/Api/Processor/AssetExportProcessor.php:37): an unknown asset ID raises an \InvalidArgumentException, i.e. a 500.');

        // @phpstan-ignore deadCode.unreachable (reproduction of the bug, runs once it is fixed)
        $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'assets' => ['f1b4b4a8-0000-4000-8000-000000000000'],
            'renditions' => ['f1b4b4a8-0000-4000-8000-000000000001'],
        ]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreateQueuesTheExport(): void
    {
        [$assetId, $definitionId] = $this->createExportableAsset();
        $transport = $this->interceptExports();

        $response = $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'assets' => [$assetId],
            'renditions' => [$definitionId],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertJsonContains([
            '@type' => 'asset-export',
            'status' => ExportStatusEnum::Pending->value,
            'owner' => [
                'id' => self::OWNER,
                'username' => 'user',
            ],
        ]);
        $data = $response->toArray();
        $this->assertArrayNotHasKey('downloadUrl', $data, 'No archive yet');
        $this->assertArrayNotHasKey('assets', $data, 'Write-only');
        $this->assertArrayNotHasKey('renditions', $data, 'Write-only');

        $messages = array_values(array_filter(
            $transport->getSent(),
            fn ($envelope): bool => $envelope->getMessage() instanceof AssetExportProcess,
        ));
        $this->assertCount(1, $messages);
        $this->assertSame($data['id'], $messages[0]->getMessage()->id);

        /** @var AssetExport $export */
        $export = self::getEntityManager()->find(AssetExport::class, $data['id']);
        $this->assertSame([$assetId], $export->getAssets());
        $this->assertSame([$definitionId], $export->getRenditions());
        $this->assertSame(self::OWNER, $export->getOwnerId());
    }

    public function testGetExport(): void
    {
        [$assetId, $definitionId] = $this->createExportableAsset();
        $this->interceptExports();
        $exportId = $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'assets' => [$assetId],
            'renditions' => [$definitionId],
        ])->toArray()['id'];

        $this->jsonRequest('GET', '/asset-exports/'.$exportId, null);
        $this->assertResponseStatusCodeSame(401);

        $this->jsonRequest('GET', '/asset-exports/'.$exportId, self::OWNER);
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains([
            '@id' => '/asset-exports/'.$exportId,
            'id' => $exportId,
            'status' => ExportStatusEnum::Pending->value,
            'owner' => ['id' => self::OWNER],
        ]);

        $this->jsonRequest('GET', '/asset-exports/f1b4b4a8-0000-4000-8000-000000000000', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testReadyExportExposesASignedDownloadUrl(): void
    {
        [$assetId, $definitionId] = $this->createExportableAsset();
        $this->interceptExports();
        $exportId = $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'assets' => [$assetId],
            'renditions' => [$definitionId],
        ])->toArray()['id'];

        $em = self::getEntityManager();
        /** @var AssetExport $export */
        $export = $em->find(AssetExport::class, $exportId);
        $export->setStatus(ExportStatusEnum::Ready);
        $export->setPath('exports/archive.zip');
        $em->flush();

        $data = $this->jsonRequest('GET', '/asset-exports/'.$exportId, self::OWNER)->toArray();
        $this->assertSame(ExportStatusEnum::Ready->value, $data['status']);
        $this->assertStringContainsString('exports/archive.zip', $data['downloadUrl']);
    }

    /**
     * @return array{0: string[], 1: string} the basket item IDs (an asset twice, with and
     *                                       without a clip, then another one), the rendition definition ID
     */
    private function createBasketItems(string $ownerId = self::OWNER): array
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $em = self::getEntityManager();

        $first = $this->createAsset(['workspace' => $ws, 'ownerId' => self::OWNER]);
        $this->createAssetRendition($first, $main, $this->createUrlFile($ws));
        $second = $this->createAsset(['workspace' => $ws, 'ownerId' => self::OWNER]);
        $this->createAssetRendition($second, $main, $this->createUrlFile($ws));

        $basket = new Basket();
        $basket->setName('Basket');
        $basket->setOwnerId($ownerId);
        $em->persist($basket);

        $ids = [];
        foreach ([
            [$first, ['timeRange' => ['s' => 1, 'e' => 2]]],
            [$first, null],
            [$second, null],
        ] as $position => [$asset, $clip]) {
            $item = new BasketAsset();
            $item->setBasket($basket);
            $item->setAsset($asset);
            $item->setOwnerId($ownerId);
            $item->setPosition($position);
            $item->setClip($clip);
            $em->persist($item);
            $em->flush();
            $ids[] = $item->getId();
        }

        return [$ids, $main->getId()];
    }

    public function testCreateFromBasketItems(): void
    {
        [$itemIds, $definitionId] = $this->createBasketItems();
        $transport = $this->interceptExports();

        $response = $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'basketAssets' => $itemIds,
            'renditions' => [$definitionId],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertArrayNotHasKey('basketAssets', $response->toArray(), 'Write-only');
        $this->assertCount(1, array_filter(
            $transport->getSent(),
            fn ($envelope): bool => $envelope->getMessage() instanceof AssetExportProcess,
        ));

        $em = self::getEntityManager();
        /** @var AssetExport $export */
        $export = $em->find(AssetExport::class, $response->toArray()['id']);
        $this->assertSame($itemIds, $export->getBasketAssets());
        // The assets of the items, once each, in the order of the items
        $assetIds = array_map(static fn (string $id): string => $em->find(BasketAsset::class, $id)->getAsset()->getId(), $itemIds);
        $this->assertSame(array_values(array_unique($assetIds)), $export->getAssets());
        $this->assertCount(2, $export->getAssets());
    }

    public function testCreateFromBasketItemsValidation(): void
    {
        $this->jsonRequest('POST', '/asset-exports', self::OWNER, ['basketAssets' => [], 'renditions' => ['x']]);
        $this->assertResponseStatusCodeSame(422);

        $this->jsonRequest('POST', '/asset-exports', self::OWNER, ['basketAssets' => ['not-an-id'], 'renditions' => ['x']]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testCreateFromAnUnknownBasketItemIsNotFound(): void
    {
        $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'basketAssets' => ['f1b4b4a8-0000-4000-8000-000000000000'],
            'renditions' => ['f1b4b4a8-0000-4000-8000-000000000001'],
        ]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreateFromBasketItemsRequiresToReadTheBasket(): void
    {
        [$itemIds, $definitionId] = $this->createBasketItems(self::OTHER);
        $this->interceptExports();

        $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'basketAssets' => $itemIds,
            'renditions' => [$definitionId],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, self::getEntityManager()->getRepository(AssetExport::class)->count([]));

        $basket = self::getEntityManager()->find(BasketAsset::class, $itemIds[0])->getBasket();
        $this->grantUserOnObject(self::OWNER, $basket, PermissionInterface::VIEW);
        $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'basketAssets' => $itemIds,
            'renditions' => [$definitionId],
        ]);
        $this->assertResponseStatusCodeSame(201);
    }

    public function testCreateFromBasketItemsRequiresToReadTheAssets(): void
    {
        [$itemIds, $definitionId] = $this->createBasketItems();
        $this->interceptExports();

        // OTHER owns a basket holding assets of a workspace they cannot read
        $em = self::getEntityManager();
        $basket = $em->find(BasketAsset::class, $itemIds[0])->getBasket();
        $this->grantUserOnObject(self::OTHER, $basket, PermissionInterface::VIEW);

        $this->jsonRequest('POST', '/asset-exports', self::OTHER, [
            'basketAssets' => $itemIds,
            'renditions' => [$definitionId],
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testExportOfAnotherUserIsNotReadable(): void
    {
        [$assetId, $definitionId] = $this->createExportableAsset();
        $this->interceptExports();
        $exportId = $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'assets' => [$assetId],
            'renditions' => [$definitionId],
        ])->toArray()['id'];

        $this->jsonRequest('GET', '/asset-exports/'.$exportId, self::OTHER);
        $this->assertResponseStatusCodeSame(403);
    }

    private const array HALF_CROP = ['x' => 0.5, 'y' => 0, 'w' => 0.5, 'h' => 0.5];

    /**
     * An image of 200x100 as source and main rendition, stored in the (local) storage.
     *
     * @param array<string, mixed>|null $roi
     */
    private function createImageAsset(Workspace $workspace, RenditionDefinition $main, ?array $roi = null): Asset
    {
        $em = self::getEntityManager();

        $file = $this->createImageFile($workspace, 200, 100);

        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setSource($file);
        $asset->setRoi($roi);
        $em->flush();
        $this->createAssetRendition($asset, $main, $file);

        return $asset;
    }

    /**
     * A PNG image of the given size, stored in the (local) storage.
     */
    private function createImageFile(Workspace $workspace, int $width, int $height): File
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        $content = ob_get_clean();

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath(sprintf('test-exports/%s.png', uniqid()));
        $file->setType('image/png');
        $file->setExtension('png');
        $file->setOriginalName('image.png');
        $file->setSize(strlen($content));
        self::getEntityManager()->persist($file);
        self::getService(FileStorageManager::class)->store($file->getPath(), $content);

        return $file;
    }

    /**
     * Requests the export then processes it, as the worker does.
     *
     * @param array<string, mixed> $payload
     */
    private function runExport(array $payload, string $userId = self::OWNER): AssetExport
    {
        $this->interceptExports();
        $response = $this->jsonRequest('POST', '/asset-exports', $userId, $payload);
        $this->assertResponseStatusCodeSame(201);
        $exportId = $response->toArray()['id'];

        // The worker handles the export outside of any request: no current user
        self::getService('security.token_storage')->setToken(null);
        self::getService(AssetExportProcessHandler::class)(new AssetExportProcess($exportId));

        $em = self::getEntityManager();
        $em->clear();

        return $em->find(AssetExport::class, $exportId);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array{int, int}> the sizes of the exported images, in the order of their names
     */
    private function export(array $payload, string $userId = self::OWNER): array
    {
        return array_values(array_map(
            static function (string $content): array {
                $size = getimagesizefromstring($content);

                return [$size[0], $size[1]];
            },
            $this->exportImages($payload, $userId),
        ));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, string> the contents of the exported images, by name
     */
    private function exportImages(array $payload, string $userId = self::OWNER): array
    {
        return array_filter(
            $this->exportEntries($payload, $userId),
            static fn (string $name): bool => str_ends_with($name, '.png'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, string> the contents of the entries of the archive, by name
     */
    private function exportEntries(array $payload, string $userId = self::OWNER): array
    {
        $export = $this->runExport($payload, $userId);
        $this->assertSame(ExportStatusEnum::Ready, $export->getStatus());

        $zipPath = sys_get_temp_dir().'/'.uniqid('export-test').'.zip';
        $stream = self::getService(FileStorageManager::class)->getStream($export->getPath());
        file_put_contents($zipPath, $stream);
        fclose($stream);

        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($zipPath));
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = $zip->getNameIndex($i);
                if (!str_ends_with($name, '/')) {
                    $entries[$name] = $zip->getFromIndex($i);
                }
            }
            $zip->close();
        } finally {
            @unlink($zipPath);
        }
        ksort($entries);

        return $entries;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string> the names of the files of the archive
     */
    private function exportFileNames(array $payload, string $userId = self::OWNER): array
    {
        return array_keys($this->exportEntries($payload, $userId));
    }

    public function testRoiIsAppliedToTheExportedFiles(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main, ['crop' => self::HALF_CROP]);

        $this->assertSame([[100, 50]], $this->export([
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
        ]));
    }

    public function testIgnoreRoiExportsTheWholeFiles(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main, ['crop' => self::HALF_CROP]);

        $this->assertSame([[200, 100]], $this->export([
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
            'ignoreRoi' => true,
        ]));
    }

    public function testEveryFileIsExportedAcrossTheDownloadBatches(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $em = self::getEntityManager();

        // One file downloaded at once: batches of 4 items
        $_SERVER['EXPORT_DOWNLOAD_CONCURRENCY'] = $_ENV['EXPORT_DOWNLOAD_CONCURRENCY'] = '1';
        try {
            $assetIds = [];
            for ($i = 0; $i < 6; ++$i) {
                $assetIds[] = $this->createImageAsset($ws, $main, 0 === $i % 2 ? ['crop' => self::HALF_CROP] : null)->getId();
            }

            $attachment = new AssetAttachment();
            $attachment->setAsset($em->find(Asset::class, $assetIds[5]));
            $attachment->setAttachment($this->createImageAsset($ws, $main));
            $attachment->setName('attached');
            $em->persist($attachment);
            $em->flush();

            $handler = self::getService(AssetExportProcessHandler::class);
            $this->assertSame(1, new \ReflectionProperty($handler, 'downloadConcurrency')->getValue($handler));

            $sizes = $this->export([
                'assets' => $assetIds,
                'renditions' => [$main->getId()],
            ]);
        } finally {
            unset($_SERVER['EXPORT_DOWNLOAD_CONCURRENCY'], $_ENV['EXPORT_DOWNLOAD_CONCURRENCY']);
        }

        // The cropped renditions, the whole ones, and the attachment
        $this->assertEqualsCanonicalizing([
            [100, 50], [100, 50], [100, 50],
            [200, 100], [200, 100], [200, 100],
            [200, 100],
        ], $sizes);
    }

    public function testClipOfTheBasketItemReplacesTheRoi(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main, ['crop' => self::HALF_CROP]);
        $em = self::getEntityManager();

        $basket = new Basket();
        $basket->setName('Basket');
        $basket->setOwnerId(self::OWNER);
        $em->persist($basket);

        $ids = [];
        // The first one inherits the region of interest of the asset
        foreach ([null, ['crop' => ['x' => 0, 'y' => 0, 'w' => 0.25, 'h' => 1]]] as $position => $clip) {
            $item = new BasketAsset();
            $item->setBasket($basket);
            $item->setAsset($asset);
            $item->setOwnerId(self::OWNER);
            $item->setPosition($position);
            $item->setClip($clip);
            $em->persist($item);
            $em->flush();
            $ids[] = $item->getId();
        }

        $sizes = $this->export([
            'basketAssets' => $ids,
            'renditions' => [$main->getId()],
        ]);
        $this->assertEqualsCanonicalizing([[100, 50], [50, 100]], $sizes);

        $this->assertSame([[200, 100], [200, 100]], $this->export([
            'basketAssets' => $ids,
            'renditions' => [$main->getId()],
            'ignoreRoi' => true,
        ]));
    }

    /**
     * An asset readable by OTHER, with its main rendition (200x100) and a preview (50x50) that an
     * asset policy hides from OTHER.
     *
     * @return array{0: string, 1: string, 2: string} asset ID, main and preview definition IDs
     */
    private function createAssetWithAPreviewHiddenFromOther(): array
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $this->addUserOnWorkspace(self::OTHER, $ws->getId());
        $main = $defaults->renditionDefinitions['main'];
        $preview = $defaults->renditionDefinitions['preview'];
        $asset = $this->createImageAsset($ws, $main);
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        $this->createAssetRendition($asset, $preview, $this->createImageFile($ws, 50, 50));

        $em = self::getEntityManager();
        $policy = new AssetPolicy();
        $policy->setWorkspace($ws);
        $policy->setOwnerId(self::OWNER);
        $policy->setName('Hide preview');
        $policy->setActions([['action' => AssetPolicyManager::ACTION_HIDE_RENDITION, 'definitionId' => $preview->getId()]]);
        $policy->setConditions([]);
        $target = new AssetPolicyUser();
        $target->setPolicy($policy);
        $target->setUserType(AssetPolicyUser::TYPE_USER);
        $target->setUserId(self::OTHER);
        $policy->getUsers()->add($target);
        $em->persist($policy);
        $em->flush();

        return [$asset->getId(), $main->getId(), $preview->getId()];
    }

    public function testRenditionsHiddenByAnAssetPolicyAreNotExported(): void
    {
        [$assetId, $mainId, $previewId] = $this->createAssetWithAPreviewHiddenFromOther();
        $payload = ['assets' => [$assetId], 'renditions' => [$mainId, $previewId]];

        $this->assertSame([[200, 100]], $this->export($payload, self::OTHER));
        $this->assertEqualsCanonicalizing([[200, 100], [50, 50]], $this->export($payload));
    }

    public function testExportOfRenditionsAllHiddenByAnAssetPolicyFails(): void
    {
        [$assetId, , $previewId] = $this->createAssetWithAPreviewHiddenFromOther();

        $export = $this->runExport(['assets' => [$assetId], 'renditions' => [$previewId]], self::OTHER);
        $this->assertSame(ExportStatusEnum::Failed, $export->getStatus());
    }

    public function testAttachmentsAreExportedThroughTheirPublicMainOrSourceRendition(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $this->addUserOnWorkspace(self::OTHER, $ws->getId());
        $wsId = $ws->getId();
        $mainId = $defaults->renditionDefinitions['main']->getId();
        $sourceId = $defaults->renditionDefinitions['source']->getId();
        $preview = $defaults->renditionDefinitions['preview'];
        $asset = $this->createAsset(['workspace' => $ws, 'ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        $this->createAssetRendition($asset, $preview, $this->createImageFile($ws, 200, 100));
        $attached = $this->createAsset(['workspace' => $ws, 'ownerId' => self::OWNER, 'no_flush' => true]);
        $attached->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        $attached->setSource($this->createImageFile($ws, 30, 30));
        $attachedId = $attached->getId();

        $em = self::getEntityManager();
        $attachment = new AssetAttachment();
        $attachment->setAsset($asset);
        $attachment->setAttachment($attached);
        $attachment->setName('attached');
        $em->persist($attachment);
        $em->flush();

        $payload = ['assets' => [$asset->getId()], 'renditions' => [$preview->getId()]];
        // Each export clears the entity manager
        $ws = fn (): Workspace => $em->find(Workspace::class, $wsId);
        $attached = fn (): Asset => $em->find(Asset::class, $attachedId);
        $definition = fn (string $id): RenditionDefinition => $em->find(RenditionDefinition::class, $id);

        // No rendition: the original is never exported, even to the owner
        $this->assertSame([[200, 100]], $this->export($payload));

        // Restricted renditions are never chosen, even when granted
        $restricted = $this->createRenditionDefinition($ws(), $this->createRenditionPolicy($ws(), 'Restricted', public: false), 'Restricted source', [
            'priority' => 10,
        ]);
        $this->createAssetRendition($attached(), $restricted, $this->createImageFile($ws(), 60, 60));
        $this->createAssetRendition($attached(), $definition($sourceId), $this->createImageFile($ws(), 30, 30));
        $this->assertEqualsCanonicalizing([[200, 100], [30, 30]], $this->export($payload));
        $this->assertEqualsCanonicalizing([[200, 100], [30, 30]], $this->export($payload, self::OTHER));

        // The rendition used as main comes first, unless an asset policy hides it
        $this->createAssetRendition($attached(), $definition($mainId), $this->createImageFile($ws(), 40, 40));
        $this->hideRenditionFrom($ws(), $definition($mainId), self::OTHER);
        $this->assertEqualsCanonicalizing([[200, 100], [40, 40]], $this->export($payload));
        $this->assertEqualsCanonicalizing([[200, 100], [30, 30]], $this->export($payload, self::OTHER));
    }

    private function hideRenditionFrom(Workspace $workspace, RenditionDefinition $definition, string $userId): void
    {
        $em = self::getEntityManager();
        $policy = new AssetPolicy();
        $policy->setWorkspace($workspace);
        $policy->setOwnerId(self::OWNER);
        $policy->setName('Hide '.$definition->getName());
        $policy->setActions([['action' => AssetPolicyManager::ACTION_HIDE_RENDITION, 'definitionId' => $definition->getId()]]);
        $policy->setConditions([]);
        $target = new AssetPolicyUser();
        $target->setPolicy($policy);
        $target->setUserType(AssetPolicyUser::TYPE_USER);
        $target->setUserId($userId);
        $policy->getUsers()->add($target);
        $em->persist($policy);
        $em->flush();
    }

    public function testExportedMetadataOnlyHoldTheAttributesTheUserMaySee(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $this->addUserOnWorkspace(self::OTHER, $ws->getId());
        $main = $defaults->renditionDefinitions['main'];
        $main->setWriteMetadata(true);
        $em = self::getEntityManager();
        $publicPolicy = $em->getRepository(AttributePolicy::class)->findOneBy(['workspace' => $ws->getId(), 'public' => true]);
        $restrictedPolicy = $this->createAttributePolicy(['workspace' => $ws, 'name' => 'Restricted', 'public' => false]);

        $definition = function (string $name, AttributePolicy $policy, string $tag) use ($ws, $em): AttributeDefinition {
            $definition = $this->createAttributeDefinition(['workspace' => $ws, 'policy' => $policy, 'name' => $name, 'slug' => strtolower($name), 'no_flush' => true]);
            $definition->setWriteMetadata([$tag]);
            $em->flush();

            return $definition;
        };
        $visible = $definition('Visible', $publicPolicy, 'XMP-dc:Description');
        $restricted = $definition('Restricted', $restrictedPolicy, 'XMP-dc:Rights');
        $hidden = $definition('Hidden', $publicPolicy, 'XMP-dc:Source');

        $asset = $this->createImageAsset($ws, $main);
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        foreach ([[$visible, 'visible-value'], [$restricted, 'restricted-value'], [$hidden, 'hidden-value']] as [$d, $value]) {
            $attribute = new Attribute();
            $attribute->setAsset($asset);
            $attribute->setDefinition($d);
            $attribute->setValue($value);
            $attribute->setOrigin(Attribute::ORIGIN_HUMAN);
            $attribute->setPosition(0);
            $em->persist($attribute);
        }

        $policy = new AssetPolicy();
        $policy->setWorkspace($ws);
        $policy->setOwnerId(self::OWNER);
        $policy->setName('Hide an attribute');
        $policy->setActions([['action' => AssetPolicyManager::ACTION_HIDE_ATTRIBUTE, 'definitionId' => $hidden->getId()]]);
        $policy->setConditions([]);
        $target = new AssetPolicyUser();
        $target->setPolicy($policy);
        $target->setUserType(AssetPolicyUser::TYPE_USER);
        $target->setUserId(self::OTHER);
        $policy->getUsers()->add($target);
        $em->persist($policy);
        $em->flush();

        $payload = ['assets' => [$asset->getId()], 'renditions' => [$main->getId()]];

        $this->assertSame(['XMP-dc:Description' => 'visible-value'], $this->readExportedMetadata($payload, self::OTHER));
        // Owning the workspace does not grant the attributes of a restricted policy
        $this->assertSame([
            'XMP-dc:Description' => 'visible-value',
            'XMP-dc:Source' => 'hidden-value',
        ], $this->readExportedMetadata($payload, self::OWNER));

        $this->grantUserOnObject(self::OWNER, $em->find(AttributePolicy::class, $restrictedPolicy->getId()), PermissionInterface::VIEW);
        $this->assertSame([
            'XMP-dc:Description' => 'visible-value',
            'XMP-dc:Rights' => 'restricted-value',
            'XMP-dc:Source' => 'hidden-value',
        ], $this->readExportedMetadata($payload, self::OWNER));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, string> the XMP-dc values of the single exported file, by tag
     */
    private function readExportedMetadata(array $payload, string $userId): array
    {
        $images = $this->exportImages($payload, $userId);
        $this->assertCount(1, $images);

        $path = sys_get_temp_dir().'/'.uniqid('export-metadata').'.png';
        file_put_contents($path, reset($images));
        try {
            $values = [];
            foreach (self::getService(MetadataManipulator::class)->getAllMetadata(new \SplFileObject($path)) as $meta) {
                $tag = $meta->getTagGroup()->getId();
                if (in_array($tag, ['XMP-dc:Description', 'XMP-dc:Rights', 'XMP-dc:Source'], true)) {
                    $values[$tag] = $meta->getValue()->asString();
                }
            }
        } finally {
            @unlink($path);
        }
        ksort($values);

        return $values;
    }

    public function testEntriesAreNamedByTitleAndRenditionByDefault(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main);

        // No title: the name of the source file
        $this->assertSame([sprintf('content/image-png-%s.png', $main->getName())], $this->exportFileNames([
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
        ]));
    }

    public function testTemplateOfTheWorkspaceCreatesDirectories(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $ws->setExportFileNameTemplate('{rendition}/{assetId}.{ext}');
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main);

        $this->assertSame([sprintf('content/%s/%s.png', $main->getName(), $asset->getId())], $this->exportFileNames([
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
        ]));
    }

    public function testTemplateOfTheExportPrevailsOverTheWorkspaceOne(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $ws->setExportFileNameTemplate('{rendition}/{assetId}.{ext}');
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main);

        $this->assertSame([sprintf('content/export/%s-%s.png', $asset->getId(), $main->getName())], $this->exportFileNames([
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
            'fileNameTemplate' => 'export/{assetId}-{rendition}.{ext}',
        ]));
    }

    public function testEntriesOfTheSameNameAreSuffixed(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $first = $this->createImageAsset($ws, $main);
        $second = $this->createImageAsset($ws, $main);

        $this->assertSame([
            'content/image-png-2.png',
            'content/image-png.png',
        ], $this->exportFileNames([
            'assets' => [$first->getId(), $second->getId()],
            'renditions' => [$main->getId()],
            'fileNameTemplate' => '{title}.{ext}',
        ]));
    }

    public function testTemplateCannotOverwriteTheAttachments(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main);
        $em = self::getEntityManager();

        $attachment = new AssetAttachment();
        $attachment->setAsset($asset);
        $attachment->setAttachment($this->createImageAsset($ws, $main));
        $attachment->setName('attached');
        $em->persist($attachment);
        $em->flush();
        $attachmentName = sprintf('attachments/attached-%s.png', $attachment->getId());

        $entries = $this->exportFileNames([
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
            'fileNameTemplate' => $attachmentName,
        ]);
        $this->assertSame([
            'content/'.str_replace('.png', '-2.png', $attachmentName),
            'content/'.$attachmentName,
        ], $entries);
    }

    public function testSameAssetFromTwoBasketItemsGivesTwoFiles(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $asset = $this->createImageAsset($ws, $main);
        $em = self::getEntityManager();

        $basket = new Basket();
        $basket->setName('Basket');
        $basket->setOwnerId(self::OWNER);
        $em->persist($basket);

        $ids = [];
        foreach ([null, ['crop' => ['x' => 0, 'y' => 0, 'w' => 0.25, 'h' => 1]]] as $position => $clip) {
            $item = new BasketAsset();
            $item->setBasket($basket);
            $item->setAsset($asset);
            $item->setOwnerId(self::OWNER);
            $item->setPosition($position);
            $item->setClip($clip);
            $em->persist($item);
            $em->flush();
            $ids[] = $item->getId();
        }

        $images = $this->exportImages([
            'basketAssets' => $ids,
            'renditions' => [$main->getId()],
            'fileNameTemplate' => '{assetId}.{ext}',
        ]);
        $this->assertSame([
            sprintf('content/%s-2.png', $asset->getId()),
            sprintf('content/%s.png', $asset->getId()),
        ], array_keys($images));
        $this->assertEqualsCanonicalizing([[200, 100], [50, 100]], array_values(array_map(static function (string $content): array {
            $size = getimagesizefromstring($content);

            return [$size[0], $size[1]];
        }, $images)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidFileNameTemplates(): array
    {
        return [
            'unknown variable' => ['{unknown}'],
            'parent directory' => ['../x'],
            'parent directories' => ['{title}/../../x'],
            'absolute' => ['/etc/{title}'],
            'backslash' => ['..\\x'],
            'current directory' => ['a/./b'],
            'too deep' => [implode('/', array_fill(0, 11, 'a')).'.{ext}'],
        ];
    }

    #[DataProvider('invalidFileNameTemplates')]
    public function testCreateRefusesAnInvalidFileNameTemplate(string $template): void
    {
        [$assetId, $definitionId] = $this->createExportableAsset();
        $this->interceptExports();

        $response = $this->jsonRequest('POST', '/asset-exports', self::OWNER, [
            'assets' => [$assetId],
            'renditions' => [$definitionId],
            'fileNameTemplate' => $template,
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(['fileNameTemplate'], array_column($response->toArray(false)['violations'], 'propertyPath'));
    }

    public function testValuesNeverWriteOutOfTheArchive(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $main = $defaults->renditionDefinitions['main'];
        $em = self::getEntityManager();

        $assetIds = [];
        foreach (['../../evil.sh', '..', 'a\\..\\b', 'C:\\x', 'CON.jpg', "x\u{0000}y"] as $originalName) {
            $asset = $this->createImageAsset($ws, $main);
            $asset->getSource()->setOriginalName($originalName);
            $assetIds[] = $asset->getId();
        }
        $em->flush();

        // The archive is built in a directory of the temporary one
        $temporaryDir = self::getService(TemporaryFiles::class)->getDirectory();
        $dirs = [$temporaryDir, dirname($temporaryDir)];
        $before = array_map(scandir(...), $dirs);

        $entries = $this->exportFileNames([
            'assets' => $assetIds,
            'renditions' => [$main->getId()],
            'fileNameTemplate' => '{originalName}',
        ]);

        $this->assertCount(6, $entries);
        foreach ($entries as $entry) {
            $this->assertStringStartsWith('content/', $entry);
            $segments = explode('/', $entry);
            $this->assertCount(2, $segments, $entry);
            $this->assertNotContains('..', $segments, $entry);
            $this->assertNotContains('.', $segments, $entry);
            $this->assertDoesNotMatchRegularExpression('/[\\\\:\x00]/', $entry);
        }
        $this->assertContains('content/CON-.jpg', $entries);

        foreach ($dirs as $i => $dir) {
            $created = array_diff(scandir($dir), $before[$i]);
            $this->assertSame([], array_values(array_intersect($created, ['evil.sh', 'b', 'x', 'y', 'CON.jpg'])), 'Nothing written out of the archive directory');
            $this->assertFileDoesNotExist($dir.'/evil.sh');
        }
    }

    public function testWorkspaceExportFileNameTemplateSetting(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::OWNER);
        $uri = '/workspaces/'.$ws->getId();
        $admin = KeycloakClientTestMock::ADMIN_UID;

        $response = $this->jsonRequest('PATCH', $uri, $admin, ['exportFileNameTemplate' => '../{title}']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(['exportFileNameTemplate'], array_column($response->toArray(false)['violations'], 'propertyPath'));

        $this->jsonRequest('PATCH', $uri, $admin, ['exportFileNameTemplate' => '{unknown}']);
        $this->assertResponseStatusCodeSame(422);

        $this->jsonRequest('PATCH', $uri, $admin, ['exportFileNameTemplate' => '{rendition}/{title}.{ext}']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('{rendition}/{title}.{ext}', $this->jsonRequest('GET', $uri, $admin)->toArray()['exportFileNameTemplate'] ?? null);

        // Untouched when not given
        $this->jsonRequest('PATCH', $uri, $admin, ['attachTermsToExports' => false]);
        $this->assertResponseIsSuccessful();
        $this->assertSame('{rendition}/{title}.{ext}', $this->jsonRequest('GET', $uri, $admin)->toArray()['exportFileNameTemplate'] ?? null);

        $this->jsonRequest('PATCH', $uri, $admin, ['exportFileNameTemplate' => '']);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->jsonRequest('GET', $uri, $admin)->toArray()['exportFileNameTemplate'] ?? null);
        $this->assertNull(self::getEntityManager()->find(Workspace::class, $ws->getId())->getExportFileNameTemplate());
    }
}
