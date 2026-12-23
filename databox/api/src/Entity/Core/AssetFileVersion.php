<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\ESBundle\Indexer\ESIndexableDeleteDependencyInterface;
use Alchemy\ESBundle\Indexer\ESIndexableDependencyInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Api\Provider\AssetFileVersionCollectionProvider;
use App\Api\Provider\AssetFileVersionDownloadProvider;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'asset-file-version',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Get(
            uriTemplate: '/asset-file-versions/{id}/download',
            openapi: new OpenApiOperation(
                summary: 'Downloads a version of the source file',
                description: 'The link given as `downloadUrl` of the version, with its `jwt` query parameter (403 without a valid one; no access token needed). Logs the download in the audit log, then redirects (302) to the file served as an attachment, or answers `{"url": "…"}` when JSON is asked first (`Accept: application/json`).',
            ),
            name: AssetFileVersionDownloadProvider::OPERATION,
            provider: AssetFileVersionDownloadProvider::class,
            extraProperties: [
                '_api_disable_swagger_provider' => true,
            ],
        ),
        new Delete(security: 'is_granted("DELETE", object)'),
        new GetCollection(
            parameters: [
                'assetId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Asset ID (mandatory)',
                    castToArray: false,
                ),
            ],
        ),
    ],
    normalizationContext: [
        'groups' => [
            AssetFileVersion::GROUP_LIST,
        ],
    ],
    provider: AssetFileVersionCollectionProvider::class,
)]
#[ORM\Table]
#[ORM\Entity]
class AssetFileVersion extends AbstractUuidEntity implements ESIndexableDependencyInterface, ESIndexableDeleteDependencyInterface
{
    use CreatedAtTrait;
    final public const string GROUP_READ = 'afv:read';
    final public const string GROUP_LIST = 'afv:index';

    #[ORM\Column(type: Types::STRING, length: 50, nullable: true)]
    private ?string $versionName = null;

    #[ORM\ManyToOne(targetEntity: Asset::class, inversedBy: 'fileVersions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups([AssetFileVersion::GROUP_LIST])]
    private ?Asset $asset = null;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups([AssetFileVersion::GROUP_LIST])]
    private ?File $file = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $context = [];

    /**
     * The link to download the file with: it logs the download in the audit log, then
     * redirects to the file served as an attachment. Temporary, as the URL of the file, and
     * usable without access token. Null when the content of the file is not given.
     */
    #[Groups([AssetFileVersion::GROUP_LIST])]
    public ?string $downloadUrl = null;

    public function getVersionName(): ?string
    {
        return $this->versionName;
    }

    public function setVersionName(?string $versionName): void
    {
        $this->versionName = $versionName;
    }

    #[Groups([AssetFileVersion::GROUP_LIST])]
    public function getName(): string
    {
        return $this->versionName ?? 'v-'.$this->createdAt->format('Y-m-d_H-i-s');
    }

    public function getAsset(): ?Asset
    {
        return $this->asset;
    }

    public function setAsset(?Asset $asset): void
    {
        $this->asset = $asset;
    }

    public function getFile(): ?File
    {
        return $this->file;
    }

    public function setFile(?File $file): void
    {
        $this->file = $file;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function setContext(array $context): void
    {
        $this->context = $context;
    }

    public function getIndexableDeleteDependencies(): array
    {
        return [
            $this->asset,
        ];
    }
}
