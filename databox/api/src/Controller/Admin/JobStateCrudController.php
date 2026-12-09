<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Alchemy\AdminBundle\Controller\AbstractAdminCrudController;
use Alchemy\AdminBundle\Field\ArrayObjectField;
use Alchemy\AdminBundle\Field\IdField;
use Alchemy\AdminBundle\Filter\AssociationIdentifierFilter;
use Alchemy\Workflow\State\JobState as JobStateModel;
use Alchemy\Workflow\State\JobState as ModelJobState;
use Alchemy\Workflow\WorkflowOrchestrator;
use Alchemy\WorkflowBundle\Entity\JobState;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\RedirectResponse;

class JobStateCrudController extends AbstractAdminCrudController
{
    public function __construct(private readonly WorkflowOrchestrator $workflowOrchestrator)
    {
    }

    public static function getEntityFqcn(): string
    {
        return JobState::class;
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        $retry = Action::new('retryJob', 'Retry job', 'fas fa-wrench')
            ->displayIf(fn (JobState $entity) => JobStateModel::STATUS_FAILURE === $entity->getStatus())
            ->linkToCrudAction('retryJob');

        $cancel = Action::new('cancelJob', 'Cancel job', 'fas fa-ban')
            ->displayIf(fn (JobState $entity) => JobStateModel::STATUS_RUNNING === $entity->getStatus())
            ->linkToCrudAction('cancelJob');

        $rerun = Action::new('rerunJob', 'Rerun job', 'fas fa-wrench')
            ->displayIf(fn (JobState $entity) => JobStateModel::STATUS_FAILURE !== $entity->getStatus())
            ->linkToCrudAction('rerunJob');

        return parent::configureActions($actions)
            ->remove(Crud::PAGE_INDEX, Action::EDIT)
            ->remove(Crud::PAGE_INDEX, Action::NEW)
            ->add(Crud::PAGE_INDEX, $retry)
            ->add(Crud::PAGE_INDEX, $rerun)
            ->add(Crud::PAGE_INDEX, $cancel)
        ;
    }

    /**
     * @param AdminContext<JobState> $context
     */
    #[AdminRoute(path: 'job-state/retry')]
    public function retryJob(AdminContext $context): RedirectResponse
    {
        /** @var JobState $jobState */
        $jobState = $context->getEntity()->getInstance();
        $this->workflowOrchestrator->retryFailedJobs($jobState->getWorkflow()->getId(), $jobState->getJobState()->getJobId());

        return $this->returnToReferer($context);
    }

    /**
     * @param AdminContext<JobState> $context
     */
    #[AdminRoute(path: 'job-state/cancel')]
    public function cancelJob(AdminContext $context): RedirectResponse
    {
        /** @var JobState $jobState */
        $jobState = $context->getEntity()->getInstance();
        $this->workflowOrchestrator->cancelWorkflow($jobState->getWorkflow()->getId());

        return $this->returnToReferer($context);
    }

    /**
     * @param AdminContext<JobState> $context
     */
    #[AdminRoute(path: 'job-state/rerun')]
    public function rerunJob(AdminContext $context): RedirectResponse
    {
        /** @var JobState $jobState */
        $jobState = $context->getEntity()->getInstance();
        $this->workflowOrchestrator->rerunJobs($jobState->getWorkflow()->getId(), $jobState->getJobState()->getJobId());

        $this->addFlash('info', sprintf('Job %s has been triggered successfully.', $jobState->getJobState()->getJobId()));

        return $this->returnToReferer($context);
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Job State')
            ->setEntityLabelInPlural('Job States')
            ->setDefaultSort([
                'triggeredAt' => 'DESC',
            ])
            ->setSearchFields(['id', 'jobId']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ChoiceFilter::new('status')->setChoices($this->getStatusChoices()))
            ->add(AssociationIdentifierFilter::new('workflow'))
            ->add(TextFilter::new('jobId'))
            ->add(DateTimeFilter::new('triggeredAt'))
            ->add(DateTimeFilter::new('startedAt'))
            ->add(DateTimeFilter::new('endedAt'))
            ->add(NumericFilter::new('number'))
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new();
        yield AssociationField::new('workflow', 'Workflow')
            ->autocomplete();
        yield TextField::new('jobId', 'Job ID');
        yield DateTimeField::new('triggeredAt', 'Triggered At');
        yield DateTimeField::new('startedAt', 'Started At');
        yield NumberField::new('number');
        yield ChoiceField::new('status', 'Status')
            ->setChoices($this->getStatusChoices())
            ->renderAsBadges([
                ModelJobState::STATUS_TRIGGERED => 'secondary',
                ModelJobState::STATUS_SUCCESS => 'success',
                ModelJobState::STATUS_FAILURE => 'danger',
                ModelJobState::STATUS_SKIPPED => 'info',
                ModelJobState::STATUS_RUNNING => 'warning',
                ModelJobState::STATUS_ERROR => 'danger',
                ModelJobState::STATUS_CANCELLED => 'dark',
            ])
        ;

        yield DateTimeField::new('endedAt', 'Ended At');
        yield TextField::new('durationString', 'Duration');
        yield TextField::new('skipReason', 'Skip reason')
            ->hideOnIndex();
        yield ArrayField::new('errors')
            ->hideOnIndex();
        yield ArrayObjectField::new('inputs')
            ->hideOnIndex();
        yield ArrayObjectField::new('outputs')
            ->hideOnIndex();
    }

    /**
     * @return array<string, int>
     */
    private function getStatusChoices(): array
    {
        return array_flip(array_map(strtoupper(...), ModelJobState::STATUS_LABELS));
    }
}
