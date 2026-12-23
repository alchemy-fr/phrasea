<?php

declare(strict_types=1);

namespace App\Tests\Functional\AuditLog;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\Impersonator;
use Alchemy\AuthBundle\Security\UriJwtManager;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\BatchAttributeManager;
use App\Audit\AuditContext;
use App\Consumer\Handler\Asset\AssetsDelete;
use App\Consumer\Handler\Asset\AssetsRestore;
use App\Consumer\Handler\Collection\CollectionsMoveToTrash;
use App\Consumer\Handler\Collection\CollectionsRestore;
use App\Consumer\Stamp\AuditContextStamp;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeVersion;
use App\Entity\Core\Collection;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Model\AuditActorTypeEnum;
use App\Model\AuditLogActionEnum;
use App\Security\FileDownloadTokenManager;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The actions logged explicitly: DQL/SQL writes, permissions, downloads, cascades, asynchronous handlers.
 */
class AuditLogActionsTest extends AbstractDataboxTestCase
{
    use AuditLogTestTrait;
    use RenditionTestTrait;

    private const string USER = KeycloakClientTestMock::USER_UID;
    private const string CORRELATION_ID = 'c0ffee00-0000-4000-8000-000000000000';
    private const string FILE_PATH = 'downloads/photo.jpg';

    public function testAssetTrashAndRestoreInAWorkerKeepTheActor(): void
    {
        $asset = $this->createAsset(['name' => 'To trash']);
        $this->purgeLogs();

        $this->consume(new AssetsDelete([$asset->getId()]));

        $trashed = $this->findLog(AuditLogActionEnum::ObjectTrashed, $asset->getId());
        $this->assertSame(AuditActorTypeEnum::User, $trashed->getActorType());
        $this->assertSame(self::USER, $trashed->getUserId());
        $this->assertSame('alice', $trashed->getUserName());
        $this->assertSame(self::CORRELATION_ID, $trashed->getCorrelationId());
        $this->assertSame(AuditContext::SOURCE_WORKER, $trashed->getMeta()['source']);
        $this->assertSame('/assets', $trashed->getMeta()['uri']);

        $this->consume(new AssetsRestore([$asset->getId()]));
        $restored = $this->findLog(AuditLogActionEnum::ObjectRestored, $asset->getId());
        $this->assertSame(self::USER, $restored->getUserId());
    }

    public function testCollectionTrashAndRestoreWrittenInDql(): void
    {
        $collection = $this->createCollection(['name' => 'Archives']);
        $this->purgeLogs();

        $this->consume(new CollectionsMoveToTrash([$collection->getId()]));
        $trashed = $this->findLog(AuditLogActionEnum::ObjectTrashed, $collection->getId());
        $this->assertSame('Archives', $trashed->getObjectLabel());
        $this->assertSame(self::USER, $trashed->getUserId());

        $this->consume(new CollectionsRestore([$collection->getId()]));
        $this->findLog(AuditLogActionEnum::ObjectRestored, $collection->getId());
    }

    public function testAttributeBatchLogsTheChangedDefinitionsOncePerAsset(): void
    {
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $keywords = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $a1 = $this->createAsset([
            'attributes' => [
                ['definition' => $title, 'value' => 'Blue sea'],
                ['definition' => $keywords, 'value' => 'sea'],
            ],
        ]);
        $a2 = $this->createAsset([
            'attributes' => [
                ['definition' => $title, 'value' => 'Blue sky'],
            ],
        ]);
        $this->purgeLogs();
        self::getEntityManager()->createQueryBuilder()->delete(AttributeVersion::class, 'v')->getQuery()->execute();

        $input = new AssetAttributeBatchUpdateInput();
        $input->actions = [
            self::action(BatchAttributeManager::ACTION_REPLACE, $title->getId(), 'Blue', ['replaceWith' => 'Red']),
            self::action(BatchAttributeManager::ACTION_ADD, $keywords->getId(), 'wave', ['assets' => [$a1->getId()]]),
            self::action(BatchAttributeManager::ACTION_DELETE, $keywords->getId(), null, ['assets' => [$a2->getId()]]),
        ];

        self::getService(BatchAttributeManager::class)->handleBatch(
            $a1->getWorkspaceId(),
            [$a1->getId(), $a2->getId()],
            $input,
            null,
        );

        $log = $this->findLog(AuditLogActionEnum::AssetAttributeChanged, $a1->getId());
        $changes = array_column($log->getData()['changes'], null, 'definitionName');
        $this->assertSame([
            'definitionId' => $title->getId(),
            'definitionName' => 'Title',
            'locale' => null,
            'op' => 'replace',
        ], $changes['Title']);
        $this->assertSame('add', $changes['Keywords']['op']);
        $this->assertArrayNotHasKey('new', $changes['Keywords']);

        $log2 = $this->findLog(AuditLogActionEnum::AssetAttributeChanged, $a2->getId());
        $this->assertCount(1, $log2->getData()['changes'], 'The deletion of no value changes nothing');
        $this->assertSame('Title', $log2->getData()['changes'][0]['definitionName']);

        // The values are versioned with the correlation ID of the entries as operation ID
        $versions = self::getEntityManager()->getRepository(AttributeVersion::class)->findBy(['operationId' => $log->getCorrelationId()]);
        $this->assertCount(3, $versions);
        $this->assertSame($log->getCorrelationId(), $log2->getCorrelationId());
    }

