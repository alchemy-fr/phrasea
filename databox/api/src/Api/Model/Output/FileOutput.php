<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Api\Serializer\FlatOutputInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\FileAnalysisStateEnum;
use App\Entity\Core\Share;
use Symfony\Component\Serializer\Attribute\Groups;

class FileOutput extends AbstractUuidOutput implements FlatOutputInterface
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;

    private const array COMMON_GROUPS = [
        File::GROUP_LIST,
        File::GROUP_READ,
        File::GROUP_METADATA,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetFileVersion::GROUP_LIST,
        Share::GROUP_READ,
        Share::GROUP_PUBLIC_READ,
        AssetAttachment::GROUP_LIST,
    ];

    /**
     * The MIME type.
     */
    #[Groups([...self::COMMON_GROUPS, ResolveEntitiesOutput::GROUP_READ])]
    private ?string $type = null;

    #[Groups(self::COMMON_GROUPS)]
    public ?string $extension = null;

    #[Groups(self::COMMON_GROUPS)]
    public ?string $fileName = null;

    #[Groups(self::COMMON_GROUPS)]
    private ?int $size = null;

    #[Groups(self::COMMON_GROUPS)]
    public ?string $checksum = null;

    #[Groups(self::COMMON_GROUPS)]
    public ?string $docUniqueId = null;

    /**
     * Signed URL.
     */
    #[Groups([...self::COMMON_GROUPS, ResolveEntitiesOutput::GROUP_READ])]
    private ?string $url = null;

    /**
     * @var AlternateUrlOutput[]
     */
    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST])]
    private ?array $alternateUrls = [];

    /**
     * @var array<string, mixed>|null
     */
    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public ?array $analysis = null;

    /**
     * The MIME type detected from the content by the content check, null until
     * checked. Set with `analysis`.
     */
    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public ?string $detectedType = null;

    /**
     * Refused by the content check: only accepting its detected type (then
     * checking it again) or an admin bypass can let it in. Set with `analysis`.
     */
    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public ?bool $contentRejected = null;

    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public ?bool $accepted = null;

    /**
     * What the analysis produced. Orthogonal to `$analysisEnforced`, which says
     * whether that result actually blocks the file.
     */
    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public FileAnalysisStateEnum $analysisState = FileAnalysisStateEnum::NotAnalyzed;

    /**
     * Whether the workspace requires the file analysis, i.e. whether a failed
     * analysis blocks the file or is merely informative.
     */
    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public bool $analysisEnforced = false;

    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
        AssetAttachment::GROUP_LIST,
    ])]
    public ?\DateTimeImmutable $analyzedAt = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups([File::GROUP_METADATA])]
    public ?array $metadata = null;

    /**
     * Where this file is referenced: asset source, asset file version or asset rendition.
     *
     * @var array<int, array{type: string, assetId: string, assetTitle: ?string, name?: ?string}>|null
     */
    #[Groups([File::GROUP_LIST, File::GROUP_READ])]
    public ?array $usages = null;

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): void
    {
        $this->url = $url;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): void
    {
        $this->type = $type;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function setSize(?int $size): void
    {
        $this->size = $size;
    }

    /**
     * @return AlternateUrlOutput[]
     */
    public function getAlternateUrls(): ?array
    {
        return $this->alternateUrls;
    }

    /**
     * @param AlternateUrlOutput[]|null $alternateUrls
     */
    public function setAlternateUrls(?array $alternateUrls): void
    {
        $this->alternateUrls = $alternateUrls;
    }

    #[Groups([
        File::GROUP_LIST,
        File::GROUP_READ,
        Asset::GROUP_LIST,
        Asset::GROUP_READ,
        AssetRendition::GROUP_LIST,
        AssetRendition::GROUP_READ,
    ])]
    public function isAnalysisPending(): bool
    {
        return null === $this->accepted;
    }
}
