<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\UriJwtManager;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use Alchemy\StorageBundle\Cdn\CloudFrontUrlGenerator;
use Alchemy\StorageBundle\Storage\UrlSigner;
use App\Audit\AuditContext;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use App\Model\AuditActorTypeEnum;
use App\Security\FileDownloadTokenManager;
use App\Service\Asset\FileUrlResolver;
use Aws\CloudFront\CloudFrontClient;
use Aws\S3\S3Client;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class FileDownloadTokenManagerTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';
    private const string BASE_URI = 'https://api.test';

    public function testTheTokenTellsWhoWasGivenTheLink(): void
    {
        $user = new JwtUser('jwt', 'u1', 'alice', impersonatorId: 'admin1');
        $rendition = new AssetRendition();

        $jwt = $this->createManager($user)->createRenditionToken($rendition, 'Sunset.jpg');

        // Read by a request carrying no access token
        $token = $this->createManager(null)->validateRenditionToken($rendition->getId(), $jwt);
        $this->assertSame([
            'actorType' => AuditActorTypeEnum::User->value,
            'userId' => 'u1',
            'userName' => 'alice',
            'impersonatorId' => 'admin1',
            'clientId' => null,
        ], $token->actor);
        $this->assertSame('Sunset.jpg', $token->assetName);
    }

    public function testATokenOnlyOpensItsObject(): void
    {
        $manager = $this->createManager(new JwtUser('jwt', 'u1', 'alice'));
        $rendition = new AssetRendition();
        $jwt = $manager->createRenditionToken($rendition);
        $this->assertNull($manager->validateRenditionToken($rendition->getId(), $jwt)->assetName);

        $this->expectException(AccessDeniedHttpException::class);
        $manager->validateRenditionToken(new AssetRendition()->getId(), $jwt);
    }

    public function testATokenOnlyOpensItsUsage(): void
    {
        $manager = $this->createManager(new JwtUser('jwt', 'u1', 'alice'));
        $rendition = new AssetRendition();
        $jwt = $manager->createRenditionToken($rendition);

        $this->expectException(AccessDeniedHttpException::class);
        // A version of the same ID
        $manager->validateFileVersionToken($rendition->getId(), $jwt);
    }

    public function testTheTokenOfAFileVersion(): void
    {
        $manager = $this->createManager(new JwtUser('jwt', 'u1', 'alice'));
        $version = new AssetFileVersion();

        $token = $manager->validateFileVersionToken($version->getId(), $manager->createFileVersionToken($version, 'Sunset'));
        $this->assertSame('u1', $token->actor['userId']);
        $this->assertSame('Sunset', $token->assetName);
    }

    public function testTheTokenOfAShareOnlyOpensItsRendition(): void
    {
        $manager = $this->createManager(null);
        $share = new Share();
        $asset = new Asset();
        $definition = new RenditionDefinition();
        $jwt = $manager->createShareToken($share, $asset, $definition);

        $this->assertTrue($manager->isShareTokenValid($share->getId(), $asset->getId(), $definition->getId(), $jwt));
        $this->assertFalse($manager->isShareTokenValid(new Share()->getId(), $asset->getId(), $definition->getId(), $jwt));
        $this->assertFalse($manager->isShareTokenValid($share->getId(), new Asset()->getId(), $definition->getId(), $jwt));
        $this->assertFalse($manager->isShareTokenValid($share->getId(), $asset->getId(), new RenditionDefinition()->getId(), $jwt));
        $this->assertFalse($manager->isShareTokenValid($share->getId(), $asset->getId(), $definition->getId(), null));

        // It tells nobody: it does not open the download link of a rendition
        $this->expectException(AccessDeniedHttpException::class);
        $manager->validateRenditionToken($share->getId(), $jwt);
    }

    public function testMissingExpiredOrForgedTokensAreRefused(): void
    {
        $rendition = new AssetRendition();
        $manager = $this->createManager(null);

        foreach ([
            'missing' => null,
            'empty' => '',
            'not a token' => 'abc',
            'expired' => $this->createManager(null, ttl: -3600)->createRenditionToken($rendition),
            'another key' => $this->createManager(null, key: 'ffffffffffffffffffffffffffffffff')->createRenditionToken($rendition),
        ] as $case => $jwt) {
            try {
                $manager->validateRenditionToken($rendition->getId(), $jwt);
                $this->fail(sprintf('Token "%s" accepted', $case));
            } catch (AccessDeniedHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheTokenOfTheRequest(): void
    {
        $this->assertSame('abc', FileDownloadTokenManager::getRequestToken(Request::create('/renditions/1/download?jwt=abc')));
        $this->assertNull(FileDownloadTokenManager::getRequestToken(Request::create('/renditions/1/download')));
        $this->assertNull(FileDownloadTokenManager::getRequestToken(Request::create('/renditions/1/download?jwt[]=abc')));
    }

    private function createManager(?JwtUser $user, int $ttl = 3600, string $key = self::KEY): FileDownloadTokenManager
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/renditions'));

        $cloudFront = new CloudFrontUrlGenerator(new CloudFrontClient([
            'region' => 'eu-central-1',
            'version' => '2020-05-31',
            'credentials' => false,
        ]), 3600);
        $s3Client = new S3Client([
            'endpoint' => 'https://minio.phrasea.test',
            'region' => 'eu-central-1',
            'version' => 'latest',
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => 'ACCESS_KEY',
                'secret' => 'SECRET_KEY',
            ],
        ]);

        return new FileDownloadTokenManager(
            new UriJwtManager($key, self::BASE_URI, 60),
            new AuditContext($security, $requestStack),
            new FileUrlResolver(new UrlSigner($s3Client, 'databox', $ttl, $cloudFront), new ArrayAdapter(), new TemporaryCacheFactory()),
        );
    }
}
