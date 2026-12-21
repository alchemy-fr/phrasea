<?php

declare(strict_types=1);

namespace App\Attribute\Version;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeDefinition;
use App\Security\Voter\AttributeDefinitionVoter;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The attribute definitions whose history the current user may see (as the values of an asset,
 * see AttributeCollectionProvider) and restore (as an attribute edition, see BatchAttributeManager).
 */
final class AttributeVersionAccess implements ResetInterface
{
    /**
     * @var array<string, bool>
     */
    private array $viewable = [];

    /**
     * @var array<string, bool>
     */
    private array $editable = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly AssetPolicyManager $assetPolicyManager,
    ) {
    }

    /**
     * @return string[]
     */
    public function getVisibleDefinitionIds(Asset $asset): array
    {
        $filtered = $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredAttributes();
        $ids = [];
        foreach ($this->em->getRepository(AttributeDefinition::class)->findBy(['workspace' => $asset->getWorkspaceId()]) as $definition) {
            if (!in_array($definition->getId(), $filtered, true) && $this->canView($definition)) {
                $ids[] = $definition->getId();
            }
        }

        return $ids;
    }

    public function canView(AttributeDefinition $definition): bool
    {
        return $this->viewable[$definition->getId()] ??= $this->security->isGranted(AttributeDefinitionVoter::VIEW_ATTRIBUTES, $definition);
    }

    /**
     * The rights are cached for the current user: they are forgotten between requests and messages.
     */
    public function reset(): void
    {
        $this->viewable = [];
        $this->editable = [];
    }

    public function canEdit(AttributeDefinition $definition): bool
    {
        return $this->editable[$definition->getId()] ??= $definition->isEditable()
            && ($definition->getPolicy()->isEditable() || $this->security->isGranted(PermissionInterface::EDIT, $definition->getPolicy()));
    }
}
