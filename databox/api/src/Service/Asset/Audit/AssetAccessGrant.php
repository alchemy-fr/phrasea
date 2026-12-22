<?php

declare(strict_types=1);

namespace App\Service\Asset\Audit;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;

/**
 * The permissions of a user, a group or everybody on an asset, from one source.
 *
 * @internal
 */
final class AssetAccessGrant
{
    /**
     * @param int                        $userType    a type of AccessControlEntryInterface
     * @param string|null                $userId      null for everybody
     * @param string[]                   $permissions
     * @param Asset|Collection|Workspace $source      an asset is the audited one, or a story
     * @param bool                       $canDelegate holds the "edit permissions" extra permission, which
     *                                                only counts for an owner of the asset
     */
    public function __construct(
        public readonly int $userType,
        public readonly ?string $userId,
        public readonly string $reason,
        public readonly Asset|Collection|Workspace $source,
        public array $permissions,
        public bool $canDelegate = false,
    ) {
    }

    public function getKey(): string
    {
        return implode('|', [$this->getPrincipalKey(), $this->reason, $this->source::class, $this->source->getId()]);
    }

    public function getPrincipalKey(): string
    {
        return $this->userType.':'.($this->userId ?? AccessControlEntryInterface::USER_WILDCARD);
    }

    public function has(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }
}
