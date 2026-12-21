<?php

declare(strict_types=1);

namespace App\Elasticsearch\Listener;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AclBundle\Security\PermissionManager;
use App\Entity\Basket\Basket;
use FOS\ElasticaBundle\Event\PostTransformEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class BasketPostTransformListener implements EventSubscriberInterface
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        private PermissionManager $permissionManager,
        private TranslatorInterface $translator,
        #[Autowire(param: 'kernel.enabled_locales')]
        private array $enabledLocales,
    ) {
    }

    public function hydrateDocument(PostTransformEvent $event): void
    {
        if (!($basket = $event->getObject()) instanceof Basket) {
            return;
        }

        $document = $event->getDocument();
        // An ACE given to all users (null) is indexed under the wildcard, which BasketSearch matches
        $toTerms = static fn (array $ids): array => array_values(array_unique(array_map(
            static fn (?string $id): string => $id ?? AccessControlEntryInterface::USER_WILDCARD,
            $ids,
        )));
        $document->set('users', $toTerms($this->permissionManager->getAllowedUsers($basket, PermissionInterface::VIEW)));
        $document->set('groups', $toTerms($this->permissionManager->getAllowedGroups($basket, PermissionInterface::VIEW)));
        $document->set('translatedNames', $basket->hasName() ? [] : array_values(array_unique(array_map(
            fn (string $locale): string => $this->translator->trans(Basket::DEFAULT_NAME_KEY, locale: $locale),
            $this->enabledLocales,
        ))));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PostTransformEvent::class => 'hydrateDocument',
        ];
    }
}