    public function testAttributeSetAndDeleteInABatch(): void
    {
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $asset = $this->createAsset([
            'attributes' => [
                ['definition' => $title, 'value' => 'Before'],
            ],
        ]);
        $this->purgeLogs();

        $manager = self::getService(BatchAttributeManager::class);
        $input = new AssetAttributeBatchUpdateInput();
        $input->actions = [self::action(BatchAttributeManager::ACTION_SET, $title->getId(), 'After')];
        $manager->handleBatch($asset->getWorkspaceId(), [$asset->getId()], $input, null);

        $change = $this->findLog(AuditLogActionEnum::AssetAttributeChanged, $asset->getId())->getData()['changes'][0];
        $this->assertSame(['set', $title->getId()], [$change['op'], $change['definitionId']]);

        $this->purgeLogs();
        $input->actions = [self::action(BatchAttributeManager::ACTION_DELETE, $title->getId(), null)];
        set_error_handler(static fn (int $errno, string $errstr): never => throw new \ErrorException($errstr, 0, $errno));
        try {
            $manager->handleBatch($asset->getWorkspaceId(), [$asset->getId()], $input, null);
        } finally {
            restore_error_handler();
        }

        $change = $this->findLog(AuditLogActionEnum::AssetAttributeChanged, $asset->getId())->getData()['changes'][0];
        $this->assertSame('delete', $change['op']);
        $this->assertNull($change['locale']);
    }

    public function testUntranslatedValueReplacedByALocalizedOne(): void
    {
        $em = self::getEntityManager();
        $name = $em->getRepository(AttributeDefinition::class)->findOneBy([
            'workspace' => $this->getOrCreateDefaultWorkspace()->getId(),
            'slug' => 'name',
        ]);
        $name->setTranslatable(true);
        $em->persist($name);
        $em->flush();
        $asset = $this->createAsset([
            'attributes' => [
                ['definition' => $name, 'value' => 'AAA'],
            ],
        ]);
        $untranslated = $em->getRepository(Attribute::class)->findOneBy([
            'asset' => $asset->getId(),
            'definition' => $name->getId(),
        ]);
        $this->purgeLogs();

        $input = new AssetAttributeBatchUpdateInput();
        $input->actions = [
            self::action(BatchAttributeManager::ACTION_SET, $name->getId(), 'AAA en', ['locale' => 'en']),
            self::action(BatchAttributeManager::ACTION_DELETE, $name->getId(), null, ['id' => $untranslated->getId()]),
        ];
        self::getService(BatchAttributeManager::class)->handleBatch($asset->getWorkspaceId(), [$asset->getId()], $input, null);

        $changes = [];
        foreach ($this->findLog(AuditLogActionEnum::AssetAttributeChanged, $asset->getId())->getData()['changes'] as $change) {
            $changes[$change['locale'] ?? 'none'] = $change;
        }
        $this->assertCount(2, $changes);
        $this->assertSame([
            'definitionId' => $name->getId(),
            'definitionName' => 'Name',
            'locale' => null,
            'op' => 'delete',
        ], $changes['none']);
        $this->assertSame([$name->getId(), 'Name', 'en'], [
            $changes['en']['definitionId'],
            $changes['en']['definitionName'],
            $changes['en']['locale'],
        ]);
    }

