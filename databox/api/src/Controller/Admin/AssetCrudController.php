<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Alchemy\AdminBundle\Controller\Acl\AbstractAclAdminCrudController;
use Alchemy\AdminBundle\Field\IdField;
use Alchemy\AdminBundle\Field\JsonField;
use Alchemy\AdminBundle\Field\UserChoiceField;
use Alchemy\AdminBundle\Filter\AssociationIdentifierFilter;
use Alchemy\AdminBundle\Filter\UserChoiceFilter;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\Workflow\WorkflowOrchestrator;
use App\Admin\Field\PrivacyField;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Workflow\WorkflowState;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use Symfony\Component\HttpFoundation\Response;

class AssetCrudController extends AbstractAclAdminCrudController
{
    public static function getEntityFqcn(): string
    {
        return Asset::class;
    }

    public function __construct(
        private readonly UserChoiceField $userChoiceField,
        private readonly WorkflowOrchestrator $workflowOrchestrator,
        private readonly PrivacyField $privacyField,
        private readonly UserChoiceFilter $userChoiceFilter,
    ) {
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        $viewWorkflow = Action::new('triggerIngest', 'Trigger Ingest', 'fa fa-gear')
            ->linkToCrudAction('triggerIngest');

        return parent::configureActions($actions)
            ->remove(Crud::PAGE_INDEX, Action::EDIT)
            ->remove(Crud::PAGE_INDEX, Action::NEW)
            ->add(Crud::PAGE_INDEX, $viewWorkflow)
        ;
    }

    /**
     * @param AdminContext<Asset> $context
     */
    #[AdminRoute(path: '/asset/{id}/trigger-ingest', name: 'triggerIngest')]
    public function triggerIngest(AdminContext $context): Response
    {
        /** @var Asset $asset */
        $asset = $context->getEntity()->getInstance();

        $user = $context->getUser();
        if (!$user instanceof JwtUser) {
            throw new \InvalidArgumentException(sprintf('Invalid user: %s', get_debug_type($user)));
        }

        $this->workflowOrchestrator->dispatchEvent(
            AssetIngestWorkflowEvent::createEvent($asset), [
                WorkflowState::INITIATOR_ID => $user->getId(),
            ]);

        $this->addFlash('info', sprintf('Ingest workflow triggered for asset %s', $asset->getId()));

        return $this->returnToReferer($context);
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Asset')
            ->setEntityLabelInPlural('Assets')
            ->setSearchFields(['id', 'ownerId', 'key', 'locale', 'privacy']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(AssociationIdentifierFilter::new('id'))
            ->add(EntityFilter::new('workspace'))
            ->add(ChoiceFilter::new('status')->setChoices(AssetStatusEnum::getChoices()))
            ->add($this->userChoiceFilter->createFilter('ownerId', 'Owner'))
            ->add($this->privacyField->createFilter())
            ->add(AssociationIdentifierFilter::new('referenceCollection'))
            ->add(DateTimeFilter::new('createdAt'))
            ->add(NullFilter::new('deletedAt', 'Trashed')->setChoiceLabels('Not trashed', 'Trashed'))
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new()
            ->hideOnForm();
        yield AssociationField::new('workspace')
            ->autocomplete();
        yield AssociationField::new('storyCollection')
            ->autocomplete()
            ->hideOnForm();
        yield ChoiceField::new('status')
            ->setChoices(AssetStatusEnum::getChoices());
        yield $this->userChoiceField->create('ownerId', 'Owner');
        yield $this->privacyField->create('privacy');
        yield AssociationField::new('source')
            ->autocomplete()
            ->onlyOnIndex();
        yield TextField::new('key')
            ->onlyOnDetail();
        yield TextField::new('externalId')
            ->hideOnForm();
        yield IdField::new('trackingId')
            ->onlyOnDetail();
        yield DateTimeField::new('createdAt')
            ->hideOnForm();
        yield DateTimeField::new('updatedAt')
            ->onlyOnDetail();
        yield DateTimeField::new('deletedAt')
            ->onlyOnDetail();
        yield TextField::new('locale')
            ->onlyOnDetail();
        yield AssociationField::new('collections')
            ->setCrudController(CollectionCrudController::class)
            ->autocomplete()
            ->onlyOnDetail();
        yield AssociationField::new('referenceCollection')
            ->onlyOnDetail()
            ->autocomplete();
        yield AssociationField::new('attributes')
            ->autocomplete()
            ->onlyOnDetail();
        yield Field::new('file')
            ->onlyOnDetail();
        yield AssociationField::new('renditions')
            ->autocomplete()
            ->onlyOnDetail();
        yield JsonField::new('notificationSettings')
            ->hideOnIndex();
        yield BooleanField::new('autoSubscribeOwner')
            ->hideOnIndex();
    }
}
