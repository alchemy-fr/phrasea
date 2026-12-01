<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use App\Api\EntityIriConverter;
use App\Api\Traits\CollectionProviderAwareTrait;
use App\Api\Traits\WorkspaceCollectionTrait;
use App\Elasticsearch\AttributeEntitySearch;
use App\Elasticsearch\AttributeValueSearch;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\IntegrationUser;
use App\Security\Voter\AttributeDefinitionVoter;
use App\Service\Image\ImageSetManager;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class AttributeEntityCollectionProvider extends AbstractCollectionProvider
{
    use CollectionProviderAwareTrait;
    use SecurityAwareTrait;
    use WorkspaceCollectionTrait;

    public function __construct(
        private readonly AttributeEntitySearch $search,
        private readonly EntityIriConverter $entityIriConverter,
        private readonly AttributeValueSearch $attributeValueSearch,
        private readonly AttributeDefinitionRepository $attributeDefinitionRepository,
        private readonly ImageSetManager $imageSetManager,
        private readonly AttributeEntityRepository $attributeEntityRepository,
    ) {
    }

    protected function provideCollection(Operation $operation, array $uriVariables = [], array $context = []): array|object
    {
        $usage = self::getParameterValue($operation, 'usage');
        $withUsage = null !== $usage && '' !== $usage && filter_var($usage, FILTER_VALIDATE_BOOL);
        if ($withUsage && $this->getUser() instanceof IntegrationUser) {
            // The counts would cover the assets of the integration owner, which the key holder may not see
            throw new BadRequestHttpException('"usage" is not available to an integration key');
        }

        $workspaces = $this->resolveAllowedWorkspaces($operation);
        if (empty($workspaces)) {
            return [];
        }

        // A search-as-you-type query goes to Elasticsearch, a plain listing to the ORM
        $queryString = self::getParameterValue($operation, 'query');
        if (\is_string($queryString) && '' !== trim($queryString)) {
            $result = new PagerFantaApiPlatformPaginator($this->search->search($workspaces, self::getParameterValues($operation), $operation));
        } else {
            $result = $this->collectionProvider->provide($operation, $uriVariables, $context);
        }

        $entities = [];
        foreach (is_iterable($result) ? $result : [] as $entity) {
            if ($entity instanceof AttributeEntity) {
                $entities[] = $entity;
            }
        }
        $this->imageSetManager->preload(array_map(fn (AttributeEntity $entity) => $entity->getImage(), $entities));
        $this->preloadHierarchy($entities);

        if ($withUsage) {
            $this->assignUsage(is_iterable($result) ? $result : []);
        }

        return $result;
    }

    /**
     * Loads the ancestors of the page at once (AttributeEntity::getPath() walks them) and counts the children.
     *
     * @param AttributeEntity[] $entities
     */
    private function preloadHierarchy(array $entities): void
    {
        if (empty($entities)) {
            return;
        }

        $ids = array_map(fn (AttributeEntity $e): string => $e->getId(), $entities);
        $ancestorIds = array_values(array_unique(array_merge(...array_values($this->attributeEntityRepository->getAncestorIds($ids)))));
        if (!empty($ancestorIds)) {
            $this->attributeEntityRepository->findBy(['id' => $ancestorIds]);
        }

        $childCounts = $this->attributeEntityRepository->countChildren($ids);
        foreach ($entities as $entity) {
            $entity->setChildCount($childCounts[$entity->getId()] ?? 0);
        }
    }

    /**
     * Counts, per entity of the page, the attribute values referencing it (in the definitions bound to its list
     * that the user may read), on the assets the user can read, minus those an asset policy hides from them.
     *
     * @param iterable<AttributeEntity> $entities
     */
    private function assignUsage(iterable $entities): void
    {
        $byList = [];
        foreach ($entities as $entity) {
            if ($entity instanceof AttributeEntity) {
                $byList[$entity->getListId()][] = $entity;
            }
        }

        $user = $this->getUser();
        $userId = $user?->getId();
        $groupIds = $user?->getGroups() ?? [];

        foreach ($byList as $listId => $listEntities) {
            $workspaceId = $listEntities[0]->getWorkspaceId();
            // Only the values the user may read count, as in GET /attributes?definition=
            $definitionIds = array_map(
                fn (AttributeDefinition $d): string => $d->getId(),
                array_filter(
                    $this->attributeDefinitionRepository->getWorkspaceDefinitionOfEntity($workspaceId, $listId),
                    fn (AttributeDefinition $d): bool => $this->isGranted(AttributeDefinitionVoter::VIEW_ATTRIBUTES, $d),
                ),
            );
            $usage = $this->attributeValueSearch->countUsage($userId, $groupIds, $definitionIds, array_map(fn (AttributeEntity $e): string => $e->getId(), $listEntities));
            foreach ($listEntities as $entity) {
                $entity->setUsage($usage[$entity->getId()] ?? ['attributes' => 0, 'humanAttributes' => 0]);
            }
        }
    }
}