    public function testPermissionsGrantedChangedAndRevoked(): void
    {
        $collection = $this->createCollection(['name' => 'Shared']);
        $this->purgeLogs();
        $permissionManager = self::getPermissionManager();

        $permissionManager->updateOrCreateAce(AccessControlEntryInterface::TYPE_USER_VALUE, self::USER, Collection::OBJECT_TYPE, $collection->getId(), PermissionInterface::VIEW);
        $granted = $this->findLog(AuditLogActionEnum::PermissionGranted, $collection->getId());
        $this->assertSame(Collection::OBJECT_INDEX, $granted->getObjectType());
        $this->assertSame('Shared', $granted->getObjectLabel());
        $this->assertSame('user', $granted->getData()['userType']);
        $this->assertSame(self::USER, $granted->getData()['userId']);
        $this->assertSame(['VIEW'], $granted->getData()['permissions']);
        $this->assertNull($granted->getData()['previousMask']);

        $permissionManager->updateOrCreateAce(AccessControlEntryInterface::TYPE_USER_VALUE, self::USER, Collection::OBJECT_TYPE, $collection->getId(), PermissionInterface::VIEW | PermissionInterface::EDIT);
        $changed = $this->findLog(AuditLogActionEnum::PermissionChanged, $collection->getId());
        $this->assertSame(['VIEW'], $changed->getData()['previousPermissions']);
        $this->assertSame(['VIEW', 'EDIT'], $changed->getData()['permissions']);

        $permissionManager->deleteAce(AccessControlEntryInterface::TYPE_USER_VALUE, self::USER, Collection::OBJECT_TYPE, $collection->getId());
        $revoked = $this->findLog(AuditLogActionEnum::PermissionRevoked, $collection->getId());
        $this->assertSame(['VIEW', 'EDIT'], $revoked->getData()['previousPermissions']);
        $this->assertSame([], $revoked->getData()['permissions']);

        // An ACE on the type has no object ID
        $permissionManager->updateOrCreateAce(AccessControlEntryInterface::TYPE_USER_VALUE, self::USER, Collection::OBJECT_TYPE, null, PermissionInterface::VIEW);
        $logs = array_filter($this->findLogs(AuditLogActionEnum::PermissionGranted), static fn ($log): bool => null === $log->getObjectId());
        $this->assertCount(1, $logs);
        $this->assertSame(Collection::OBJECT_INDEX, array_values($logs)[0]->getObjectType());
    }

