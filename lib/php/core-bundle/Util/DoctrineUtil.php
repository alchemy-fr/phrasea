<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Util;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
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

    /**
     * Loads an entity referenced by a field of the request body: a malformed or
     * unknown ID is a bad request (400), 404 being kept for the resource of the URI.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public static function findReference(
        EntityManagerInterface $entityManager,
        string $class,
        mixed $id,
        string $name,
    ): object {
        $id = UuidUtil::assertValid($id, $name);

        return $entityManager->find($class, $id)
            ?? throw new BadRequestHttpException(sprintf('%s "%s" not found', $name, $id));
    }

    /**
     * Loads in one query every entity referenced by a list of IDs of the request
     * body, in the order of the IDs, without duplicates: a malformed or unknown ID
     * is a bad request (400).
     *
     * @template T of AbstractUuidEntity
     *
     * @param EntityRepository<T> $repo
     * @param array<mixed>        $ids
     *
     * @return list<T>
     */
    public static function findReferences(EntityRepository $repo, array $ids, string $name): array
    {
        $ids = array_values(array_unique(array_map(
            static fn (mixed $id): string => UuidUtil::assertValid($id, $name),
            $ids,
        )));
        if ([] === $ids) {
            return [];
        }

        $index = [];
        /** @var T $object */
        foreach ($repo->createQueryBuilder('o')
            ->select('o')
            ->where('o.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult() as $object) {
            $index[$object->getId()] = $object;
        }

        $missing = array_diff($ids, array_keys($index));
        if ([] !== $missing) {
            throw new BadRequestHttpException(sprintf('%s not found: %s', $name, implode(', ', $missing)));
        }

        return array_map(static fn (string $id): AbstractUuidEntity => $index[$id], $ids);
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
        $ids = array_values(array_filter($ids, fn ($v) => !empty($v)));
        if ([] === $ids) {
            return [];
        }

        return $repo->findBy([
            'id' => $ids,
        ]);
    }
}
