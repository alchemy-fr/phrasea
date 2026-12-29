<?php

declare(strict_types=1);

namespace App\Tests\Functional\Automation;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\RoleMapper;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\CoreBundle\Util\FilesystemUtils;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Action\RemoteExportAction;
use App\Automation\AutomationActionState;
use App\Automation\AutomationBatch;
use App\Automation\AutomationRunContext;
use App\Automation\Export\ExportPathVariables;
use App\Automation\Export\RemoteFilesystemFactory;
use App\Automation\Export\RemoteHostGuard;
use App\Automation\UserContextSwitcher;
use App\Entity\Automation\SavedSearchAutomation;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\RenditionPolicy;
use App\Entity\Core\Workspace;
use App\Entity\SavedSearch\SavedSearch;
use App\Model\AssetTypeEnum;
use App\Model\AutomationTriggerEnum;
use App\Model\SavedSearchPrivacyEnum;
use App\Security\Secrets\SecretsManager;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\FileFetcher;
use App\Service\Storage\TemporaryFiles;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\UserSpace\UserSpaceTestTrait;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\SecurityBundle\Security;

final class RemoteExportActionTest extends AbstractDataboxTestCase
{
    use UserSpaceTestTrait;

    private const string OWNER = KeycloakClientTestMock::USER_UID;

