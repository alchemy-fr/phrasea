<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Alchemy\AdminBundle\Controller\AbstractAdminCrudController;
use Alchemy\AdminBundle\Field\IdField;
use Alchemy\AdminBundle\Field\JsonField;
use App\Entity\Core\RenditionDefinition;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CodeEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;

class RenditionDefinitionCrudController extends AbstractAdminCrudController
{
    public static function getEntityFqcn(): string
    {
        return RenditionDefinition::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Rendition Definition')
            ->setEntityLabelInPlural('Rendition Definitions')
            ->setSearchFields(['id', 'name', 'definition', 'priority'])
            ->setPaginatorPageSize(100)
            ->setDefaultSort(['workspace.name' => 'ASC', 'name' => 'ASC']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('workspace'))
            ->add(EntityFilter::new('policy'))
            ->add(TextFilter::new('name'))
            ->add(BooleanFilter::new('enabled'))
            ->add(BooleanFilter::new('substitutable'))
            ->add(BooleanFilter::new('useAsSource'))
            ->add(BooleanFilter::new('useAsMain'))
            ->add(BooleanFilter::new('useAsPreview'))
            ->add(BooleanFilter::new('useAsThumbnail'))
            ->add(BooleanFilter::new('useAsAnimatedThumbnail', 'Animated thumbnail'))
            ->add(BooleanFilter::new('buildFirst'))
            ->add(BooleanFilter::new('download'))
            ->add(ChoiceFilter::new('buildMode')
                ->setChoices(RenditionDefinition::BUILD_MODE_CHOICES)
            )
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new();
        yield BooleanField::new('enabled');
        yield TextField::new('name');
        yield JsonField::new('translations')
            ->hideOnIndex();
        yield AssociationField::new('parent')
            ->autocomplete()
            ->hideOnIndex();
        yield AssociationField::new('policy')
            ->autocomplete();
        yield AssociationField::new('workspace')
            ->autocomplete();
        yield TextField::new('key')
            ->hideOnIndex()
        ;
        yield BooleanField::new('substitutable')
            ->hideOnIndex();
        yield ChoiceField::new('buildMode')
            ->setChoices(RenditionDefinition::BUILD_MODE_CHOICES);
        yield CodeEditorField::new('definition')
            ->setLanguage('yaml')
            ->setNumOfRows(20)
            ->setRequired(false)
            ->hideOnIndex();
        yield BooleanField::new('useAsSource')
            ->setHelp('Given as the source of the assets: its policy decides who gets their source file')
            ->renderAsSwitch(false)
            ->hideOnIndex();
        yield BooleanField::new('useAsMain')
            ->setHelp('Rendition displayed by the asset viewer: must be readable by a web browser')
            ->renderAsSwitch(false);
        yield BooleanField::new('useAsPreview')
            ->renderAsSwitch(false);
        yield BooleanField::new('useAsThumbnail')
            ->renderAsSwitch(false);
        yield BooleanField::new('useAsAnimatedThumbnail', 'Animated thumbnail')
            ->renderAsSwitch(false)
            ->hideOnIndex();
        yield BooleanField::new('buildFirst')
            ->setHelp('Built by the workers before the other renditions')
            ->hideOnIndex();
        yield IntegerField::new('priority');
        yield BooleanField::new('download')
            ->hideOnIndex();
        yield DateTimeField::new('createdAt')
            ->hideOnForm()
            ->hideOnIndex();
        yield DateTimeField::new('updatedAt')
            ->hideOnForm();

        yield JsonField::new('labels')
            ->hideOnForm()
            ->hideOnIndex()
        ;
        yield ChoiceField::new('target');
    }
}
