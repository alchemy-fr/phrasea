<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The waveform of an audio file is sent with it, and given with the preview of the asset.
 */
class AssetWaveformTest extends AbstractExposeTestCase
{
    private const array WAVEFORM = ['duration' => 12.5, 'peaks' => [0, 0.25, 1]];

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = (string) tempnam(sys_get_temp_dir(), 'wma');
        // The ASF Header Object GUID: stored as "audio/x-ms-wma"
        file_put_contents($this->path, "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C\xEE\x01\x00\x00\x00\x00\x00\x00\x05\x00\x00\x00\x01\x02");
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function testTheWaveformOfTheOriginalIsGivenWhenItIsThePreview(): void
    {
        $publication = $this->createPublication();
        $response = $this->postAsset($publication->getId(), ['waveform' => self::WAVEFORM]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $assetId = $this->decode($response)['id'];

        $asset = $this->getAsset($assetId);
        $this->assertEquals(self::WAVEFORM, $asset['previewWaveform']);
        $this->assertArrayNotHasKey('waveform', $asset);
    }

    public function testTheWaveformOfThePreviewSubDefinitionIsGiven(): void
    {
        $publication = $this->createPublication();
        $assetId = $this->decode($this->postAsset($publication->getId(), ['waveform' => ['duration' => 60, 'peaks' => [1]]]))['id'];

        $response = $this->request($this->getAdminToken(), 'POST', '/sub-definitions', [
            'asset_id' => $assetId,
            'name' => 'preview',
            'use_as_preview' => true,
            'waveform' => self::WAVEFORM,
        ], [
            'file' => new UploadedFile($this->path, 'preview.wma', 'video/x-ms-asf'),
        ]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        $this->assertEquals(self::WAVEFORM, $this->getAsset($assetId)['previewWaveform']);
    }

    public function testAMultipartFormGivesTheWaveformAsJson(): void
    {
        $publication = $this->createPublication();
        $this->client->request('POST', '/assets', [
            'publication_id' => $publication->getId(),
            'waveform' => json_encode(self::WAVEFORM, JSON_THROW_ON_ERROR),
        ], [
            'file' => new UploadedFile($this->path, 'song.wma', 'video/x-ms-asf'),
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->getAdminToken(),
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $response = $this->client->getResponse();
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        $this->assertEquals(self::WAVEFORM, $this->getAsset($this->decode($response)['id'])['previewWaveform']);
    }

    #[DataProvider('getInvalidWaveforms')]
    public function testAnInvalidWaveformIsRefused(mixed $waveform, int $expectedStatus): void
    {
        $publication = $this->createPublication();

        $response = $this->postAsset($publication->getId(), ['waveform' => $waveform]);
        $this->assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{0: mixed, 1: int}>
     */
    public static function getInvalidWaveforms(): iterable
    {
        yield 'not an object' => ['flat', 400];
        yield 'no duration' => [['peaks' => [0.5]], 422];
        yield 'negative duration' => [['duration' => -1, 'peaks' => [0.5]], 422];
        yield 'peak out of range' => [['duration' => 1, 'peaks' => [2]], 422];
        yield 'peak not a number' => [['duration' => 1, 'peaks' => ['0.5']], 422];
        yield 'too many peaks' => [['duration' => 1, 'peaks' => array_fill(0, 4001, 0.5)], 422];
        yield 'unknown key' => [['duration' => 1, 'peaks' => [0.5], 'rate' => 3], 422];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function postAsset(string $publicationId, array $params): Response
    {
        return $this->request($this->getAdminToken(), 'POST', '/assets', [
            'publication_id' => $publicationId,
            ...$params,
        ], [
            'file' => new UploadedFile($this->path, 'song.wma', 'video/x-ms-asf'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getAsset(string $id): array
    {
        $this->clearEmBeforeApiCall();
        $response = $this->request($this->getAdminToken(), 'GET', '/assets/'.$id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function getAdminToken(): string
    {
        return KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID);
    }
}
