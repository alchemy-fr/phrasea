<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use App\Entity\Automation\SavedSearchAutomation;
use App\Entity\SavedSearch\SavedSearch;
use App\Repository\Automation\SavedSearchAutomationRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The automations of a saved search act as its owner, on the results of its criteria. They are
 * disabled, for the owner to enable them again knowingly:
 * - when the owner changes, so that nobody inherits automations acting with their rights;
 * - when another user changes the criteria, who would otherwise choose what the rights of the
 *   owner apply to.
 */
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdate', entity: SavedSearch::class)]
final readonly class SavedSearchAutomationGuardListener
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function preUpdate(SavedSearch $savedSearch, PreUpdateEventArgs $args): void
    {
        if (!$args->hasChangedField('ownerId') && !$this->areCriteriaChangedByAnotherUser($savedSearch, $args)) {
            return;
        }

        /** @var SavedSearchAutomationRepository $repository */
        $repository = $args->getObjectManager()->getRepository(SavedSearchAutomation::class);
        $repository->disableBySavedSearch($savedSearch->getId());
    }

    private function areCriteriaChangedByAnotherUser(SavedSearch $savedSearch, PreUpdateEventArgs $args): bool
    {
        if (!$args->hasChangedField('data')
            || self::normalize($args->getOldValue('data')) === self::normalize($args->getNewValue('data'))
        ) {
            return false;
        }

        // Without a user (a command, a fixture), nobody chooses the criteria for the owner
        $user = $this->security->getUser();

        return null !== $user && $user->getUserIdentifier() !== $savedSearch->getOwnerId();
    }

    /**
     * The same criteria whatever the order of their keys.
     */
    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::normalize(...), $value);
    }
}
