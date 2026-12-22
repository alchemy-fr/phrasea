<?php

declare(strict_types=1);

namespace App\Api\Model\Output\Audit;

use App\Entity\Core\AssetStatusEnum;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What else is required to read the asset, besides its privacy or a grant.
 */
final class AssetAccessConditionsOutput
{
    /**
     * Otherwise, the workspace must be readable too.
     */
    #[Groups(['_'])]
    public bool $workspacePublic = false;

    /**
     * The signed-in users must accept the terms of the workspace.
     */
    #[Groups(['_'])]
    public bool $termsRequired = false;

    /**
     * Attribute filter rules of the workspace may hide the asset from some users.
     */
    #[Groups(['_'])]
    public bool $attributeFilterRules = false;

    /**
     * In the trash: only for the users allowed to delete it.
     */
    #[Groups(['_'])]
    public bool $deleted = false;

    /**
     * Unless it is accepted: only for the users allowed to manage the quarantine.
     */
    #[Groups(['_'])]
    public ?AssetStatusEnum $status = null;
}
