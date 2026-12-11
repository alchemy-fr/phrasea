<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * A value typed into an entity attribute definition whose list accepts new values.
 */
final class AddFreeEntityValueInput
{
    #[Assert\NotBlank]
    #[Assert\Uuid]
    public ?string $definitionId = null;

    /**
     * The entity under which the value is added (the level being browsed), null: the top level.
     */
    #[Assert\Uuid]
    public ?string $parentId = null;

    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    public ?string $value = null;
}
