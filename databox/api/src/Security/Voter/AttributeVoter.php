<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Entity\Core\Attribute;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

class AttributeVoter extends AbstractVoter
{
    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof Attribute;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Attribute::class, true);
    }

    /**
     * @param Attribute $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $attributeDefinition = $subject->getDefinition();

        // A suggestion is only shown to the users who may accept or decline it
        if (self::READ === $attribute && Attribute::STATUS_VALID !== $subject->getStatus()) {
            $attribute = self::EDIT;
        }

        return match ($attribute) {
            self::READ => $this->security->isGranted(self::READ, $subject->getAsset())
                && (
                    $attributeDefinition->getPolicy()->isPublic()
                    || $this->hasAcl(PermissionInterface::VIEW, $attributeDefinition->getPolicy(), $token)
                ),
            self::CREATE, self::EDIT, self::DELETE => $attributeDefinition->isEditable()
                && $this->security->isGranted(AssetVoter::EDIT_ATTRIBUTES, $subject->getAsset())
                && (
                    $attributeDefinition->getPolicy()->isEditable()
                    || $this->hasAcl(PermissionInterface::EDIT, $attributeDefinition->getPolicy(), $token)
                ),
            default => false,
        };
    }
}
