<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Social;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use ApiPlatform\Test\Client;
use App\Api\Provider\ShareRenditionProvider;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\RenditionPolicy;
use App\Model\AssetTypeEnum;
use App\Model\AuditActorTypeEnum;
use App\Model\AuditLogActionEnum;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\AuditLog\AuditLogTestTrait;

/**
 * A share link only delivers what is still deliverable: accepted assets, out of
 * the trash, through the renditions its policies allow (the source file included,
 * as the rendition used as source).
 */
class ShareDeliveryTest extends AbstractDataboxTestCase
{
    use AuditLogTestTrait;

    private const string ADMIN = KeycloakClientTestMock::ADMIN_UID;

    /**
     * A browser following a link accepts anything but JSON first.
     */
    private const array BROWSER = ['headers' => ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']];

    public function testTrashedOrQuarantinedAssetsAreNoLongerDelivered(): void
    {
        $client = static::createClient();
        [$asset, $definitions] = $this->createAssetWithRenditions(['preview' => true]);

        $share = $this->request($client, 'POST', '/shares', self::ADMIN, [
            'assets' => ['/assets/'.$asset->getId()],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $renditionUrl = sprintf('/s/%s/a/%s/r/%s?token=%s', $share['id'], $asset->getId(), $definitions['preview'], $share['token']);
        $publicUrl = sprintf('/shares/%s/public?token=%s', $share['id'], $share['token']);

        $client->request('GET', $renditionUrl);
        $this->assertResponseStatusCodeSame(302);

        $em = self::getEntityManager();
        $asset = $em->find(Asset::class, $asset->getId());
        $asset->setStatus(AssetStatusEnum::Quarantined);
        $em->flush();

        $client->request('GET', $renditionUrl);
        $this->assertResponseStatusCodeSame(404);
        $public = $this->request($client, 'GET', $publicUrl);
        $this->assertSame([], $public['assets']);
        $this->assertSame([], $public['alternateUrls']);

        $asset = $em->find(Asset::class, $asset->getId());
        $asset->setStatus(AssetStatusEnum::Accepted);
        $asset->delete();
        $em->flush();

        $client->request('GET', $renditionUrl);
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame([], $this->request($client, 'GET', $publicUrl)['assets']);
    }

    public function testTheDownloadLinkServesAnAttachmentAndLogsTheDownload(): void
    {
        $client = static::createClient();
        [$asset, $definitions] = $this->createAssetWithRenditions(['preview' => true, 'source' => false]);
        $share = $this->request($client, 'POST', '/shares', self::ADMIN, [
            'assets' => ['/assets/'.$asset->getId()],
        ]);
        $this->assertResponseStatusCodeSame(201);

        $alternateUrls = $this->request($client, 'GET', sprintf('/shares/%s/public?token=%s', $share['id'], $share['token']))['alternateUrls'];
        $this->assertCount(1, $alternateUrls);
        $permalink = sprintf('/s/%s/a/%s/r/%s', $share['id'], $asset->getId(), $definitions['preview']);
        $this->assertStringEndsWith($permalink.'?token='.$share['token'], $alternateUrls[0]['url']);
        $downloadUrl = $alternateUrls[0]['downloadUrl'];
        $this->assertStringEndsWith($permalink.'/download?token='.$share['token'], $downloadUrl);
        $this->purgeLogs();

        // The permalink displays the file: nothing is logged
        $response = $client->request('GET', $alternateUrls[0]['url'], self::BROWSER);
        $this->assertResponseStatusCodeSame(302);
        $this->assertStringNotContainsString('response-content-disposition', $response->getHeaders(false)['location'][0]);
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded));

        $response = $client->request('GET', $downloadUrl, self::BROWSER);
        $this->assertResponseStatusCodeSame(302);
        $headers = $response->getHeaders(false);
        $this->assertStringContainsString('no-store', $headers['cache-control'][0]);
        parse_str((string) parse_url($headers['location'][0], PHP_URL_QUERY), $query);
        $this->assertSame('image/jpeg', $query['response-content-type']);
        $this->assertSame('attachment; filename="Photo - preview.jpg"', $query['response-content-disposition']);

        $log = $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());
        $this->assertSame(AuditActorTypeEnum::Anonymous, $log->getActorType());
        $this->assertNull($log->getUserId());
        $this->assertSame(['renditions' => [$definitions['preview']], 'shareId' => $share['id']], $log->getData());
        $this->assertSame($permalink.'/download?token=***', $log->getMeta()['uri']);
        $ip = $log->getIp();

        // A client asking for JSON gets the URL of the attachment
        $this->purgeLogs();
        $data = $this->request($client, 'GET', $downloadUrl);
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('response-content-disposition=attachment', $data['url']);
        $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());

        // A signed-in visitor downloads under their name
        $this->purgeLogs();
        $this->request($client, 'GET', $downloadUrl, self::ADMIN);
        $this->assertResponseStatusCodeSame(200);
        $log = $this->findLog(AuditLogActionEnum::AssetDownloaded, $asset->getId());
        $this->assertSame(AuditActorTypeEnum::User, $log->getActorType());
        $this->assertSame(self::ADMIN, $log->getUserId());

