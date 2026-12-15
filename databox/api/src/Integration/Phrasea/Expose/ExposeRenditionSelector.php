<?php

declare(strict_types=1);

namespace App\Integration\Phrasea\Expose;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\RenditionDefinition;
use App\Security\Voter\RenditionDefinitionVoter;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Service\Storage\RenditionManager;

/**
 * The renditions of an asset published to Expose as sub-definitions, for the current user (the
 * user of the basket synchronization, the owner of the automation): it must run in their
 * security context.
 *
 * - "preview" and "thumbnail": the first rendition with a file among the ones used so, by decreasing
 *   priority, of a public policy, or of a private one the user may share (RenditionDefinitionVoter::SHARE)
 *   and that the asset policies do not hide;
 * - the additional definitions, named after them: the ones the user may share, with a file, not hidden
 *   by the asset policies.
 */
final class ExposeRenditionSelector
{
    use SecurityAwareTrait;

    /**
     * The sub-definitions filled from the renditions used as such.
     */
    public const array SLOTS = [
        'preview',
        'thumbnail',
    ];

    /**
     * The sub-definition names Expose gives a meaning to: never taken by an additional rendition.
     */
    private const array RESERVED_NAMES = [
        'preview',
        'thumbnail',
        'poster',
    ];

    /**
     * The length of SubDefinition.name in Expose.
     */
    private const int NAME_MAX_LENGTH = 30;

    public function __construct(
        private readonly RenditionManager $renditionManager,
        private readonly AssetPolicyManager $assetPolicyManager,
    ) {
    }

    /**
     * @param string[] $definitionIds the additional rendition definitions, in their publishing order
     *
     * @return array<string, AssetRendition> by sub-definition name
     */
    public function select(Asset $asset, array $definitionIds = []): array
    {
        $hidden = null;
        $isHidden = function (RenditionDefinition $definition) use ($asset, &$hidden): bool {
            $hidden ??= $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredRenditions();

            return in_array($definition->getId(), $hidden, true);
        };
        $isShareable = fn (RenditionDefinition $definition): bool => $this->isGranted(RenditionDefinitionVoter::SHARE, $definition)
            && !$isHidden($definition);

        $selected = [];
        foreach (self::SLOTS as $slot) {
            foreach ($this->renditionManager->getAssetRenditionsUsedAs($slot, $asset->getId(), publicOnly: false) as $rendition) {
                $definition = $rendition->getDefinition();
                if (null === $definition || null === $rendition->getFile()) {
                    continue;
                }
                if (true === $definition->getPolicy()?->isPublic() || $isShareable($definition)) {
                    $selected[$slot] = $rendition;
                    break;
                }
            }
        }

        foreach ($definitionIds as $definitionId) {
            $rendition = $this->renditionManager->getAssetRenditionByName($asset->getId(), $definitionId);
            $definition = $rendition?->getDefinition();
            if (null === $definition || null === $rendition->getFile()) {
                continue;
            }
            $name = mb_substr($definition->getName(), 0, self::NAME_MAX_LENGTH);
            if (in_array($name, self::RESERVED_NAMES, true) || isset($selected[$name])) {
                continue;
            }
            if (!$isShareable($definition)) {
                continue;
            }

            $selected[$name] = $rendition;
        }

        return $selected;
    }
}