    public function testExportLogsADownloadPerAsset(): void
    {
        [$workspace, $defaults] = $this->createWorkspaceWithDefaults('ws-export', self::USER);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::USER, 'name' => 'Exported']);
        $main = $defaults->renditionDefinitions['main'];
        $this->createAssetRendition($asset, $main, $this->createUrlFile($workspace));
        $this->purgeLogs();

        $response = $this->jsonRequest('POST', '/asset-exports', self::USER, [
            'assets' => [$asset->getId()],
            'renditions' => [$main->getId()],
        ]);
        $this->assertResponseStatusCodeSame(201);

        $log = $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());
        $this->assertSame($response->toArray()['id'], $log->getData()['exportId']);
        $this->assertSame([$main->getId()], $log->getData()['renditions']);
        $this->assertSame(self::USER, $log->getUserId());
    }

    public function testADownloadLinkLogsTheDownloadOfWhoeverWasGivenIt(): void
    {
        [$asset, $rendition] = $this->createDownloadableAsset();
        $definitionId = $rendition->getDefinition()->getId();

        $member = $this->jsonRequest('GET', '/renditions?assetId='.$asset->getId(), self::USER)->toArray()['member'];
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $member);
        $url = $member[0]['downloadUrl'];
        $this->assertStringContainsString('/renditions/'.$rendition->getId().'/download?jwt=', $url);
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded), 'Reading the link downloads nothing');

        // Followed by the browser: without access token
        $response = $this->followDownloadUrl($url);
        $this->assertResponseStatusCodeSame(302);
        $headers = $response->getHeaders(false);
        $this->assertStringContainsString('no-store', $headers['cache-control'][0]);
        $location = $headers['location'][0];
        $this->assertStringContainsString(self::FILE_PATH, $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('image/jpeg', $query['response-content-type']);
        $this->assertSame('attachment; filename="Downloaded - Source.jpg"', $query['response-content-disposition']);

        $log = $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());
        $this->assertSame(AuditActorTypeEnum::User, $log->getActorType());
        $this->assertSame(self::USER, $log->getUserId());
        $this->assertNull($log->getImpersonatorId());
        $this->assertSame('Downloaded.png', $log->getObjectLabel());
        $this->assertSame($asset->getWorkspaceId(), $log->getWorkspaceId());
        $this->assertSame(['renditions' => [$definitionId]], $log->getData());
        $this->assertSame(AuditContext::SOURCE_API, $log->getMeta()['source']);
        $this->assertSame('/renditions/'.$rendition->getId().'/download?jwt=***', $log->getMeta()['uri']);

        // A client asking for JSON gets the URL instead of the redirection
        $this->purgeLogs();
        $response = $this->followDownloadUrl($url, 'GET', 'application/json');
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('no-store', $response->getHeaders()['cache-control'][0]);
        $data = $response->toArray();
        $this->assertSame(['url'], array_keys($data));
        $this->assertStringContainsString(self::FILE_PATH, $data['url']);
        $this->assertStringContainsString('response-content-disposition=attachment', $data['url']);
        $this->assertSame(self::USER, $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId())->getUserId());

        // A HEAD request downloads nothing
        $this->purgeLogs();
        $this->followDownloadUrl($url, 'HEAD');
        $this->assertResponseStatusCodeSame(302);
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded));

        // The view of the asset gives the link too, its list does not
        $source = $this->jsonRequest('GET', '/assets/'.$asset->getId(), self::USER)->toArray()['source'];
        $this->assertStringContainsString('/renditions/'.$rendition->getId().'/download?jwt=', $source['downloadUrl']);
    }

    public function testADownloadLinkNeedsItsToken(): void
    {
        [$asset, $rendition] = $this->createDownloadableAsset();
        [, $other] = $this->createDownloadableAsset('ws-download-2');
        $actor = [
            'actorType' => AuditActorTypeEnum::User->value,
            'userId' => self::USER,
            'userName' => 'alice',
            'impersonatorId' => null,
            'clientId' => null,
        ];
        $jwtManager = self::getService(UriJwtManager::class);
        $this->purgeLogs();

        $path = '/renditions/'.$rendition->getId().'/download';
        foreach ([
            'no token' => $path,
            'not a token' => $path.'?jwt=abc',
            'token of another rendition' => $path.'?jwt='.self::getService(FileDownloadTokenManager::class)->createRenditionToken($other),
            'token of another usage' => $path.'?jwt='.$jwtManager->createToken('file-version-download|'.$rendition->getId(), 60, ['actor' => $actor]),
            'expired token' => $path.'?jwt='.$jwtManager->createToken('rendition-download|'.$rendition->getId(), -3600, ['actor' => $actor]),
            'token telling nobody' => $path.'?jwt='.$jwtManager->createToken('rendition-download|'.$rendition->getId(), 60),
        ] as $case => $uri) {
            // Not even with an access token: the link is the authorization
            $this->jsonRequest('GET', $uri, self::USER, null, ['headers' => ['Accept' => 'text/html']]);
            $this->assertResponseStatusCodeSame(403, $case);
        }
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded));

        $this->followDownloadUrl($path.'?jwt='.$jwtManager->createToken('rendition-download|'.$rendition->getId(), 60, ['actor' => $actor]));
        $this->assertResponseStatusCodeSame(302);
        $this->assertSame(self::USER, $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId())->getUserId());
    }

    public function testADownloadLinkKeepsTheImpersonation(): void
    {
        [$asset] = $this->createDownloadableAsset();

        $member = $this->jsonRequest('GET', '/renditions?assetId='.$asset->getId(), KeycloakClientTestMock::ADMIN_UID, null, [
            'headers' => [Impersonator::HEADER => self::USER],
        ])->toArray()['member'];
        $this->assertResponseIsSuccessful();

        $this->followDownloadUrl($member[0]['downloadUrl']);
        $this->assertResponseStatusCodeSame(302);

        $log = $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());
        $this->assertSame(self::USER, $log->getUserId());
        $this->assertSame(KeycloakClientTestMock::ADMIN_UID, $log->getImpersonatorId());
    }

    public function testTheDownloadOfADynamicRenditionIsLoggedUnderItsName(): void
    {
        [$asset, , $file] = $this->createDownloadableAsset();
        $em = self::getEntityManager();
        $dynamic = new AssetRendition();
        $dynamic->setAsset($em->find(Asset::class, $asset->getId()));
        $dynamic->setName('my-crop');
        $dynamic->setBuildDefinition('image: ~');
        $dynamic->setFile($em->find(File::class, $file->getId()));
        $em->persist($dynamic);
        $em->flush();

        $urls = array_column($this->jsonRequest('GET', '/renditions?assetId='.$asset->getId(), self::USER)->toArray()['member'], 'downloadUrl', 'id');
        $this->assertResponseIsSuccessful();
        $this->purgeLogs();

        $response = $this->followDownloadUrl($urls[$dynamic->getId()]);
        $this->assertResponseStatusCodeSame(302);
        $this->assertStringContainsString(rawurlencode('filename="Downloaded - my-crop.jpg"'), $response->getHeaders(false)['location'][0]);
        $this->assertSame(['renditionNames' => ['my-crop']], $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId())->getData());
    }

    public function testTheDownloadOfAFileVersionIsLogged(): void
    {
        [$asset, $rendition] = $this->createDownloadableAsset();
        $em = self::getEntityManager();
        // A previous source file: no rendition holds it
        $file = new File();
        $file->setWorkspace($em->find(Workspace::class, $asset->getWorkspaceId()));
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath('downloads/previous.jpg');
        $file->setType('image/jpeg');
        $file->setExtension('jpg');
        $em->persist($file);
        $version = new AssetFileVersion();
        $version->setAsset($em->find(Asset::class, $asset->getId()));
        $version->setFile($file);
        $version->setVersionName('First draft');
        $em->persist($version);
        $em->flush();

        $member = $this->jsonRequest('GET', '/asset-file-versions?assetId='.$asset->getId(), self::USER)->toArray()['member'];
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $member);
        $this->assertNotEmpty($member[0]['file']['url']);
        $url = $member[0]['downloadUrl'];
        $this->assertStringContainsString('/asset-file-versions/'.$version->getId().'/download?jwt=', $url);
        $this->purgeLogs();

        $response = $this->followDownloadUrl($url);
        $this->assertResponseStatusCodeSame(302);
        $location = $response->getHeaders(false)['location'][0];
        $this->assertStringContainsString('downloads/previous.jpg', $location);
        $this->assertStringContainsString(rawurlencode('filename="Downloaded - First draft.jpg"'), $location);

        $log = $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());
        $this->assertSame(self::USER, $log->getUserId());
        $this->assertSame(['fileVersion' => ['id' => $version->getId(), 'name' => 'First draft']], $log->getData());

        // The token of a rendition does not open a version, nor the reverse
        $this->purgeLogs();
        $jwt = substr($url, strpos($url, 'jwt=') + 4);
        $this->followDownloadUrl('/renditions/'.$rendition->getId().'/download?jwt='.$jwt);
        $this->assertResponseStatusCodeSame(403);
        $this->followDownloadUrl('/asset-file-versions/'.$version->getId().'/download');
        $this->assertResponseStatusCodeSame(403);
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded));

        // Without the content of the source file (no readable rendition used as source), no link
        $source = $em->find(RenditionDefinition::class, $rendition->getDefinition()->getId());
        $source->setUseAsSource(false);
        $em->flush();
        $member = $this->jsonRequest('GET', '/asset-file-versions?assetId='.$asset->getId(), self::USER)->toArray()['member'];
        $this->assertArrayNotHasKey('url', $member[0]['file']);
        $this->assertArrayNotHasKey('downloadUrl', $member[0]);
    }

    public function testARefusedFileHasNoDownloadLink(): void
    {
        [$asset, $rendition, $file] = $this->createDownloadableAsset();
        $jwt = self::getService(FileDownloadTokenManager::class)->createRenditionToken($rendition);
        $em = self::getEntityManager();
        $em->find(File::class, $file->getId())->rejectContent('Refused');
        $em->flush();
        $this->purgeLogs();

        $member = $this->jsonRequest('GET', '/renditions?assetId='.$asset->getId(), self::USER)->toArray()['member'];
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $member);
        $this->assertArrayNotHasKey('url', $member[0]['file']);
        $this->assertArrayNotHasKey('downloadUrl', $member[0]);

        // A link handed out before the file was refused no longer serves it
        $this->followDownloadUrl('/renditions/'.$rendition->getId().'/download?jwt='.$jwt);
        $this->assertResponseStatusCodeSame(404);
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded));
    }

    public function testWorkspaceDeletionIsASingleEntry(): void
    {
        $workspace = $this->createWorkspace(['name' => 'Doomed', 'slug' => 'doomed', 'ownerId' => self::USER]);
        $workspaceId = $workspace->getId();
        $collection = $this->createCollection(['workspace' => $workspace, 'name' => 'Col']);
        $this->createAsset(['workspace' => $workspace, 'collectionId' => $collection->getId()]);
        $this->createAsset(['workspace' => $workspace]);
        $this->purgeLogs();

        static::createClient()->request('DELETE', '/workspaces/'.$workspaceId, [
            'headers' => ['Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(self::USER)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->findLog(AuditLogActionEnum::ObjectTrashed, $workspaceId);
        $deleted = $this->findLog(AuditLogActionEnum::ObjectDeleted, $workspaceId);
        $this->assertSame(Workspace::OBJECT_INDEX, $deleted->getObjectType());
        $this->assertSame('Doomed', $deleted->getObjectLabel());
        $this->assertSame(self::USER, $deleted->getUserId());
        $this->assertSame(2, $deleted->getData()['purged']['asset']);
        $this->assertSame(1, $deleted->getData()['purged']['collection']);
        $this->assertArrayNotHasKey('workspace', $deleted->getData()['purged']);

        // Nothing else logged for the cascade
        $this->assertCount(1, $this->findLogs(AuditLogActionEnum::ObjectDeleted));
    }

    public function testHardDeletedAssetsAreOneEntryEach(): void
    {
        $title = $this->createAttributeDefinition(['name' => 'Title', 'no_flush' => true]);
        $title->setNamePriority(1);
        self::getEntityManager()->flush();
        $this->assertSame(1, self::getEntityManager()->getRepository(AttributeDefinition::class)->find($title->getId())?->getNamePriority());
        $asset = $this->createAsset([
            'attributes' => [
                ['definition' => $title, 'value' => 'Gone'],
            ],
        ]);
        $this->purgeLogs();

        $this->consume(new AssetsDelete([$asset->getId()], hardDelete: true));

        $log = $this->findLog(AuditLogActionEnum::ObjectDeleted, $asset->getId());
        $this->assertSame(Asset::OBJECT_INDEX, $log->getObjectType());
        $this->assertSame('Gone', $log->getObjectLabel());
        $this->assertCount(1, $this->findLogs());
    }

    /**
     * An asset of USER whose "Source" rendition is a file of the storage.
     *
     * @return array{Asset, AssetRendition, File}
     */
    private function createDownloadableAsset(string $slug = 'ws-download'): array
    {
        [$workspace, $defaults] = $this->createWorkspaceWithDefaults($slug, self::USER);
        $em = self::getEntityManager();

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath(self::FILE_PATH);
        $file->setType('image/jpeg');
        $file->setExtension('jpg');
        $file->setOriginalName('Downloaded.png');
        $file->setSize(1234);
        $em->persist($file);

        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::USER, 'no_flush' => true]);
        $asset->setSource($file);
        $rendition = $this->createAssetRendition($asset, $defaults->renditionDefinitions['source'], $file);
        $this->purgeLogs();

        return [$asset, $rendition, $file];
    }

    /**
     * As a browser following the link does: without access token, and accepting anything
     * but JSON first.
     */
    private function followDownloadUrl(string $url, string $method = 'GET', string $accept = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'): ResponseInterface
    {
        return $this->jsonRequest($method, $url, null, null, ['headers' => ['Accept' => $accept]]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function action(string $action, string $definitionId, mixed $value, array $options = []): AttributeActionInput
    {
        $input = new AttributeActionInput();
        $input->action = $action;
        $input->definitionId = $definitionId;
        $input->value = $value;
        $input->assets = $options['assets'] ?? null;
        $input->replaceWith = $options['replaceWith'] ?? null;
        $input->locale = $options['locale'] ?? null;
        $input->id = $options['id'] ?? null;

        return $input;
    }

    /**
     * Handles a message as a worker would, with the audit context of the dispatching request.
     */
    private function consume(object $message): void
    {
        self::getService(MessageBusInterface::class)->dispatch(new Envelope($message, [
            new AuditContextStamp([
                'actorType' => AuditActorTypeEnum::User->value,
                'userId' => self::USER,
                'userName' => 'alice',
                'impersonatorId' => null,
                'clientId' => null,
                'ip' => '10.0.0.1',
                'uri' => '/assets',
                'route' => null,
                'source' => AuditContext::SOURCE_API,
                'command' => null,
                'correlationId' => self::CORRELATION_ID,
            ]),
            new ReceivedStamp('p1'),
            new ConsumedByWorkerStamp(),
        ]));
    }
}