        // A HEAD request, a rendition the link does not deliver or a wrong token log nothing
        $this->purgeLogs();
        $client->request('HEAD', $downloadUrl, self::BROWSER);
        $this->assertResponseStatusCodeSame(302);
        foreach ([
            sprintf('/s/%s/a/%s/r/%s/download?token=%s', $share['id'], $asset->getId(), $definitions['source'], $share['token']),
            $permalink.'/download?token=wrong',
            $permalink.'/download',
        ] as $uri) {
            $client->request('GET', $uri, self::BROWSER);
            $this->assertResponseStatusCodeSame(404, $uri);
        }
        $this->assertCount(0, $this->findLogs(AuditLogActionEnum::AssetDownloaded));

        // Past the limit of logged downloads, the file is served without a new entry
        $limiter = self::getService('limiter.share_download_log')->create(ShareRenditionProvider::getDownloadLogLimiterKey($ip, $share['id']));
        $limiter->consume($limiter->consume(0)->getRemainingTokens() - 1);
        $client->request('GET', $downloadUrl, self::BROWSER);
        $this->assertResponseStatusCodeSame(302);
        $this->assertCount(1, $this->findLogs(AuditLogActionEnum::AssetDownloaded));
        $client->request('GET', $downloadUrl, self::BROWSER);
        $this->assertResponseStatusCodeSame(302);
        $this->assertCount(1, $this->findLogs(AuditLogActionEnum::AssetDownloaded));
    }

    public function testPublicShareDeliversTheSourceAsASharedRendition(): void
    {
        $client = static::createClient();
        [$asset, $definitions] = $this->createAssetWithRenditions(['source' => true, 'preview' => true]);
        $publicAsset = function (array $shareInput) use ($client, $asset): array {
            $share = $this->request($client, 'POST', '/shares', self::ADMIN, [
                'assets' => ['/assets/'.$asset->getId()],
                ...$shareInput,
            ]);
            $this->assertResponseStatusCodeSame(201);

            return $this->request($client, 'GET', sprintf('/shares/%s/public?token=%s', $share['id'], $share['token']))['assets'][0];
        };

        $source = $publicAsset([])['source'] ?? null;
        $this->assertSame('source', $source['name'] ?? null);
        $this->assertSame('image/jpeg', $source['file']['type']);

        // Not when the share does not deliver its definition
        $data = $publicAsset(['renditionDefinitions' => ['/rendition-definitions/'.$definitions['preview']]]);
        $this->assertArrayNotHasKey('source', $data);
        $this->assertArrayHasKey('preview', $data);
    }

    public function testPublicShareDoesNotDeliverASourceOfANonPublicPolicy(): void
    {
        $client = static::createClient();
        [$asset] = $this->createAssetWithRenditions(['source' => false, 'preview' => true]);

        $share = $this->request($client, 'POST', '/shares', self::ADMIN, [
            'assets' => ['/assets/'.$asset->getId()],
        ]);
        $this->assertResponseStatusCodeSame(201);

        $public = $this->request($client, 'GET', sprintf('/shares/%s/public?token=%s', $share['id'], $share['token']));
        $this->assertArrayNotHasKey('source', $public['assets'][0]);
    }

    /**
     * @param array<string, bool> $renditions rendition name ("source" used as source, "preview" as preview) => whether its policy is public
     *
     * @return array{Asset, array<string, string>} the asset and the rendition definition IDs by name
     */
    private function createAssetWithRenditions(array $renditions): array
    {
        $em = self::getEntityManager();
        $workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::ADMIN]);

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath('test/'.uniqid().'.jpg');
        $file->setType('image/jpeg');
        $file->setExtension('jpg');
        $file->setSize(1234);
        $em->persist($file);

        $asset = $this->createAsset(['ownerId' => self::ADMIN, 'name' => 'Photo.png', 'no_flush' => true]);
        $asset->setSource($file);

        $policies = [];
        $definitions = [];
        foreach ($renditions as $name => $public) {
            if (!isset($policies[$public])) {
                $policy = new RenditionPolicy();
                $policy->setWorkspace($workspace);
                $policy->setName($public ? 'public' : 'restricted');
                $policy->setPublic($public);
                $policy->setEditable(false);
                $em->persist($policy);
                $policies[$public] = $policy;
            }

            $definition = new RenditionDefinition();
            $definition->setWorkspace($workspace);
            $definition->setPolicy($policies[$public]);
            $definition->setName($name);
            $definition->setTarget(AssetTypeEnum::Both);
            $definition->setBuildMode(RenditionDefinition::BUILD_MODE_PICK_SOURCE);
            $definition->setUseAsSource('source' === $name);
            $definition->setUseAsPreview('preview' === $name);
            $em->persist($definition);
            $definitions[$name] = $definition->getId();

            $rendition = new AssetRendition();
            $rendition->setAsset($asset);
            $rendition->setDefinition($definition);
            $rendition->setFile($file);
            $em->persist($rendition);
        }
        $em->flush();

        return [$asset, $definitions];
    }

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array<string, mixed>
     */
    private function request(Client $client, string $method, string $uri, ?string $userId = null, ?array $json = null): array
    {
        $options = [];
        if (null !== $userId) {
            $options['headers'] = ['Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId)];
        }
        if (null !== $json) {
            $options['json'] = $json;
        }

        $response = $client->request($method, $uri, $options);

        return $response->getStatusCode() < 300 ? $response->toArray() : [];
    }
}
