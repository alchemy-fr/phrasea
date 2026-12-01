<?php

declare(strict_types=1);

namespace Alchemy\AdminBundle\Filter;

use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Filter\FilterInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FieldDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FilterDataDto;
use EasyCorp\Bundle\EasyAdminBundle\Filter\FilterTrait;
use Symfony\Component\Form\Extension\Core\Type\TextType;

/**
 * Exact match on an IP address column.
 *
 * Targets a PostgreSQL inet column, which supports no LIKE and rejects any literal
 * that is not an IP address (SQLSTATE 22P02): such a value matches nothing.
 */
class IpAddressFilter implements FilterInterface
{
    use FilterTrait;

    public static function new(string $propertyName, $label = null): self
    {
        return (new self())
            ->setFilterFqcn(__CLASS__)
            ->setProperty($propertyName)
            ->setLabel($label)
            ->setFormType(TextType::class)
            ->setFormTypeOption('translation_domain', 'EasyAdminBundle');
    }

    public function apply(
        QueryBuilder $queryBuilder,
        FilterDataDto $filterDataDto,
        ?FieldDto $fieldDto,
        EntityDto $entityDto,
    ): void {
        $column = sprintf('%s.%s', $filterDataDto->getEntityAlias(), $filterDataDto->getProperty());
        $parameterName = $filterDataDto->getParameterName();
        $value = $filterDataDto->getValue();
        $value = \is_scalar($value) ? trim((string) $value) : '';

        if ('' === $value) {
            $queryBuilder->andWhere(sprintf('%s IS NULL', $column));

            return;
        }

        if (!self::isIp($value)) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $queryBuilder
            ->andWhere(sprintf('%s = :%s', $column, $parameterName))
            ->setParameter($parameterName, $value);
    }

    public static function isIp(string $value): bool
    {
        return false !== filter_var($value, FILTER_VALIDATE_IP);
    }
}
