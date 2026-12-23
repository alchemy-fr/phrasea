<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Alchemy\AdminBundle\Controller\AbstractAdminCrudController;
use Alchemy\AdminBundle\Controller\ReadOnlyCrudTrait;
use Alchemy\AdminBundle\Field\CodeField;
use Alchemy\AdminBundle\Field\IdField;
use Alchemy\AdminBundle\Filter\AssociationIdentifierFilter;
use App\Entity\TargetDeliveryError;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;

/**
 * The commits the targets could not be notified of, as recorded by TargetDeliveryReporter.
 */
class TargetDeliveryErrorCrudController extends AbstractAdminCrudController
{
    use ReadOnlyCrudTrait;

    public static function getEntityFqcn(): string
    {
        return TargetDeliveryError::class;
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $this->removeWriteActions(parent::configureActions($actions));
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Delivery error')
            ->setEntityLabelInPlural('Delivery errors')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setSearchFields(['id', 'message', 'statusCode']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('target'))
            ->add(AssociationIdentifierFilter::new('commit'))
            ->add(NumericFilter::new('statusCode'))
            ->add(BooleanFilter::new('retryable'))
            ->add(DateTimeFilter::new('createdAt'))
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new()
            ->hideOnIndex();
        yield DateTimeField::new('createdAt');
        yield AssociationField::new('target');
        yield TextField::new('commit.id', 'Commit')
            ->setSortable(false);
        yield IntegerField::new('statusCode');
        yield TextField::new('message');
        yield BooleanField::new('retryable')
            ->renderAsSwitch(false)
            ->setHelp('A retryable error is sent again by the worker; the others count towards disabling the target.');
        yield IntegerField::new('attempt');
        yield CodeField::new('responseBody')
            ->onlyOnDetail();
    }
}
