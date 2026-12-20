<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\EntityListAudit;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The last audit of the list by the current user (see AuditEntityListTask), 204 without one. The terms
 * deleted (or merged into another one) since are flagged "removed".
 *
 * @implements ProviderInterface<Response>
 */
final class EntityListAuditProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    private const int IDS_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $list = DoctrineUtil::findStrict($this->em, EntityList::class, (string) $uriVariables['id'], throw404: true);
        $this->denyAccessUnlessGranted(EntityListVoter::EDIT_VALUES, $list);
        $user = $this->getStrictUser();

        $audit = $this->em->getRepository(EntityListAudit::class)->findOneBy(['list' => $list->getId(), 'ownerId' => $user->getId()]);
        if (null === $audit) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        $report = $audit->getReport();
        $terms = is_array($report['terms'] ?? null) ? $report['terms'] : [];
        $existing = $this->findExistingIds($list->getId(), array_column($terms, 'id'));
        foreach ($terms as $i => $term) {
            $terms[$i]['removed'] = !isset($existing[$term['id'] ?? '']);
        }
        $report['terms'] = $terms;

        return new JsonResponse([
            'id' => $audit->getId(),
            'listId' => $list->getId(),
            'generatedAt' => $audit->getGeneratedAt()?->format(\DateTimeInterface::ATOM),
        ] + $report);
    }

    /**
     * @param string[] $ids
     *
     * @return array<string, true>
     */
    private function findExistingIds(string $listId, array $ids): array
    {
        $existing = [];
        foreach (array_chunk(array_values(array_filter($ids, 'is_string')), self::IDS_CHUNK_SIZE) as $chunk) {
            $rows = $this->em->createQueryBuilder()
                ->select('e.id')
                ->from(AttributeEntity::class, 'e')
                ->andWhere('e.list = :list')
                ->andWhere('e.id IN (:ids)')
                ->setParameter('list', $listId)
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getScalarResult();
            foreach ($rows as $row) {
                $existing[(string) $row['id']] = true;
            }
        }

        return $existing;
    }
}
