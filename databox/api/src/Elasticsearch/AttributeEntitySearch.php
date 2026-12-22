<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use ApiPlatform\Metadata\Operation;
use App\Elasticsearch\Filter\SearchQuery;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\AttributeEntityVisibility;
use App\Security\AttributeEntityVisibilityResolver;
use App\Security\Voter\AbstractVoter;
use Elastica\Query;
use Elastica\Result;
use FOS\ElasticaBundle\Elastica\Index;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use FOS\ElasticaBundle\Paginator\FantaPaginatorAdapter;
use Pagerfanta\Adapter\AdapterInterface;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class AttributeEntitySearch extends AbstractSearch
{
    public function __construct(
        #[Autowire(service: 'fos_elastica.finder.attribute_entity')]
        private readonly PaginatedFinderInterface $finder,
        #[Autowire(service: 'fos_elastica.index.attribute_entity')]
        private readonly Index $index,
        private readonly AttributeEntityRepository $repository,
        private readonly AttributeEntityVisibilityResolver $visibilityResolver,
    ) {
    }

    /**
     * @param string[]             $workspaceIds
     * @param array<string, mixed> $options
     *
     * @return Pagerfanta<AttributeEntity>
     */
    public function search(
        array $workspaceIds,
        array $options = [],
        ?Operation $operation = null,
    ): Pagerfanta {
        $maxLimit = 50;
        $filterQuery = new Query\BoolQuery();
        $filterQuery->addFilter(new Query\Terms('workspaceId', $workspaceIds));
        $filterQuery->addFilter(self::createVisibilityQuery($this->visibilityResolver->resolve($operation)));

        // query (SuggestQueryFilter), list/workspace/depth (ExactSearchFilter), value (PartialSearchFilter), order[value] (SortFilter),
        // parent/branch/placeholder/definition (App\Api\Filter\Hierarchy)
        $searchQuery = new SearchQuery($filterQuery);
        $this->applyParameters($searchQuery, AttributeEntity::class, $operation, $options);

        $query = new Query();
        $query->setTrackTotalHits();
        $query->setQuery($filterQuery);
        $query->setSort($searchQuery->hasSort() ? $searchQuery->getSort() : [
            '_score' => 'DESC',
            'value.raw' => 'ASC',
        ]);
        $query->setHighlight([
            'pre_tags' => ['[hl]'],
            'post_tags' => ['[/hl]'],
            'fields' => [
                'value' => [
                    'fragment_size' => 255,
                    'number_of_fragments' => 1,
                ],
            ],
        ]);

        if (null !== ($options['order[hierarchy]'] ?? null)) {
            $adapter = $this->createHierarchyOrderAdapter($filterQuery);
        } else {
            /** @var FantaPaginatorAdapter<AttributeEntity> $adapter */
            $adapter = $this->finder->findPaginated($query)->getAdapter();
        }
        $result = new Pagerfanta(new FilteredPager(fn (AttributeEntity $entity): bool => $this->isGranted(AbstractVoter::READ, $entity), $adapter));
        self::applyPagination($result, $options, $maxLimit);
        $this->executeSearch($result->getCurrentPageResults(...));

        return $result;
    }

    /**
     * The IDs of the approved entities of the lists whose value or one of its translations matches the
     * text, the last word being a prefix, up to the result window.
     *
     * No right applies: the caller answers for the lists.
     *
     * @param string[] $listIds
     *
     * @return list<string>
     */
    public function findIdsByLabel(array $listIds, string $text): array
    {
        if ([] === $listIds) {
            return [];
        }

        // The "text" analyzer of the main fields ignores the accents, the one of the sub-fields does not
        $fields = [];
        foreach (['value', 'translatedValues'] as $field) {
            array_push($fields, $field, $field.'.suggest', $field.'.suggest._2gram', $field.'.suggest._3gram');
        }
        $match = new Query\MultiMatch();
        $match->setQuery($text);
        $match->setType(Query\MultiMatch::TYPE_BOOL_PREFIX);
        $match->setOperator(Query\MultiMatch::OPERATOR_AND);
        $match->setFields($fields);

        $filterQuery = new Query\BoolQuery();
        $filterQuery->addFilter(new Query\Terms('listId', $listIds));
        $filterQuery->addFilter(new Query\Term(['placeholder' => false]));
        $filterQuery->addFilter(new Query\Term(['status' => (string) AttributeEntity::STATUS_APPROVED]));
        $filterQuery->addMust($match);

        $query = new Query($filterQuery);
        $query->setSource(false);
        $query->setSize(self::MAX_RESULT_WINDOW);

        return array_values(array_map(
            static fn (Result $result): string => (string) $result->getId(),
            $this->index->search($query)->getResults(),
        ));
    }

    /**
     * The matches in the order of the hierarchy (each entity before its children, the siblings in their order), up to
     * the result window: all their IDs are fetched to be sorted in SQL, each page then loads its entities.
     *
     * @return AdapterInterface<AttributeEntity>
     */
    private function createHierarchyOrderAdapter(Query\BoolQuery $filterQuery): AdapterInterface
    {
        $query = new Query($filterQuery);
        $query->setSource(false);
        $query->setSize(self::MAX_RESULT_WINDOW);
        $ids = $this->executeSearch(fn (): array => array_map(
            fn (Result $result): string => (string) $result->getId(),
            $this->index->search($query)->getResults(),
        ));
        $ids = $this->repository->sortInHierarchyOrder($ids);

        return new CallbackAdapter(
            fn (): int => \count($ids),
            fn (int $offset, int $length): array => $this->loadInOrder(\array_slice($ids, $offset, $length)),
        );
    }

    /**
     * @param string[] $ids
     *
     * @return AttributeEntity[]
     */
    private function loadInOrder(array $ids): array
    {
        $entities = [];
        foreach ($this->repository->findBy(['id' => $ids]) as $entity) {
            $entities[$entity->getId()] = $entity;
        }

        return array_values(array_filter(array_map(fn (string $id): ?AttributeEntity => $entities[$id] ?? null, $ids)));
    }

    /**
     * The Elasticsearch twin of the visibility rule applied by AttributeEntityExtension on the ORM listing.
     */
    private static function createVisibilityQuery(AttributeEntityVisibility $visibility): Query\AbstractQuery
    {
        if (null !== $visibility->listIds) {
            return new Query\Terms('listId', $visibility->listIds);
        }

        $visible = new Query\BoolQuery();
        $visible->setMinimumShouldMatch(1);
        $visible->addShould(new Query\Term(['status' => (string) AttributeEntity::STATUS_APPROVED]));
        if (null !== $visibility->userId) {
            $visible->addShould(new Query\Term(['creatorId' => $visibility->userId]));
        }
        if (!empty($visibility->pendingWorkspaceIds)) {
            $visible->addShould((new Query\BoolQuery())
                ->addFilter(new Query\Term(['status' => (string) AttributeEntity::STATUS_PENDING]))
                ->addFilter(new Query\Terms('workspaceId', $visibility->pendingWorkspaceIds)));
        }

        return $visible;
    }
}