    private Workspace $workspace;
    private string $remoteDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = $this->createWorkspace(['ownerId' => self::OWNER]);
        $this->remoteDir = sys_get_temp_dir().'/'.uniqid('remote-export-test', true);
        mkdir($this->remoteDir);
    }

    protected function tearDown(): void
    {
        FilesystemUtils::rrmdir($this->remoteDir);
        parent::tearDown();
    }

    /**
     * The destination is a local directory.
     */
    private function createLocalFactory(): RemoteFilesystemFactory
    {
        return new class($this->remoteDir) extends RemoteFilesystemFactory {
            public function __construct(private readonly string $dir)
            {
            }

            /**
             * @param array<string, mixed> $options
             */
            protected function createAdapter(?string $protocol, array $options): FilesystemAdapter
            {
                return new LocalFilesystemAdapter($this->dir);
            }
        };
    }

    /**
     * Serves "content of <path>" for each file, without any storage.
     */
    private static function createFileFetcher(): FileFetcher
    {
        return new class extends FileFetcher {
            public function __construct()
            {
            }

            public function isFetchable(File $file): bool
            {
                return 'private' !== $file->getPath();
            }

            public function getFile(File $file, ?string $path = null): string
            {
                if ('broken' === $file->getPath()) {
                    throw new \RuntimeException('Storage unavailable');
                }

                $path ??= (string) tempnam(sys_get_temp_dir(), 'fetch-file');
                file_put_contents($path, 'content of '.$file->getPath());

                return $path;
            }
        };
    }

    private function createAction(?RemoteFilesystemFactory $factory = null): RemoteExportAction
    {
        $action = new RemoteExportAction(
            self::getEntityManager(),
            $factory ?? $this->createLocalFactory(),
            self::createFileFetcher(),
            new ExportPathVariables(self::getService(AssetNameResolver::class)),
            new TemporaryFiles(sys_get_temp_dir()),
        );
        $action->setSecurity(self::getService(Security::class));
        $action->setRoleMapper(self::getService(RoleMapper::class));

        return $action;
    }

    /**
     * Runs the action on batches of assets, as the runner does, with a configuration
     * validated by the owner.
     *
     * @param array<string, mixed> $config
     * @param Asset[][]            $batches
     */
    private function process(RemoteExportAction $action, array $config, array $batches, string $userId = self::OWNER, ?AutomationActionState $state = null): AutomationActionState
    {
        $state ??= new AutomationActionState(RemoteExportAction::TYPE);
        $em = self::getEntityManager();
        $context = new AutomationRunContext(
            runId: 'run',
            automationId: 'automation',
            automationName: 'Test',
            savedSearchId: 'search',
            savedSearchName: 'Search',
            ownerId: $userId,
            trigger: AutomationTriggerEnum::Manual,
            dryRun: false,
        );

        $config = $this->validate($config, $action);
        self::getService(UserContextSwitcher::class)->runAs($userId, function () use ($action, $config, $batches, $state, $em, $context): void {
            foreach ($batches as $assets) {
                $em->clear();
                $assets = array_map(fn (Asset $asset): Asset => $em->find(Asset::class, $asset->getId()), $assets);
                $state->beginBatch();
                $action->processBatch(new AutomationBatch($assets, $config, $state, $context));
            }
            $action->finish($state, $config, $context);
        });
        $em->clear();

        return $state;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function validate(array $config, ?RemoteExportAction $action = null): array
    {
        $action ??= self::getService(RemoteExportAction::class);

        return self::getService(UserContextSwitcher::class)->runAs(self::OWNER, fn (): array => $action->validateConfig($config));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function s3Config(array $overrides = []): array
    {
        return array_merge([
            'protocol' => 's3',
            's3' => [
                'bucket' => 'exports',
                'region' => 'eu-west-3',
                'accessKeyId' => 'AKIA',
                'secretAccessKey' => 's3cr3t',
            ],
        ], $overrides);
    }

    private function createFile(string $path, string $type = 'image/jpeg', ?string $originalName = null): File
    {
        $em = self::getEntityManager();
        $file = new File();
        $file->setWorkspace($this->workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath($path);
        $file->setType($type);
        $file->setOriginalName($originalName);
        $em->persist($file);
        $em->flush();

        return $file;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createAssetWithSource(string $name, ?File $source, array $options = []): Asset
    {
        $asset = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OWNER,
            'name' => $name,
        ] + $options);
        $asset->setSource($source);
        self::getEntityManager()->flush();

        return $asset;
    }

    private function createDefinition(string $name, bool $public = true): RenditionDefinition
    {
        $em = self::getEntityManager();
        $policy = new RenditionPolicy();
        $policy->setWorkspace($this->workspace);
        $policy->setName($name.' policy');
        $policy->setPublic($public);
        $policy->setEditable(false);
        $em->persist($policy);

        $definition = new RenditionDefinition();
        $definition->setWorkspace($this->workspace);
        $definition->setPolicy($policy);
        $definition->setName($name);
        $definition->setTarget(AssetTypeEnum::Both);
        $definition->setBuildMode(RenditionDefinition::BUILD_MODE_NONE);
        $em->persist($definition);
        $em->flush();

        return $definition;
    }

    private function createRendition(Asset $asset, RenditionDefinition $definition, ?File $file): void
    {
        $em = self::getEntityManager();
        $rendition = new AssetRendition();
        $rendition->setAsset($em->find(Asset::class, $asset->getId()));
        $rendition->setDefinition($em->find(RenditionDefinition::class, $definition->getId()));
        $rendition->setFile(null !== $file ? $em->find(File::class, $file->getId()) : null);
        $em->persist($rendition);
        $em->flush();
    }

    private function readRemote(string $path): ?string
    {
        $fullPath = $this->remoteDir.'/'.$path;

        return is_file($fullPath) ? file_get_contents($fullPath) : null;
    }

    public function testExportsTheSourceFile(): void
    {
        $collection = $this->createCollection(['workspace' => $this->workspace, 'ownerId' => self::OWNER, 'name' => 'My Folder']);
        $asset = $this->createAssetWithSource('Photo', $this->createFile('files/photo', 'image/jpeg', 'photo.jpg'), ['collectionId' => $collection->getId()]);
        $withoutFile = $this->createAssetWithSource('Empty', null);
        $privateFile = $this->createAssetWithSource('Private', $this->createFile('private'));

        $state = $this->process($this->createAction(), self::s3Config(), [[$asset, $withoutFile, $privateFile]]);

        $this->assertSame(1, $state->getProcessed(), json_encode($state->getErrors()));
        $this->assertSame(2, $state->getSkipped());
        $this->assertSame(0, $state->getFailed());
        $this->assertSame('content of files/photo', $this->readRemote(sprintf('My-Folder/%s-source.jpg', $asset->getId())));
        $this->assertArrayNotHasKey('filesystem', $state->data);
    }

    public function testExportsRenditionsByName(): void
    {
        $preview = $this->createDefinition('preview');
        $thumbnail = $this->createDefinition('thumbnail');
        $this->createDefinition('poster');
        $asset = $this->createAssetWithSource('Photo', $this->createFile('files/source', 'image/png', 'photo.png'));
        $this->createRendition($asset, $preview, $this->createFile('files/preview', 'image/webp'));
        // Not built yet
        $this->createRendition($asset, $thumbnail, null);
        $withoutRendition = $this->createAssetWithSource('No rendition', $this->createFile('files/other'));

        $state = $this->process($this->createAction(), self::s3Config([
            'renditions' => ['preview', 'thumbnail', 'poster'],
            'pathTemplate' => '/{workspace}/{rendition}/{originalName}',
        ]), [[$asset, $withoutRendition]]);

        $this->assertSame(1, $state->getProcessed(), json_encode($state->getErrors()));
        $this->assertSame(1, $state->getSkipped());
        // The rendition file has no name of its own: the source one, with the rendition extension
        $this->assertSame('content of files/preview', $this->readRemote('my-workspace/preview/photo.webp'));
        $this->assertNull($this->readRemote('my-workspace/thumbnail/photo.webp'));
        $this->assertSame([[
            'assetId' => $withoutRendition->getId(),
            'message' => 'No file to export',
        ]], $state->getErrors());
    }

    public function testRenditionsAreFilteredByPermission(): void
    {
        $public = $this->createDefinition('preview');
        $restricted = $this->createDefinition('hd', public: false);
        $asset = $this->createAssetWithSource('Shared photo', $this->createFile('files/source'));
        $this->addUserOnWorkspace(KeycloakClientTestMock::OTHER_USER_UID, $this->workspace->getId());
        $this->grantUserOnObject(KeycloakClientTestMock::OTHER_USER_UID, $asset, PermissionInterface::VIEW);
        $this->createRendition($asset, $public, $this->createFile('files/preview'));
        $this->createRendition($asset, $restricted, $this->createFile('files/hd'));

        $state = $this->process($this->createAction(), self::s3Config([
            'renditions' => ['preview', 'hd'],
            'pathTemplate' => '{rendition}.{ext}',
        ]), [[$asset]], KeycloakClientTestMock::OTHER_USER_UID);

        $this->assertSame(1, $state->getProcessed(), json_encode($state->getErrors()));
        $this->assertSame('content of files/preview', $this->readRemote('preview.jpg'));
        $this->assertNull($this->readRemote('hd.jpg'));
    }

    public function testExistingFilesAreKeptUnlessOverwritten(): void
    {
        $asset = $this->createAssetWithSource('Photo', $this->createFile('files/photo'));
        file_put_contents($this->remoteDir.'/photo.jpg', 'previous');
        $config = self::s3Config(['pathTemplate' => 'photo.{ext}']);

        $state = $this->process($this->createAction(), $config, [[$asset]]);
        $this->assertSame(1, $state->getProcessed());
        $this->assertSame('previous', $this->readRemote('photo.jpg'));

        $state = $this->process($this->createAction(), $config + ['overwrite' => true], [[$asset]]);
        $this->assertSame(1, $state->getProcessed());
        $this->assertSame('content of files/photo', $this->readRemote('photo.jpg'));
    }

    public function testAFileFailureFailsTheAssetOnly(): void
    {
        $broken = $this->createAssetWithSource('Broken', $this->createFile('broken'));
        $asset = $this->createAssetWithSource('Photo', $this->createFile('files/photo'));

        $state = $this->process($this->createAction(), self::s3Config(), [[$broken, $asset]]);

        $this->assertSame(1, $state->getProcessed());
        $this->assertSame(1, $state->getFailed());
        $this->assertSame([[
            'assetId' => $broken->getId(),
            'message' => 'source: Storage unavailable',
        ]], $state->getErrors());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreachableDestinations(): array
    {
        return [
            'ftp' => [['protocol' => 'ftp', 'ftp' => ['host' => '127.0.0.1', 'port' => 1, 'username' => 'anonymous']]],
            'sftp' => [['protocol' => 'sftp', 'sftp' => ['host' => '127.0.0.1', 'port' => 1, 'username' => 'u', 'password' => 'p']]],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('unreachableDestinations')]
    public function testAnUnreachableDestinationFailsTheRemainingAssets(array $config): void
    {
        $first = $this->createAssetWithSource('First', $this->createFile('files/first'));
        $second = $this->createAssetWithSource('Second', $this->createFile('files/second'));
        $third = $this->createAssetWithSource('Third', $this->createFile('files/third'));

        // The loopback is allowed here: the connection itself must fail
        $factory = new RemoteFilesystemFactory(new RemoteHostGuard(privateHosts: '127.0.0.1'));
        $state = $this->process($this->createAction($factory), $config, [[$first, $second], [$third]]);

        $this->assertSame(0, $state->getProcessed());
        $this->assertSame(3, $state->getFailed());
        foreach ($state->getErrors() as $error) {
            $this->assertStringStartsWith('Remote server unavailable: ', $error['message']);
            $this->assertStringNotContainsString('private network', $error['message']);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('unreachableDestinations')]
    public function testADestinationOfThePrivateNetworkFailsTheAssetsWithoutBeingReached(array $config): void
    {
        $first = $this->createAssetWithSource('First', $this->createFile('files/first'));
        $second = $this->createAssetWithSource('Second', $this->createFile('files/second'));

        $state = $this->process($this->createAction(new RemoteFilesystemFactory()), $config, [[$first, $second]]);

        $this->assertSame(0, $state->getProcessed());
        $this->assertSame(2, $state->getFailed());
        foreach ($state->getErrors() as $error) {
            $this->assertSame('Remote server unavailable: The host "127.0.0.1" is unknown or belongs to a private network', $error['message']);
        }
    }

    public function testAnUnknownRenditionIsRefused(): void
    {
        try {
            $this->validate(self::s3Config(['renditions' => ['does-not-exist']]));
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            $this->assertSame('renditions', $e->getConstraintViolationList()->get(0)->getPropertyPath());
        }
    }

    public function testSecretsAreEncryptedAndNeverOutput(): void
    {
        $em = self::getEntityManager();
        $savedSearch = new SavedSearch();
        $savedSearch->setName('To export');
        $savedSearch->setOwnerId(self::USER);
        $savedSearch->setPrivacy(SavedSearchPrivacyEnum::Secret);
        $savedSearch->setData(['query' => '']);
        $em->persist($savedSearch);
        $em->flush();

        $response = $this->api('POST', '/saved-search-automations', self::USER, [
            'savedSearch' => $savedSearch->getId(),
            'name' => 'Export',
            'scope' => 'new',
            'actions' => [['type' => RemoteExportAction::TYPE, 'config' => self::s3Config()]],
        ]);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $this->assertStringNotContainsString('s3cr3t', $response->getContent(false));
        $data = $response->toArray(false);
        $s3 = $data['actions'][0]['config']['s3'];
        $this->assertNull($s3['secretAccessKey'] ?? null);
        $this->assertTrue($s3['secretAccessKeySet']);
        $this->assertSame('AKIA', $s3['accessKeyId']);

        $storedSecret = function () use ($em, $data): string {
            $em->clear();

            return $em->find(SavedSearchAutomation::class, $data['id'])->getActions()[0]['config']['s3']['secretAccessKey'];
        };
        $this->assertNotSame('s3cr3t', $storedSecret());
        $this->assertSame('s3cr3t', self::getService(SecretsManager::class)->decryptSecret($storedSecret()));

        // The masked configuration sent back keeps the secret
        $config = $data['actions'][0]['config'];
        $config['s3']['bucket'] = 'other-bucket';
        $response = $this->api('PATCH', '/saved-search-automations/'.$data['id'], self::USER, [
            'actions' => [['type' => RemoteExportAction::TYPE, 'config' => $config]],
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $this->assertStringNotContainsString('s3cr3t', $response->getContent(false));
        $this->assertSame('other-bucket', $response->toArray(false)['actions'][0]['config']['s3']['bucket']);
        $this->assertSame('s3cr3t', self::getService(SecretsManager::class)->decryptSecret($storedSecret()));
    }
}
