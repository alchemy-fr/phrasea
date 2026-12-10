<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use App\Security\Acl\FormSchemaAclObject;
use App\Security\Acl\TargetDataAclObject;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, mixed>
 */
class FormDataEditorVoter extends Voter
{
    final public const string EDIT_FORM_SCHEMA = 'EDIT_FORM_SCHEMA';
    final public const string EDIT_TARGET_DATA = 'EDIT_TARGET_DATA';

    public function __construct(private readonly Security $security)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [
            self::EDIT_FORM_SCHEMA,
            self::EDIT_TARGET_DATA,
        ], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof JwtUser) {
            return false;
        }

        return match ($attribute) {
            self::EDIT_FORM_SCHEMA => $this->security->isGranted(JwtUser::ROLE_ADMIN)
                || $this->security->isGranted(PermissionInterface::EDIT, new FormSchemaAclObject()),
            self::EDIT_TARGET_DATA => $this->security->isGranted(JwtUser::ROLE_ADMIN)
                || $this->security->isGranted(PermissionInterface::EDIT, new TargetDataAclObject()),
            default => false,
        };
    }
}
