<?php

declare(strict_types=1);

namespace App\Api\Model\Input\Attribute;

use App\Attribute\AttributeSuggestionReviewer;
use Symfony\Component\Validator\Constraints as Assert;

class AttributeReviewInput
{
    /**
     * "accept": the suggestion becomes a value of the asset, "decline": it is kept aside, not to be suggested again.
     */
    #[Assert\NotBlank]
    #[Assert\Choice(choices: AttributeSuggestionReviewer::DECISIONS)]
    public ?string $decision = null;
}
