<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\AddToProfileInput;
use App\Entity\Profile\Profile;
use App\Entity\Profile\ProfileItem;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Repository\Profile\ProfileRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProcessorInterface<AddToProfileInput, Profile>
 */
class AddToProfileProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeDefinitionRepository $attributeDefinitionRepository,
        private readonly ProfileRepository $profileRepository,
    ) {
    }

    /**
     * @param AddToProfileInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Profile
    {
        $user = $this->getStrictUser();
        if (isset($uriVariables['id'])) {
            $profileId = (string) $uriVariables['id'];
            $profile = DoctrineUtil::findStrictByRepo($this->profileRepository, $profileId, throw404: true);
            $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $profile);
        } else {
            $profile = $this->profileRepository->findOneBy([
                'ownerId' => $user->getId(),
            ], [
                'createdAt' => 'ASC',
            ]);
        }

        if (null === $profile) {
            $profile = new Profile();
            $profile->setOwnerId($user->getId());
            $profile->setName(trim($data->name ?? '') ?: Profile::DEFAULT_NAME);
            $this->denyAccessUnlessGranted(AbstractVoter::CREATE, $profile);
            $this->em->persist($profile);
            $position = 0;
        } else {
            $position = $this->profileRepository->getMaxPosition($profile->getId()) + 1;
        }

        foreach ($data->items as $i) {
            $item = new ProfileItem();
            // Grid items default to hiding empty values (a "—" per empty field
            // would clutter the thumbnail); other sections keep the legacy default.
            $item->setDisplayEmpty(
                ProfileItem::SECTION_GRID === $i->section
                    ? ($i->displayEmpty ?? false)
                    : true
            );
            $item->setProfile($profile);
            $item->setSection($i->section);
            $item->setType($i->type);
            $item->setPosition($position++);

            switch ($i->type) {
                case ProfileItem::TYPE_ATTR_DEF:
                    $definition = $this->attributeDefinitionRepository->find((string) $i->definition);
                    if (null === $definition) {
                        throw new BadRequestHttpException(sprintf('Attribute definition "%s" not found', $i->definition));
                    }
                    $this->denyAccessUnlessGranted(AbstractVoter::READ, $definition);
                    $item->setDefinition($definition);
                    if ($this->profileRepository->hasDefinition($profile->getId(), $definition->getId(), $i->section)) {
                        continue 2;
                    }
                    break;
                case ProfileItem::TYPE_DIVIDER:
                case ProfileItem::TYPE_BUILT_IN:
                    $item->setKey($i->key);
                    break;
                case ProfileItem::TYPE_SPACER:
                    break;
                default:
                    throw new \InvalidArgumentException(sprintf('Unsupported type "%d"', $i->type));
            }

            if (ProfileItem::SECTION_GRID === $i->section) {
                $item->setPlacement($i->placement);
                $item->setVariant($i->variant);
                $item->setColor($i->color);
                $item->setSize($i->size);
                $item->setShowLabel($i->showLabel);
                $item->setShowIcon($i->showIcon);
            }
            if (ProfileItem::SECTION_FILTERS === $i->section) {
                $item->setWidget($i->widget);
                $item->setTrueLabel($i->trueLabel);
                $item->setFalseLabel($i->falseLabel);
                $item->setReversed($i->reversed);
                $item->setDefaultQuery($i->defaultQuery);
            }

            $this->em->persist($item);
        }

        $this->em->flush();

        return $profile;
    }
}
