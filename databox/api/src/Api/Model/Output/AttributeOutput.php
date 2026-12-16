<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Api\Serializer\FlatOutputInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Share;
use App\Entity\Template\AssetDataTemplate;
use Symfony\Component\Serializer\Attribute\Groups;

class AttributeOutput extends AbstractUuidOutput implements FlatOutputInterface
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;

    /**
     * @var Asset
     */
    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ])]
    public $asset;

    /**
     * Target definition by IRI. Or use $name.
     *
     * @var AttributeDefinition|null
     */
    #[Groups([Asset::GROUP_LIST,
        Asset::GROUP_READ,
        Attribute::GROUP_LIST,
        Attribute::GROUP_READ,
        AssetDataTemplate::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public $definition;

    #[Groups([Asset::GROUP_LIST,
        Asset::GROUP_READ,
        Attribute::GROUP_LIST,
        Attribute::GROUP_READ,
        AssetDataTemplate::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public mixed $value = null;

    #[Groups([Asset::GROUP_LIST,
        Asset::GROUP_READ,
        Attribute::GROUP_LIST,
        Attribute::GROUP_READ,
        AssetDataTemplate::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public ?bool $invalid = null;

    #[Groups([Asset::GROUP_LIST, Asset::GROUP_READ, Attribute::GROUP_LIST, Attribute::GROUP_READ])]
    public ?string $highlight = null;

    /**
     * "human" or "machine".
     */
    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ, Asset::GROUP_READ])]
    public ?string $origin = null;

    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ])]
    public ?string $originVendor = null;

    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ])]
    public ?string $originUserId = null;

    /**
     * Could include vendor version, AI parameters, etc.
     */
    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ])]
    public ?string $originVendorContext = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ, Asset::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public ?array $assetAnnotations = null;

    /**
     * @var string|null
     */
    #[Groups([Asset::GROUP_LIST,
        Asset::GROUP_READ,
        Attribute::GROUP_LIST,
        Attribute::GROUP_READ,
        AssetDataTemplate::GROUP_READ, Share::GROUP_PUBLIC_READ])]
    public $locale;

    /**
     * @var int
     */
    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ, AssetDataTemplate::GROUP_READ])]
    public $position;

    /**
     * @var string
     */
    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ])]
    public $status;

    #[Groups([Attribute::GROUP_LIST, Attribute::GROUP_READ, Asset::GROUP_READ])]
    public ?float $confidence = null;
}
