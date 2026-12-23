<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use Symfony\Component\Serializer\Attribute\Groups;

class AssetRenditionOutput extends AbstractUuidOutput
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;

    /**
     * @phpstan-var Asset|null
     */
    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    public $asset;

    /**
     * @phpstan-var RenditionDefinition|null
     */
    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    public $definition;

    /**
     * @phpstan-var File|null
     */
    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ, Asset::GROUP_LIST, Asset::GROUP_READ, Share::GROUP_READ, Share::GROUP_PUBLIC_READ, ResolveEntitiesOutput::GROUP_READ])]
    public $file;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public ?string $name = null;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public ?string $displayName = null;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    public ?bool $projection = null;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    public ?bool $dirty = null;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    public bool $locked = false;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ])]
    public bool $substituted = false;

    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public bool $ready = false;

    /**
     * The link to download the file with: it logs the download in the audit log, then
     * redirects to the file served as an attachment. Temporary, as the URL of the file, and
     * usable without access token. Null when the file is not served.
     */
    #[Groups([AssetRendition::GROUP_LIST, AssetRendition::GROUP_READ, Asset::GROUP_READ])]
    public ?string $downloadUrl = null;
}
