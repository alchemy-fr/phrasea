<?php

declare(strict_types=1);

namespace App\Api\Processor\Sort;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\UuidUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\InputLimits;
use App\Entity\Core\Workspace;
use App\Model\AuditLogActionEnum;
use App\Security\Voter\AbstractVoter;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Persists the order of the items given as a JSON list of IDs (request body).
 *
 * @implements ProcessorInterface<mixed, null>
 */
abstract class AbstractSortProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    private AuditLogManager $auditLogManager;

    public function __construct(
        protected readonly EntityManagerInterface $em,
    ) {
    }

    #[Required]
    public function setAuditLogManager(AuditLogManager $auditLogManager): void
    {
        $this->auditLogManager = $auditLogManager;
    }

    /**
     * @return class-string
     */
    abstract protected function getClass(): string;

    abstract protected function getPositionField(): string;

    protected function isReversed(): bool
    {
        return false;
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $ids = json_decode($context['request']->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (empty($ids)) {
            return null;
        }
        if (!is_array($ids) || !array_is_list($ids) || array_any($ids, fn ($id): bool => !is_string($id))) {
            throw new BadRequestHttpException('The request body should be a list of IDs');
        }
        if (count($ids) > InputLimits::MAX_IDS) {
            throw new BadRequestHttpException(sprintf('Too many IDs (%d > %d)', count($ids), InputLimits::MAX_IDS));
        }
        foreach ($ids as $id) {
            UuidUtil::assertValid($id, 'id');
        }

        if ($this->isReversed()) {
            $ids = array_reverse($ids);
        }

        $class = $this->getClass();
        $firstItem = $this->em->find($class, $ids[0]);
        if (null === $firstItem) {
            throw new NotFoundHttpException(sprintf('%s %s not found', $class, $ids[0]));
        }

        $this->em->wrapInTransaction(function () use ($class, $ids, $firstItem): void {
            $i = 0;

            $queryBuilder = $this->em->createQueryBuilder()
                ->update($class, 't')
                ->set('t.'.$this->getPositionField(), ':p')
                ->andWhere('t.id = :id');
            $params = $this->buildQuery($queryBuilder, $firstItem);

            $query = $queryBuilder->getQuery();

            foreach ($ids as $id) {
                $query
                    ->setParameter('id', $id)
                    ->setParameter('p', $i++);

                foreach ($params as $key => $value) {
                    $query->setParameter($key, $value);
                }

                $query->execute();
            }

            // A DQL update triggers no Doctrine listener
            $this->auditLogManager->log(AuditLogActionEnum::ObjectUpdated, $this->getSortedParent($firstItem), [
                'sort' => [
                    'type' => AuditLogManager::getObjectTypeKey($class),
                    'ids' => $ids,
                ],
            ]);
            $this->em->flush();
        });

        return null;
    }

    /**
     * The object whose items are sorted, logged as updated.
     */
    protected function getSortedParent(object $firstItem): object
    {
        return $firstItem->getWorkspace();
    }

    /**
     * Restricts the update to the scope of the first item, which must be editable.
     *
     * @return array<string, mixed> the query parameters
     */
    protected function buildQuery(QueryBuilder $queryBuilder, object $firstItem): array
    {
        if (!method_exists($firstItem, 'getWorkspace')) {
            throw new \RuntimeException(sprintf('Class %s must implement getWorkspace method to be sortable', $firstItem::class));
        }

        /** @var Workspace $workspace */
        $workspace = $firstItem->getWorkspace();
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $workspace);

        $queryBuilder->andWhere('t.workspace = :ws');

        return [
            'ws' => $workspace->getId(),
        ];
    }
}
