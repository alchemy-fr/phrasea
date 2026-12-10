<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Mapper\Input\BasketAssetInputMapper;
use App\Api\Model\Input\AddToBasketInput;
use App\Api\Model\Input\AssetToBasketInput;
use App\Consumer\Handler\Basket\BasketUpdate;
use App\Consumer\MessageDeduplication;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Repository\Basket\BasketRepository;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<AddToBasketInput, Basket>
 */
class AddToBasketProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BasketRepository $basketRepository,
        private readonly MessageBusInterface $bus,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    /**
     * @param AddToBasketInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Basket
    {
        $user = $this->getStrictUser();
        if (isset($uriVariables['id'])) {
            $basketId = (string) $uriVariables['id'];
            $basket = DoctrineUtil::findStrictByRepo($this->basketRepository, $basketId);
            $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $basket);
        } else {
            $basket = $this->basketRepository->findOneBy([
                'ownerId' => $user->getUserIdentifier(),
            ], [
                'createdAt' => 'ASC',
            ]);
        }

        if (null === $basket) {
            $basket = new Basket();
            $basket->setOwnerId($user->getId());
            $this->em->persist($basket);
            $position = 0;
        } else {
            $position = $this->basketRepository->getMaxPosition($basket->getId()) + 1;
        }

        $mapping = [];
        $ids = array_map(function (AssetToBasketInput $input) use (&$mapping): string {
            $mapping[$input->id] = $input;

            return $input->id;
        }, $data->assets);

        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);
        $assets = $assetRepository->findByIds($ids);
        $this->attributeFilterChecker->preloadForCurrentUser($assets);

        foreach ($assets as $asset) {
            $this->denyAccessUnlessGranted(AbstractVoter::READ, $asset);
            $basketItem = new BasketAsset();
            $basketItem->setBasket($basket);
            $basketItem->setOwnerId($user->getId());
            $basketItem->setAsset($asset);
            $basketItem->setPosition($position++);
            $input = $mapping[$asset->getId()] ?? null;
            if ($input instanceof AssetToBasketInput && null !== $input->clip) {
                BasketAssetInputMapper::applyClip($basketItem, $input->clip);
            }
            $this->em->persist($basketItem);
        }

        $this->em->flush();

        $this->bus->dispatch(MessageDeduplication::coalesce(new BasketUpdate($basket->getId()), 900));

        return $basket;
    }
}
