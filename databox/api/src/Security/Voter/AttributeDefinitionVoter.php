<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeDefinition;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

class AttributeDefinitionVoter extends AbstractVoter
{
    final public const string SCOPE_PREFIX = 'attribute-definition:';
    final public const string VIEW_ATTRIBUTES = 'VIEW_ATTRIBUTES';
    /**
     * Types a new value into an entity definition whose list accepts new values from attribute
     * fields: the value is added to the list, whoever may edit the attributes of the definition
     * and read the list.
     */
    final public const string ADD_FREE_ENTITY = 'ADD_FREE_ENTITY';

    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof AttributeDefinition;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, AttributeDefinition::class, true);
    }

    /**
     * @param AttributeDefinition $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $workspace = $subject->getWorkspace();

        if ($this->tokenHasScope($token, $attribute, self::SCOPE_PREFIX)) {
            return true;
        }

        return match ($attribute) {
            self::VIEW_ATTRIBUTES => $subject->getPolicy()->isPublic()
                || $this->hasAcl(PermissionInterface::VIEW, $subject->getPolicy(), $token),
            self::READ, self::CREATE, self::EDIT, self::DELETE => $this->security->isGranted(self::EDIT, $workspace),
            self::ADD_FREE_ENTITY => EntityAttributeType::NAME === $subject->getType()
                && $subject->isEditable()
                && null !== ($list = $subject->getEntityList())
                && $list->isAllowNewValues()
                && (
                    $subject->getPolicy()->isEditable()
                    || $this->hasAcl(PermissionInterface::EDIT, $subject->getPolicy(), $token)
                )
                && $this->security->isGranted(self::READ, $list),
            default => false,
        };
    }
}
