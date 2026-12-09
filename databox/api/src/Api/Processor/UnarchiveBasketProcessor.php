<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Basket\Basket;
use App\Repository\Basket\BasketRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @implements ProcessorInterface<mixed, Basket>
 */
final readonly class UnarchiveBasketProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private BasketRepository $basketRepository,
    ) {
    }

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Basket
    {
        $basketId = (string) $uriVariables['id'];
        /** @var Basket $basket */
        $basket = DoctrineUtil::findStrictByRepo($this->basketRepository, $basketId);

        $basket->unarchive();

        $this->em->persist($basket);
        $this->em->flush();

        return $basket;
    }
}
