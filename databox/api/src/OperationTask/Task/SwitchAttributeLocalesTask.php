<?php

namespace App\OperationTask\Task;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Attribute\AttributeInterface;
use App\Entity\Core\Attribute;
use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Repository\Core\AttributeDefinitionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

#[AsTaggedItem(index: self::NAME)]
final readonly class SwitchAttributeLocalesTask implements OperationTaskInterface
{
    public const string NAME = 'switch_attribute_locales';

    public function __construct(
        private EntityManagerInterface $em,
        private AttributeDefinitionRepository $attributeDefinitionRepository,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): void
    {
        if (empty($payload['definitionId'] ?? null)) {
            throw new BadRequestHttpException('definitionId is required');
        }
        if (empty($payload['fromLocale'] ?? null)) {
            throw new BadRequestHttpException('fromLocale is required');
        }
        if (empty($payload['toLocale'] ?? null)) {
            throw new BadRequestHttpException('toLocale is required');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, RunContext $context): void
    {
        $definition = DoctrineUtil::findStrictByRepo(
            $this->attributeDefinitionRepository,
            $payload['definitionId'] ?? null,
        );

        $fromLocale = $payload['fromLocale'];
        $toLocale = $payload['toLocale'];

        $queryBuilder = $this->em->createQueryBuilder()
            ->update(Attribute::class, 'a')
            ->set('a.locale', ':toLocale')
            ->andWhere('a.definition = :definition')
            ->setParameter('definition', $definition)
            ->setParameter('toLocale', AttributeInterface::NO_LOCALE === $toLocale ? null : $toLocale);

        if (AttributeInterface::NO_LOCALE === $fromLocale) {
            $queryBuilder
                ->andWhere('a.locale = :fromLocale OR a.locale IS NULL')
                ->setParameter('fromLocale', AttributeInterface::NO_LOCALE);
        } else {
            $queryBuilder
                ->andWhere('a.locale = :fromLocale')
                ->setParameter('fromLocale', $fromLocale);
        }

        $result = $queryBuilder
            ->getQuery()
            ->execute();

        $context->getOutput()->writeln(sprintf('<info>%d affected rows</info>', $result));
    }
}
