<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use App\Api\Model\Output\UserOutput;
use App\Api\Processor\AssetExportProcessor;
use App\Automation\Export\ExportPathTemplate;
use App\Entity\Traits\OwnerIdTrait;
use App\Model\ExportStatusEnum;
use App\Model\UserData;
use App\Security\Voter\AbstractVoter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'asset-export',
    operations: [
        new Get(
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
        ),
        new Post(
            processor: AssetExportProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ, self::GROUP_ALL],
    ],
    denormalizationContext: [
        'groups' => [self::GROUP_WRITE, self::GROUP_ALL],
    ],
    security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
)]
#[ORM\Entity]
#[ORM\Index(name: 'asset_export_created_at', columns: ['created_at'])]
class AssetExport extends AbstractUuidEntity
{
    use OwnerIdTrait;
    use CreatedAtTrait;
    use UpdatedAtTrait;

    private const string GROUP_PREFIX = 'asset-export:';
    final public const string GROUP_READ = self::GROUP_PREFIX.'r';
    final public const string GROUP_WRITE = self::GROUP_PREFIX.'w';
    final public const string GROUP_ALL = self::GROUP_PREFIX.'a';

    #[Groups(self::GROUP_READ)]
    #[ORM\Column(type: Types::SMALLINT, nullable: false, enumType: ExportStatusEnum::class)]
    private ExportStatusEnum $status = ExportStatusEnum::Pending;

    #[ORM\Column(type: Types::STRING, length: 36)]
    #[Assert\Length(min: 1, max: 36)]
    protected ?string $ownerId = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private ?array $userData = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $path = null;

    /**
     * Asset IDs. Derived from the basket items when they are given.
     *
     * @var list<string>|null
     */
    #[Groups(self::GROUP_WRITE)]
    #[Assert\When(
        expression: 'null === this.getBasketAssets()',
        constraints: [
            new Assert\NotNull(),
            new Assert\Count(min: 1),
        ],
    )]
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private ?array $assets = null;

    /**
     * Basket item IDs, in place of the assets: their clip (or else the region of interest
     * of their asset) is applied to the exported files.
     *
     * @var list<string>|null
     */
    #[Groups(self::GROUP_WRITE)]
    #[Assert\Count(min: 1)]
    #[Assert\All([new Assert\Uuid()])]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $basketAssets = null;

    /**
     * @var list<string>|null
     */
    #[Groups(self::GROUP_WRITE)]
    #[Assert\NotNull]
    #[Assert\Count(min: 1)]
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private ?array $renditions = null;

    /**
     * Export the whole files: the regions of interest of the assets and the clips of the basket items are ignored.
     */
    #[Groups(self::GROUP_WRITE)]
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $ignoreRoi = false;

    /**
     * The path of the rendition files in the archive (see ExportPathTemplate), in place of the
     * one of the workspace of each asset.
     */
    #[Groups(self::GROUP_WRITE)]
    #[ORM\Column(type: Types::STRING, length: 1000, nullable: true)]
    private ?string $fileNameTemplate = null;

    #[Groups(self::GROUP_READ)]
    public ?string $downloadUrl = null;

    #[Groups([self::GROUP_READ])]
    public ?UserOutput $owner = null;

    public function getStatus(): ExportStatusEnum
    {
        return $this->status;
    }

    public function setStatus(ExportStatusEnum $status): void
    {
        $this->status = $status;
    }

    /**
     * @return list<string>|null
     */
    public function getAssets(): ?array
    {
        return $this->assets;
    }

    /**
     * @param list<string>|null $assets
     */
    public function setAssets(?array $assets): void
    {
        $this->assets = $assets;
    }

    /**
     * @return list<string>|null
     */
    public function getBasketAssets(): ?array
    {
        return $this->basketAssets;
    }

    /**
     * @param list<string>|null $basketAssets
     */
    public function setBasketAssets(?array $basketAssets): void
    {
        $this->basketAssets = $basketAssets;
    }

    /**
     * @return list<string>|null
     */
    public function getRenditions(): ?array
    {
        return $this->renditions;
    }

    /**
     * @param list<string>|null $renditions
     */
    public function setRenditions(?array $renditions): void
    {
        $this->renditions = $renditions;
    }

    public function isIgnoreRoi(): bool
    {
        return $this->ignoreRoi;
    }

    public function setIgnoreRoi(bool $ignoreRoi): void
    {
        $this->ignoreRoi = $ignoreRoi;
    }

    public function getFileNameTemplate(): ?string
    {
        return $this->fileNameTemplate;
    }

    public function setFileNameTemplate(?string $fileNameTemplate): void
    {
        $fileNameTemplate = null !== $fileNameTemplate ? trim($fileNameTemplate) : null;
        $this->fileNameTemplate = '' !== $fileNameTemplate ? $fileNameTemplate : null;
    }

    #[Assert\Callback]
    public function validateFileNameTemplate(ExecutionContextInterface $context): void
    {
        if (null === $this->fileNameTemplate) {
            return;
        }

        if (null !== $error = ExportPathTemplate::validateArchive($this->fileNameTemplate)) {
            $context->buildViolation($error)
                ->atPath('fileNameTemplate')
                ->addViolation();
        }
    }

    public function getUserData(): UserData
    {
        return UserData::fromArray($this->userData);
    }

    public function setUserData(UserData $userData): void
    {
        $this->userData = $userData->toArray();
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function setPath(?string $path): void
    {
        $this->path = $path;
    }
}
