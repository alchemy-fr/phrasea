<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Export;

use App\Automation\Export\RemoteDestinationConfig;
use App\Automation\Export\RemoteFilesystemFactory;
use App\Automation\Export\RemoteHostGuard;
use App\Automation\Export\RemoteHostNotAllowedException;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * No server is ever reached here: the host is refused before any connection, or the request
 * is answered by the test.
 */
final class RemoteFilesystemFactoryTest extends TestCase
{
    private const array DNS = [
        'storage.example.com' => ['93.184.215.14'],
        // What a wildcard record of the owner of the domain may answer
        'bucket.storage.example.com' => ['10.0.0.1'],
        'db.internal' => ['10.0.0.12'],
    ];

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('getPrivateDestinations')]
    public function testADestinationOfThePrivateNetworkIsRefusedAtTheFirstOperation(array $config, string $host): void
    {
        $factory = new RemoteFilesystemFactory(new RemoteHostGuard('prod', null, static fn (string $name): array => self::DNS[$name] ?? []));

        // Nothing is resolved nor reached yet
        $filesystem = $factory->create(RemoteDestinationConfig::validate($config));

        try {
            $filesystem->fileExists('file.jpg');
            $this->fail('The destination was reached');
        } catch (\Throwable $e) {
            for ($cause = $e; null !== $cause && !$cause instanceof RemoteHostNotAllowedException; $cause = $cause->getPrevious()) {
            }
            $this->assertInstanceOf(RemoteHostNotAllowedException::class, $cause, sprintf('%s: %s', $e::class, $e->getMessage()));
            $this->assertSame(
                sprintf('Remote server unavailable: The host "%s" is unknown or belongs to a private network', $host),
                RemoteDestinationConfig::getDestinationError($e),
            );
        }
    }

    public function testAnS3RequestIsSentToTheAddressThatWasChecked(): void
    {
        $lookups = [];
        $factory = new RemoteFilesystemFactory(new RemoteHostGuard('prod', null, static function (string $name) use (&$lookups): array {
            $lookups[] = $name;

            return ['93.184.215.14'];
        }));
        $filesystem = $factory->create(RemoteDestinationConfig::validate(['protocol' => 's3', 's3' => [
            'bucket' => 'bucket',
            'accessKeyId' => 'key',
            'secretAccessKey' => 'secret',
            'endpoint' => 'https://s3.example.com:8443',
        ]]));

        $adapter = new \ReflectionProperty(Filesystem::class, 'adapter')->getValue($filesystem);
        $client = new \ReflectionProperty(AwsS3V3Adapter::class, 'client')->getValue($adapter);
        $this->assertInstanceOf(S3Client::class, $client);

        $sent = [];
        $client->getHandlerList()->setHandler(static function (CommandInterface $command, RequestInterface $request) use (&$sent): PromiseInterface {
            $sent[] = [$request->getUri()->getHost(), $command['@http']];

            return Create::promiseFor(new Result([]));
        });

        $this->assertTrue($filesystem->fileExists('a.jpg'));
        $this->assertTrue($filesystem->fileExists('b.jpg'));

        $this->assertCount(2, $sent);
        foreach ($sent as [$host, $http]) {
            $this->assertSame('bucket.s3.example.com', $host);
            $this->assertSame(['bucket.s3.example.com:8443:93.184.215.14'], $http['curl'][CURLOPT_RESOLVE]);
            $this->assertFalse($http['allow_redirects']);
        }
        // The address is checked once, then kept: the name is not asked again
        $this->assertSame(['bucket.s3.example.com'], $lookups);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function getPrivateDestinations(): iterable
    {
        $s3 = ['bucket' => 'bucket', 'accessKeyId' => 'key', 'secretAccessKey' => 'secret'];

        yield 'S3, metadata endpoint' => [['protocol' => 's3', 's3' => $s3 + ['endpoint' => 'http://169.254.169.254', 'pathStyle' => true]], '169.254.169.254'];
        yield 'S3, private name' => [['protocol' => 's3', 's3' => $s3 + ['endpoint' => 'https://db.internal:9000', 'pathStyle' => true]], 'db.internal'];
        yield 'S3, bucket as a private subdomain of a public endpoint' => [['protocol' => 's3', 's3' => $s3 + ['endpoint' => 'https://storage.example.com']], 'bucket.storage.example.com'];
        yield 'SFTP' => [['protocol' => 'sftp', 'sftp' => ['host' => 'db.internal', 'username' => 'u', 'password' => 'p']], 'db.internal'];
        yield 'SFTP, loopback' => [['protocol' => 'sftp', 'sftp' => ['host' => '127.0.0.1', 'port' => 5432, 'username' => 'u', 'password' => 'p']], '127.0.0.1'];
        yield 'FTP' => [['protocol' => 'ftp', 'ftp' => ['host' => 'db.internal', 'username' => 'u', 'password' => 'p']], 'db.internal'];
        yield 'FTP, IPv6 loopback' => [['protocol' => 'ftp', 'ftp' => ['host' => '[::1]', 'username' => 'u', 'password' => 'p']], '::1'];
    }
}
