<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Action\RemoteExportAction;
use App\Automation\Export\ExportPathVariables;
use App\Automation\Export\RemoteFilesystemFactory;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\FileFetcher;
use App\Service\Storage\TemporaryFiles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validation of the configuration; the renditions, read from the database, and the exports
 * are tested in the functional suite.
 */
final class RemoteExportActionTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function validate(array $config): array
    {
        $action = new RemoteExportAction(
            $this->createStub(EntityManagerInterface::class),
            new RemoteFilesystemFactory(),
            $this->createStub(FileFetcher::class),
            new ExportPathVariables(new \ReflectionClass(AssetNameResolver::class)->newInstanceWithoutConstructor()),
            new TemporaryFiles(sys_get_temp_dir()),
        );

        return $action->validateConfig($config);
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

    public function testConfigIsNormalized(): void
    {
        $this->assertSame([
            'protocol' => 'sftp',
            'renditions' => [],
            'pathTemplate' => '{collection}/{assetId}-{rendition}.{ext}',
            'overwrite' => false,
            'sftp' => [
                'host' => 'files.example.com',
                'port' => 2222,
                'username' => 'bob',
                'password' => null,
                'privateKey' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----\n",
                'passphrase' => null,
                'hostFingerprint' => null,
                'root' => '/uploads',
            ],
        ], $this->validate([
            'protocol' => 'sftp',
            'pathTemplate' => '',
            'sftp' => [
                'host' => ' files.example.com ',
                'port' => '2222',
                'username' => 'bob',
                // Output flags sent back by the client
                'password' => null,
                'passwordSet' => true,
                'privateKey' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----",
                'root' => '/uploads',
            ],
            // Another destination, left in the form
            's3' => ['bucket' => 'b'],
        ]));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigs(): array
    {
        return [
            'unknown protocol' => [['protocol' => 'webdav'], 'protocol'],
            'missing bucket' => [['protocol' => 's3', 's3' => ['accessKeyId' => 'a']], 's3.bucket'],
            'missing access key' => [['protocol' => 's3', 's3' => ['bucket' => 'b']], 's3.accessKeyId'],
            'invalid endpoint' => [self::s3Config(['s3' => ['bucket' => 'b', 'accessKeyId' => 'a', 'endpoint' => 'file:///etc']]), 's3.endpoint'],
            'missing host' => [['protocol' => 'ftp', 'ftp' => ['username' => 'u']], 'ftp.host'],
            'host with a scheme' => [['protocol' => 'ftp', 'ftp' => ['host' => 'ftp://example.com', 'username' => 'u']], 'ftp.host'],
            'invalid port' => [['protocol' => 'sftp', 'sftp' => ['host' => 'example.com', 'port' => 70000, 'username' => 'u']], 'sftp.port'],
            'missing username' => [['protocol' => 'sftp', 'sftp' => ['host' => 'example.com']], 'sftp.username'],
            'key path' => [['protocol' => 'sftp', 'sftp' => ['host' => 'example.com', 'username' => 'u', 'privateKey' => '/etc/ssh/ssh_host_rsa_key']], 'sftp.privateKey'],
            'parent directory' => [self::s3Config(['pathTemplate' => '../{assetId}']), 'pathTemplate'],
            'unknown variable' => [self::s3Config(['pathTemplate' => '{assetId}-{width}']), 'pathTemplate'],
            'invalid overwrite' => [self::s3Config(['overwrite' => 'yes']), 'overwrite'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigs(array $config, string $path): void
    {
        try {
            $this->validate($config);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            $this->assertSame($path, $e->getConstraintViolationList()->get(0)->getPropertyPath());
        }
    }
}
