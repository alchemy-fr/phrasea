<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use Symfony\Component\Validator\Constraints as Assert;

class AddToProfileInput
{
    /**
     * @var ProfileItemInput[]
     */
    #[Assert\NotNull]
    #[Assert\Valid]
    public ?array $items = null;

    /**
     * Name of the profile when it is created (no profile owned yet), else ignored.
     */
    #[Assert\Length(max: 255)]
    public ?string $name = null;
}
