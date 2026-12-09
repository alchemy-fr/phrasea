<?php

declare(strict_types=1);

namespace App\Serializer\Normalizer;

use App\Entity\PublicationProfile;
use App\Security\Voter\PublicationProfileVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @extends AbstractRouterNormalizer<PublicationProfile>
 */
class PublicationProfileNormalizer extends AbstractRouterNormalizer
{
    public function __construct(private readonly Security $security)
    {
    }

    public function normalize(object $object, array &$context = []): void
    {
        if (in_array(PublicationProfile::GROUP_READ, $context['groups'] ?? [])) {
            if ($this->security->isGranted(PublicationProfileVoter::EDIT, $object)) {
                $context['groups'][] = PublicationProfile::GROUP_ADMIN_READ;
            }
        }

        $object->setCapabilities([
            'edit' => $this->security->isGranted(PublicationProfileVoter::EDIT, $object),
            'delete' => $this->security->isGranted(PublicationProfileVoter::DELETE, $object),
        ]);
    }

    public function support(mixed $object): bool
    {
        return $object instanceof PublicationProfile;
    }
}
