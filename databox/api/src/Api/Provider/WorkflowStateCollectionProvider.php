<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Metadata\Operation;
use App\Api\Traits\CollectionProviderAwareTrait;
use App\Entity\Core\Asset;
use App\Entity\Workflow\WorkflowState;
use App\Repository\Core\AttributeRepository;
use App\Service\Workflow\WorkflowProgressResolver;

/**
 * The workflows of WorkflowStateExtension, with what the page needs loaded at once:
 * the assets and their attributes (for their name), and the progress of the running workflows.
 */
final class WorkflowStateCollectionProvider extends AbstractCollectionProvider
{
    use CollectionProviderAwareTrait;

    public function __construct(
        private readonly AttributeRepository $attributeRepository,
        private readonly WorkflowProgressResolver $progressResolver,
    ) {
    }

    protected function provideCollection(Operation $operation, array $uriVariables = [], array $context = []): array|object
    {
        $result = $this->collectionProvider->provide($operation, $uriVariables, $context);

        $workflows = [];
        foreach (is_iterable($result) ? $result : [] as $workflow) {
            if ($workflow instanceof WorkflowState) {
                $workflows[] = $workflow;
            }
        }
        if (empty($workflows)) {
            return $result;
        }

        $this->preloadAssets($workflows);

        $progress = $this->progressResolver->resolve($workflows);
        foreach ($workflows as $workflow) {
            $workflow->setProgress($progress[$workflow->getId()] ?? null);
        }

        return $result;
    }

    /**
     * Loads the assets by their known IDs (the workflows hold uninitialized references),
     * with what their name is resolved from.
     *
     * @param WorkflowState[] $workflows
     */
    private function preloadAssets(array $workflows): void
    {
        $assetIds = [];
        foreach ($workflows as $workflow) {
            if (null !== $asset = $workflow->getAsset()) {
                $assetIds[$asset->getId()] = true;
            }
        }
        if (empty($assetIds)) {
            return;
        }
        $assetIds = array_keys($assetIds);

        $this->em->createQueryBuilder()
            ->select('a', 's', 'w')
            ->from(Asset::class, 'a')
            ->leftJoin('a.source', 's')
            ->innerJoin('a.workspace', 'w')
            ->andWhere('a.id IN (:ids)')
            ->setParameter('ids', $assetIds)
            ->getQuery()
            ->getResult();

        $this->attributeRepository->prefetchAssetAttributes($assetIds, withEmbeddings: false);
    }
}
