<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Attribute\Type\KeywordAttributeType;
use Doctrine\ORM\EntityManagerInterface;

abstract class AbstractEntityBuiltInAttribute extends AbstractBuiltInAttribute
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[\Override]
    public function getType(): string
    {
        return KeywordAttributeType::NAME;
    }

    /**
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>|null>
     */
    #[\Override]
    public function normalizeBuckets(array $buckets): array
    {
        $entities = DoctrineUtil::getIndexFromIds(
            $this->em->getRepository($this->getEntityClass()),
            array_map(fn (array $bucket) => $bucket['key'], $buckets)
        );

        return array_map(function (array $bucket) use ($entities): ?array {
            $entity = $entities[$bucket['key']] ?? null;

            if (null === $entity) {
                return null;
            }

            $newKey = [
                'value' => $bucket['key'],
                'label' => $this->resolveLabel($entity),
            ];

            $item = $this->resolveItem($entity);
            if (null !== $item) {
                $newKey['item'] = $item;
            }

            $bucket['key'] = $newKey;

            return $bucket;
        }, $buckets);
    }

    #[\Override]
    protected function resolveKey(mixed $value): string
    {
        return $value->getId();
    }

    /**
     * @return class-string
     */
    abstract protected function getEntityClass(): string;
}
