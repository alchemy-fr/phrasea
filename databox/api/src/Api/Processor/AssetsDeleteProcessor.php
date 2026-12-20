<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\AssetsDeleteInput;
use App\Consumer\Handler\Asset\AssetsDelete;
use App\Entity\Core\Collection;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetDeletionScheduler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<AssetsDeleteInput, Response>
 */
class AssetsDeleteProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AssetRepository $assetRepository,
        private readonly MessageBusInterface $bus,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
        private readonly AssetDeletionScheduler $assetDeletionScheduler,
    ) {
    }

    /**
     * @param AssetsDeleteInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $collectionIds = $data->collections;
        $isUnlink = !empty($collectionIds);
        if ($isUnlink) {
            $collections = DoctrineUtil::iterateIds($this->em->getRepository(Collection::class), $collectionIds);
            foreach ($collections as $collection) {
                $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $collection);
            }

            foreach (array_chunk($data->ids, AssetDeletionScheduler::BATCH_SIZE) as $batch) {
                $this->bus->dispatch(new AssetsDelete($batch, $collectionIds));
            }
        } else {
            $assets = [...DoctrineUtil::iterateIds($this->assetRepository, $data->ids)];
            $this->attributeFilterChecker->preloadForCurrentUser($assets);
            foreach ($assets as $asset) {
                $this->denyAccessUnlessGranted(AbstractVoter::DELETE, $asset);
            }

            if ($data->hardDelete) {
                $this->assetDeletionScheduler->deletePermanently($data->ids);
            } else {
                $this->assetDeletionScheduler->trash($data->ids);
            }
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
