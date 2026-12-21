<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Api\Model\Output\BasketOutput;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\BasketVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsTaggedItem(index: BasketOutput::class)]
class BasketOutputMapper implements OutputMapperInterface
{
    use SecurityAwareTrait;
    use UserOutputTrait;
    use GroupsHelperTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function supports(object $data): bool
    {
        return $data instanceof Basket;
    }

    /**
     * @param Basket $data
     */
    public function map(object $data, array $context = []): object
    {
        $output = new BasketOutput();
        $output->setCreatedAt($data->getCreatedAt());
        $output->setUpdatedAt($data->getUpdatedAt());
        $output->setId($data->getId());
        $output->isArchived = $data->isArchived();

        $highlights = $data->getElasticHighlights();
        $name = $data->hasName() ? (string) $data->getName() : $this->translator->trans(Basket::DEFAULT_NAME_KEY);
        $output->setName($name);
        $output->description = $data->getDescription();
        $output->descriptionHighlight = $highlights['description'][0] ?? $data->getDescription();
        $output->setNameHighlight(self::getNameHighlight($highlights ?? [], $name));

        if ($this->hasGroup([
            Basket::GROUP_READ,
        ], $context)) {
            $output->owner = $this->transformUser($data->getOwnerId());
            $output->assetCount = (int) $this->em->getRepository(BasketAsset::class)
                ->createQueryBuilder('t')
                ->select('COUNT(t.id) as total')
                ->andWhere('t.basket = :b')
                ->setParameter('b', $data->getId())
                ->getQuery()
                ->getSingleScalarResult()
            ;
        }

        if ($this->hasGroup([Basket::GROUP_LIST, Basket::GROUP_READ], $context)) {
            $output->setCapabilities([
                'edit' => $this->isGranted(AbstractVoter::EDIT, $data),
                'share' => $this->isGranted(BasketVoter::SHARE, $data),
                'delete' => $this->isGranted(AbstractVoter::DELETE, $data),
                'editPermissions' => $this->isGranted(AbstractVoter::EDIT_PERMISSIONS, $data),
            ]);
        }

        return $output;
    }

    /**
     * An unnamed basket is indexed under its fallback name in every locale (one highlight
     * fragment per matching locale): the fragment of the displayed one is picked.
     *
     * @param array<array<mixed>> $highlights
     */
    private static function getNameHighlight(array $highlights, string $displayedName): string
    {
        if (isset($highlights['name'][0])) {
            return $highlights['name'][0];
        }

        foreach ($highlights['translatedNames'] ?? [] as $fragment) {
            if (str_replace(['[hl]', '[/hl]'], '', $fragment) === $displayedName) {
                return $fragment;
            }
        }

        return $displayedName;
    }
}
