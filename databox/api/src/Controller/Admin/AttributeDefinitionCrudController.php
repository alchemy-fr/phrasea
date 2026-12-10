<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Alchemy\AdminBundle\Controller\AbstractAdminCrudController;
use Alchemy\AdminBundle\Field\IdField;
use Alchemy\AdminBundle\Field\JsonField;
use App\Attribute\AttributeTypeRegistry;
use App\Entity\Core\AttributeDefinition;
use App\Model\AssetTypeEnum;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;

class AttributeDefinitionCrudController extends AbstractAdminCrudController
{
    public function __construct(private readonly AttributeTypeRegistry $typeRegistry)
    {
    }

    public static function getEntityFqcn(): string
    {
        return AttributeDefinition::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Attribute Definition')
            ->setEntityLabelInPlural('Attribute Definitions')
            ->setSearchFields(['id', 'name', 'slug', 'fileType', 'type', 'searchBoost', 'fallback', 'key', 'position'])
            ->setPaginatorPageSize(100)
            ->setDefaultSort(['workspace.name' => 'ASC', 'slug' => 'ASC']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('workspace'))
            ->add(TextFilter::new('name'))
            ->add(EntityFilter::new('policy'))
            ->add(EntityFilter::new('entityList'))
            ->add(BooleanFilter::new('enabled'))
            ->add(BooleanFilter::new('searchable'))
            ->add(BooleanFilter::new('multiple'))
            ->add(BooleanFilter::new('translatable'))
            ->add(BooleanFilter::new('facetEnabled'))
            ->add(ChoiceFilter::new('type')->setChoices($this->getTypeChoice()))
            ->add(ChoiceFilter::new('target')->setChoices(AssetTypeEnum::getChoices()))
            ->add(TextFilter::new('fileType'))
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
        yield TextField::new('slug')
            ->hideOnIndex();
        yield AssociationField::new('workspace')
            ->autocomplete();
        yield AssociationField::new('policy')
            ->autocomplete();
        yield TextField::new('fileType');
        yield ChoiceField::new('type')
            ->setChoices($this->getTypeChoice());
        yield AssociationField::new('entityList')
            ->autocomplete()
            ->hideOnIndex();
        // Set through the API, which recomputes the assets holding a value of the list
        yield IntegerField::new('entityHierarchyDepthMin')
            ->hideOnForm();
        yield IntegerField::new('entityHierarchyDepthMax')
            ->hideOnForm();
        yield BooleanField::new('autoFillParents')
            ->renderAsSwitch(false)
            ->hideOnForm()
            ->hideOnIndex();
        yield BooleanField::new('allowInvalid')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield BooleanField::new('translatable')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield BooleanField::new('sortable')
            ->hideOnIndex();
        yield BooleanField::new('multiple')
            ->renderAsSwitch(false);
        yield BooleanField::new('searchable')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield BooleanField::new('editable')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield BooleanField::new('editableInGui')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield BooleanField::new('suggest')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield BooleanField::new('annotationsEnabled')
            ->hideOnIndex()
            ->renderAsSwitch(false);
        yield IntegerField::new('searchBoost')
            ->hideOnIndex();
        yield TextareaField::new('initialValuesAll')
            ->hideOnIndex();
        yield TextareaField::new('aiPrompt', 'AI prompt')
            ->hideOnIndex()
            ->setHelp('Instructions given to the AI describer integration to fill this attribute, e.g. "Describe the picture in two or three sentences"');
        yield ArrayField::new('readFromMetadata')
            ->hideOnIndex()
            ->setHelp('Ordered list of metadata tag names to read to initialize the attribute (first found wins), e.g. IPTC:Keywords');
        yield ArrayField::new('writeMetadata')
            ->hideOnIndex()
            ->setHelp('Metadata tag names into which the attribute value is written on export, e.g. IPTC:Keywords');
        yield AssociationField::new('writeMetadataRenditions')
            ->hideOnIndex()
            ->setHelp('Renditions the attribute is written into. Leave empty to write it into every rendition.');
        yield TextareaField::new('fallbackAll')
            ->hideOnIndex()
            ->setHelp('e.g. twig variable: {{file.type}} {{file.size}} {{file.checksum}} {{file.originalName}} {{file.extension}} {{asset.name}} {{attr.photographer}}');
        yield TextareaField::new('fallbackEN', 'Fallback value template EN')
            ->hideOnIndex()
            ->setHelp('e.g. twig variable: {{file.type}} {{file.size}} {{file.checksum}} {{file.originalName}} {{file.extension}} {{asset.name}} {{attr.photographer}}');
        yield TextareaField::new('fallbackFR', 'Fallback value template FR')
            ->hideOnIndex()
            ->setHelp('ex variable twig: {{file.type}} {{file.size}} {{file.checksum}} {{file.originalName}} {{file.extension}} {{asset.name}} {{attr.photographer}}');
        yield Field::new('facetEnabled')
            ->hideOnIndex();
        yield ArrayField::new('fallback')
            ->onlyOnDetail();
        yield TextField::new('key')
            ->hideOnIndex();
        yield IntegerField::new('position');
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

    /**
     * @return array<string, string>
     */
    private function getTypeChoice(): array
    {
        $typeChoices = [];
        foreach ($this->typeRegistry->getTypes() as $name => $type) {
            $typeChoices[$name] = $name;
        }

        return $typeChoices;
    }
}
