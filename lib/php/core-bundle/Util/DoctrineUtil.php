<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Util;

use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class DoctrineUtil
{
    public static function disableLogger(EntityManagerInterface $entityManager): \Closure
    {
        $conf = $entityManager->getConnection()->getConfiguration();
        $previousMiddlewares = $conf->getMiddlewares();
        $conf->setMiddlewares(array_filter(
            $conf->getMiddlewares(),
            fn ($mid) => !$mid instanceof LoggingMiddleware
        ));

        return function () use ($entityManager, $previousMiddlewares): void {
            $entityManager->getConnection()->getConfiguration()->setMiddlewares($previousMiddlewares);
        };
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public static function findStrict(
        EntityManagerInterface $entityManager,
        string $class,
        string $id,
        bool $throw404 = false,
    ): object {
        $object = $entityManager->find($class, $id);

        return $object ?? self::throwNotFound($class, $id, $throw404);
    }

    /**
     * @template T
     *
     * @param EntityRepository<T> $repo
     *
     * @return T
     */
    public static function findStrictByRepo(EntityRepository $repo, string $id, bool $throw404 = false): object
    {
        $object = $repo->find($id);

        return $object ?? self::throwNotFound($repo->getClassName(), $id, $throw404);
    }

    private static function throwNotFound(string $class, string $id, bool $throw404): never
    {
        $error = sprintf('%s %s not found', $class, $id);
        if ($throw404) {
            throw new NotFoundHttpException($error);
        }

        throw new \InvalidArgumentException($error);
    }

    public static function iterateIds(EntityRepository $repo, array $ids): iterable
    {
        // An empty or non-scalar id reaches Postgres as an invalid uuid literal
        // and aborts the whole batch, so drop those before querying.
        $ids = array_values(array_filter($ids, static fn ($v): bool => \is_scalar($v) && '' !== (string) $v));

        if (empty($ids)) {
            return [];
        }

        return $repo->createQueryBuilder('o')
            ->select('o')
            ->where('o.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->toIterable();
    }

    /**
     * @template T
     *
     * @param EntityRepository<T> $repo
     *
     * @return array<string, T>
     */
    public static function getIndexFromIds(
        EntityRepository $repo,
        array $ids,
    ): array {
        $results = self::getFromIds($repo, $ids);

        $index = [];
        foreach ($results as $entity) {
            $index[$entity->getId()] = $entity;
        }

        return $index;
    }

    /**
     * @template T
     *
     * @param EntityRepository<T> $repo
     *
     * @return T[]
     */
    public static function getFromIds(
        EntityRepository $repo,
        array $ids,
    ): array {
        return $repo->findBy([
            'id' => array_filter($ids, fn ($v) => !empty($v)),
        ]);
    }
}
