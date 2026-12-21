<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use ApiPlatform\Metadata\Operation;
use App\Elasticsearch\Filter\SearchQuery;
use App\Entity\Basket\Basket;
use App\Security\Voter\AbstractVoter;
use Elastica\Query;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use FOS\ElasticaBundle\Paginator\FantaPaginatorAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class BasketSearch extends AbstractSearch
{
    /**
     * Most recently created baskets first.
     */
    final public const string ORDER_CREATED_AT = 'createdAt';

    final public const array ORDERS = [
        self::ORDER_CREATED_AT,
    ];

    public function __construct(
        #[Autowire(service: 'fos_elastica.finder.basket')]
        private readonly PaginatedFinderInterface $finder,
        private readonly QueryStringParser $queryStringParser,
    ) {
    }

    /**
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     *
     * @return Pagerfanta<Basket>
     */
    public function search(
        string $userId,
        array $groupIds,
        array $options = [],
        ?Operation $operation = null,
    ): Pagerfanta {
        $filterQueries = [
            $this->createBasketACLBoolQuery($userId, $groupIds),
        ];

        $isArchived = filter_var($options['archived'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;

        if (filter_var($options['includeArchived'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false) {
            $isArchived = null;
        }

        if (null !== $isArchived) {
            $filterQueries[] = new Query\Term(['isArchived' => $isArchived]);
        }

        $maxLimit = 30;

        $rootQuery = new Query\BoolQuery();
        foreach ($filterQueries as $query) {
            $rootQuery->addFilter($query);
        }

        $queryString = trim((string) ($options['query'] ?? ''));

        if (!empty($queryString)) {
            $searchQuery = new Query\BoolQuery();
            $parsed = $this->queryStringParser->parseQuery($queryString);

            if (!empty($parsed['should'])) {
                $searchQuery->setMinimumShouldMatch(1);
                $multiMatch = new Query\MultiMatch();
                $multiMatch->setFields(['name', 'translatedNames', 'description']);
                $multiMatch->setQuery($parsed['should']);
                $searchQuery->addShould($multiMatch);
            }
            foreach ($parsed['must'] as $must) {
                $multiMatch = new Query\MultiMatch();
                $multiMatch->setFields(['name', 'translatedNames', 'description']);
                $multiMatch->setQuery($must);
                $searchQuery->addMust($multiMatch);
            }

            $rootQuery->addMust($searchQuery);
        }

        $searchQuery = new SearchQuery($rootQuery);
        $this->applyParameters($searchQuery, Basket::class, $operation, $options);

        $query = new Query();
        $query->setTrackTotalHits();
        $query->setQuery($rootQuery);
        if ($searchQuery->hasSort()) {
            $query->setSort($searchQuery->getSort());
        } else {
            $this->applySort($query, $options);
        }

        $query->setHighlight([
            'pre_tags' => ['[hl]'],
            'post_tags' => ['[/hl]'],
            'fields' => [
                'name' => [
                    'fragment_size' => 255,
                    'number_of_fragments' => 1,
                ],
                // one fragment per matching locale, to pick the one of the displayed name
                'translatedNames' => [
                    'fragment_size' => 255,
                    'number_of_fragments' => 0,
                ],
                'description' => [
                    'fragment_size' => 255,
                    'number_of_fragments' => 1,
                ],
            ],
        ]);

        /** @var FantaPaginatorAdapter<Basket> $adapter */
        $adapter = $this->finder->findPaginated($query)->getAdapter();
        $result = new Pagerfanta(new FilteredPager(fn (Basket $basket): bool => $this->isGranted(AbstractVoter::READ, $basket), $adapter));
        self::applyPagination($result, $options, $maxLimit);
        $this->executeSearch($result->getCurrentPageResults(...));

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function applySort(Query $query, array $options): void
    {
        $order = trim((string) ($options['order'] ?? ''));
        if ('' === $order) {
            return;
        }

        if (!in_array($order, self::ORDERS, true)) {
            throw new BadRequestHttpException(sprintf('Invalid order "%s". Supported values are: "%s"', $order, implode('", "', self::ORDERS)));
        }

        $query->setSort([
            [
                'createdAt' => [
                    'order' => 'desc',
                    'missing' => '_last',
                ],
            ],
        ]);
    }

    /**
     * Admins included: they only list their own baskets and the ones shared with them,
     * even though AdminVoter still grants them any basket by its id.
     *
     * @param string[] $groupIds
     */
    private function createBasketACLBoolQuery(string $userId, array $groupIds): Query\BoolQuery
    {
        $aclBoolQuery = new Query\BoolQuery();

        $aclBoolQuery->addShould(new Query\Term(['ownerId' => $userId]));
        // An ACE given to all users is indexed under the wildcard: it applies to any authenticated user
        $aclBoolQuery->addShould(new Query\Terms('users', [$userId, AccessControlEntryInterface::USER_WILDCARD]));
        $aclBoolQuery->addShould(new Query\Terms('groups', [...$groupIds, AccessControlEntryInterface::USER_WILDCARD]));

        return $aclBoolQuery;
    }
}
