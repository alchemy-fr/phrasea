<?php

declare(strict_types=1);

namespace App\Api\Model\Input\Attribute;

use App\Api\Model\Input\InputLimits;
use Symfony\Component\Validator\Constraints as Assert;

final class AttributeBatchReviewInput extends AttributeReviewInput
{
    /**
     * Every suggestion of this asset the user may review (only the ones of "ids" when given).
     */
    public ?string $assetId = null;

    /**
     * IDs of the suggestions.
     *
     * @var string[]|null
     */
    #[Assert\Count(max: InputLimits::MAX_IDS)]
    #[Assert\All([new Assert\Type('string')])]
    public ?array $ids = null;
}
