<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use App\Api\Model\Input\RecentSearchInput;
use App\Entity\SavedSearch\RecentSearch;
use App\Repository\SavedSearch\RecentSearchRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Records a search of the current user: the same search (see RecentSearch::hashData()) is moved to
 * the top of the history with its latest sort, and the history is pruned to its most recent entries.
 *
 * @implements ProcessorInterface<RecentSearchInput, RecentSearch>
 */
final class RecentSearchProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    final public const int MAX_PER_USER = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RecentSearchRepository $repository,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * @param RecentSearchInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RecentSearch
    {
        $user = $this->getStrictUser();
        $this->validator->validate($data);

        $searchData = [
            'query' => trim((string) $data->query),
            'conditions' => array_map(static function (array $condition): array {
                $normalized = [
                    'id' => (string) ($condition['id'] ?? ''),
                    'query' => $condition['query'],
                ];
                if (!empty($condition['inversed'])) {
                    $normalized['inversed'] = true;
                }
                if (!empty($condition['disabled'])) {
                    $normalized['disabled'] = true;
                }

                return $normalized;
            }, array_values($data->conditions)),
            'sortBy' => array_values($data->sortBy),
        ];

        $recentSearch = $this->repository->findByHash($user->getId(), RecentSearch::hashData($searchData));
        if (null === $recentSearch) {
            $recentSearch = new RecentSearch();
            $recentSearch->setOwnerId($user->getId());
        }
        $recentSearch->setData($searchData);
        $recentSearch->setUsedAt(new \DateTimeImmutable());
        $this->em->persist($recentSearch);

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // The same search recorded concurrently
            throw new ConflictHttpException('This search is being recorded.', $e);
        }

        $this->repository->prune($user->getId(), self::MAX_PER_USER);

        return $recentSearch;
    }
}
