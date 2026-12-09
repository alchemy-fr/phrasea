<?php

declare(strict_types=1);

namespace App\Border;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\When;

#[When('test')]
#[AsAlias(id: UploaderClient::class)]
class UploaderClientMock extends UploaderClient
{
    /** @var list<string> */
    private array $acknowledgedAssets = [];

    /**
     * The uploading user sent with the commits: the owner of the test workspace by default.
     *
     * Not defaulted to the constant here: the test class is missing from a --no-dev install,
     * and reflecting the default properties (container build) would evaluate it.
     */
    public ?string $userId = null;

    /**
     * Merged into the uploaded asset, as returned by the Uploader.
     *
     * @var array<string, mixed>
     */
    public array $assetData = [];

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getCommit(string $baseUrl, string $id, string $token): array
    {
        return [
            'id' => $id,
            'userId' => $this->userId ?? KeycloakClientTestMock::ADMIN_UID,
            'assets' => [
                '42',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getAsset(string $baseUrl, string $id, string $token): array
    {
        return array_merge([
            'originalName' => 'test_file.png',
            'mimeType' => 'image/png',
            'size' => 42,
            'url' => 'http://localhost/path/to/test_file.png',
            'data' => [
            ],
            'formData' => [
            ],
            'fromUploadLink' => false,
        ], $this->assetData);
    }

    #[\Override]
    public function ackAsset(string $baseUrl, string $id, string $token): void
    {
        $this->acknowledgedAssets[] = $id;
    }

    /**
     * @return list<string>
     */
    public function getAcknowledgedAssets(): array
    {
        return $this->acknowledgedAssets;
    }
}
