<?php

declare(strict_types=1);

namespace App\Tests\Functional\Import;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\StorageBundle\Upload\FileValidator;
use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Service\Asset\Exception\FileImportRefusedException;
use App\Service\Asset\FileFetcher;
use App\Service\Asset\FileImporter;
use App\Service\Storage\FileManager;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use App\Tests\Functional\InterceptedTransports;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;

/**
 * The checksum of a source file given by URL is checked once the file is downloaded: a file
 * which does not match is refused, as a file whose content is refused.
 */
final class ImportChecksumTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string EDITOR = KeycloakClientTestMock::USER_UID;
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        // The ingest workflow would download the URL
        InterceptedTransports::intercept(self::getContainer(), 'p2', 'heavy', 'heavy_low');
    }

    public function testTheChecksumIsStoredNormalized(): void
    {
        $file = $this->createAssetSource('MD5: '.strtoupper(md5(self::content())));

        $this->assertSame('md5:'.md5(self::content()), $file->getExpectedChecksum());
    }

    public function testAnInvalidChecksumIsRefused(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

        $this->jsonRequest('POST', '/assets', self::EDITOR, [
            'workspace' => '/workspaces/'.$ws->getId(),
            'sourceFile' => self::sourceFile('sha256:abc'),
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAChecksumOfAFileWhichIsNotImportedIsRefused(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

        $this->jsonRequest('POST', '/assets', self::EDITOR, [
            'workspace' => '/workspaces/'.$ws->getId(),
            'sourceFile' => ['importFile' => false] + self::sourceFile(hash('sha256', self::content())),
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAMatchingFileIsImported(): void
    {
        $file = $this->createAssetSource(hash('sha256', self::content()));

        $this->createImporter()->importFile($file);

        $file = self::getEntityManager()->find(File::class, $file->getId());
        $this->assertSame(File::STORAGE_S3_MAIN, $file->getStorage());
        $this->assertFalse($file->isContentRejected());
    }

    public function testAFileWhichDoesNotMatchIsRefused(): void
    {
        $file = $this->createAssetSource('md5:'.str_repeat('0', 32));

        try {
            $this->createImporter()->importFile($file);
            $this->fail('The file should be refused');
        } catch (FileImportRefusedException $e) {
            $this->assertStringStartsWith('Checksum mismatch: expected md5:000', $e->getPrevious()?->getMessage() ?? '');
        }

        self::getEntityManager()->clear();
        $file = self::getEntityManager()->find(File::class, $file->getId());
        $this->assertTrue($file->isContentRejected());
        $this->assertSame(File::STORAGE_URL, $file->getStorage());
    }

    private function createAssetSource(string $checksum): File
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

        $response = $this->jsonRequest('POST', '/assets', self::EDITOR, [
            'workspace' => '/workspaces/'.$ws->getId(),
            'sourceFile' => self::sourceFile($checksum),
        ]);
        $this->assertResponseStatusCodeSame(201);

        self::getEntityManager()->clear();

        return self::getEntityManager()->find(Asset::class, $response->toArray()['id'])->getSource();
    }

    /**
     * @return array<string, mixed>
     */
    private static function sourceFile(string $checksum): array
    {
        return [
            'url' => 'https://cdn.example.com/remote.png',
            'originalName' => 'remote.png',
            'type' => 'image/png',
            'isPrivate' => false,
            'importFile' => true,
            'checksum' => $checksum,
        ];
    }

    /**
     * Serves the PNG for any URL.
     */
    private function createImporter(): FileImporter
    {
        $fetcher = new class(self::content()) extends FileFetcher {
            public function __construct(private readonly string $content)
            {
            }

            public function downloadFile(File $file, array &$headers = []): string
            {
                $path = tempnam(sys_get_temp_dir(), 'fetched');
                file_put_contents($path, $this->content);

                return $path;
            }
        };

        return new FileImporter(
            self::getService(FileManager::class),
            $fetcher,
            self::getService(EntityManagerInterface::class),
            new NullLogger(),
            self::getService(FileValidator::class),
        );
    }

    private static function content(): string
    {
        return (string) base64_decode(self::PNG, true);
    }
}
