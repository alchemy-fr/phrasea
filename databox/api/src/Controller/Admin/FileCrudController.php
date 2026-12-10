<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Alchemy\AdminBundle\Controller\AbstractAdminCrudController;
use Alchemy\AdminBundle\Field\IdField;
use Alchemy\AdminBundle\Field\JsonField;
use Alchemy\AdminBundle\Filter\AssociationIdentifierFilter;
use App\Consumer\Handler\File\ImportFile;
use App\Entity\Core\File;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\BatchActionDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

class FileCrudController extends AbstractAdminCrudController
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return File::class;
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        $importFile = Action::new('importFile', 'Import file', 'fas fa-download')
            ->displayIf(static fn (File $file): bool => self::canImportPending($file))
            ->linkToCrudAction('importFile');

        $forceImportFile = Action::new('forceImportFile', 'Force import', 'fas fa-cloud-download-alt')
            ->displayIf(static fn (File $file): bool => self::canForceImport($file))
            ->askConfirmation('Import the content of file %entity_id%, which was not meant to be imported?', 'Force import')
            ->linkToCrudAction('forceImportFile');

        $batchImportFile = Action::new('batchImportFile', 'Import pending files', 'fas fa-download')
            ->linkToCrudAction('batchImportFile');

        $batchForceImportFile = Action::new('batchForceImportFile', 'Force import', 'fas fa-cloud-download-alt')
            ->askConfirmation('Import the content of the selected files, even those that were not meant to be imported?', 'Force import')
            ->linkToCrudAction('batchForceImportFile');

        return parent::configureActions($actions)
            ->remove(Crud::PAGE_INDEX, Action::NEW)
            ->add(Crud::PAGE_INDEX, $importFile)
            ->add(Crud::PAGE_DETAIL, $importFile)
            ->add(Crud::PAGE_INDEX, $forceImportFile)
            ->add(Crud::PAGE_DETAIL, $forceImportFile)
            ->addBatchAction($batchImportFile)
            ->addBatchAction($batchForceImportFile)
        ;
    }

    /**
     * @param AdminContext<File> $context
     */
    #[AdminRoute(path: '/{id}/import', name: 'import_file')]
    public function importFile(AdminContext $context): RedirectResponse
    {
        /** @var File $file */
        $file = $context->getEntity()->getInstance();

        if (!self::canImportPending($file)) {
            $this->addFlash('warning', sprintf('File %s has no pending import', $file->getId()));

            return $this->returnToReferer($context);
        }

        $this->bus->dispatch(new ImportFile($file->getId()));
        $this->addFlash('info', sprintf('Import of file %s dispatched', $file->getId()));

        return $this->returnToReferer($context);
    }

    /**
     * Marks the file as pending before dispatching: it then stays pending if the import fails.
     *
     * @param AdminContext<File> $context
     */
    #[AdminRoute(path: '/{id}/force-import', name: 'force_import_file')]
    public function forceImportFile(AdminContext $context): RedirectResponse
    {
        /** @var File $file */
        $file = $context->getEntity()->getInstance();

        if (!self::canForceImport($file)) {
            $this->addFlash('warning', sprintf('File %s cannot be imported: not referenced by a public URL, or import already pending', $file->getId()));

            return $this->returnToReferer($context);
        }

        $file->setImportPending(true);
        $this->em->persist($file);
        $this->em->flush();

        $this->bus->dispatch(new ImportFile($file->getId()));
        $this->addFlash('info', sprintf('Import of file %s dispatched', $file->getId()));

        return $this->returnToReferer($context);
    }

    /**
     * @param AdminContext<File>   $context
     * @param BatchActionDto<File> $batchActionDto
     */
    #[AdminRoute(path: '/batch-import', name: 'batch_import_file', options: ['methods' => ['POST']])]
    public function batchImportFile(AdminContext $context, BatchActionDto $batchActionDto): RedirectResponse
    {
        return $this->batchImport('batchImportFile', $context, $batchActionDto, self::canImportPending(...), false);
    }

    /**
     * @param AdminContext<File>   $context
     * @param BatchActionDto<File> $batchActionDto
     */
    #[AdminRoute(path: '/batch-force-import', name: 'batch_force_import_file', options: ['methods' => ['POST']])]
    public function batchForceImportFile(AdminContext $context, BatchActionDto $batchActionDto): RedirectResponse
    {
        return $this->batchImport('batchForceImportFile', $context, $batchActionDto, self::canForceImport(...), true);
    }

    /**
     * @param AdminContext<File>   $context
     * @param BatchActionDto<File> $batchActionDto
     * @param \Closure(File): bool $isEligible
     */
    private function batchImport(string $actionName, AdminContext $context, BatchActionDto $batchActionDto, \Closure $isEligible, bool $markAsPending): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('ea-batch-action-'.$actionName.'-'.File::class, $batchActionDto->getCsrfToken())) {
            $this->addFlash('danger', 'Invalid CSRF token');

            return $this->redirect($this->getIndexUrl());
        }

        if ($batchActionDto->getEntityFqcn() !== $context->getEntity()->getFqcn()) {
            throw new BadRequestHttpException();
        }

        $ids = $batchActionDto->getEntityIds();
        /** @var File[] $files */
        $files = [] !== $ids ? $this->em->getRepository(File::class)->findBy(['id' => $ids]) : [];

        $eligible = array_values(array_filter($files, $isEligible));
        $skipped = count($ids) - count($eligible);

        if ([] === $eligible) {
            $this->addFlash('warning', 'No file to import');

            return $this->redirect($this->getIndexUrl());
        }

        if ($markAsPending) {
            foreach ($eligible as $file) {
                $file->setImportPending(true);
            }
            $this->em->flush();
        }

        foreach ($eligible as $file) {
            $this->bus->dispatch(new ImportFile($file->getId()));
        }

        $message = sprintf('%d file(s) dispatched for import', count($eligible));
        if ($skipped > 0) {
            $message .= sprintf(', %d skipped', $skipped);
        }
        $this->addFlash('info', $message);

        return $this->redirect($this->getIndexUrl());
    }

    /**
     * FileImporter only imports a file referenced by a public URL.
     */
    private static function isImportable(File $file): bool
    {
        return File::STORAGE_URL === $file->getStorage() && $file->isPathPublic();
    }

    private static function canImportPending(File $file): bool
    {
        return self::isImportable($file) && $file->isImportPending();
    }

    private static function canForceImport(File $file): bool
    {
        return self::isImportable($file) && !$file->isImportPending();
    }

    private function getIndexUrl(): string
    {
        return $this->container->get(AdminUrlGeneratorInterface::class)
            ->setController(static::class)
            ->setAction(Action::INDEX)
            ->unset(EA::ENTITY_ID)
            ->generateUrl();
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('File')
            ->setEntityLabelInPlural('Files')
            ->setSearchFields(['id', 'type', 'checksum', 'docUniqueId', 'path', 'originalName', 'extension']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('workspace'))
            ->add(TextFilter::new('originalName'))
            ->add(TextFilter::new('type'))
            ->add(TextFilter::new('extension'))
            ->add(TextFilter::new('storage'))
            ->add(TextFilter::new('checksum'))
            ->add(AssociationIdentifierFilter::new('docUniqueId'))
            ->add(BooleanFilter::new('pathPublic'))
            ->add(BooleanFilter::new('importPending'))
            ->add(BooleanFilter::new('contentRejected'))
            ->add(NullFilter::new('accepted', 'Analysis')->setChoiceLabels('Pending', 'Done'))
            ->add(DateTimeFilter::new('createdAt'))
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new()
            ->hideOnForm();
        yield TextField::new('originalName');
        yield TextField::new('path')
            ->hideOnIndex();
        yield TextField::new('storage');
        yield AssociationField::new('workspace')
            ->autocomplete();
        yield TextField::new('type');
        yield TextField::new('detectedType')
            ->onlyOnDetail();
        yield BooleanField::new('pathPublic')
            ->hideOnIndex();
        yield IntegerField::new('size')
            ->setTemplatePath('@AlchemyAdmin/list/file_size.html.twig');
        yield TextField::new('checksum')
            ->hideOnIndex();
        yield TextField::new('docUniqueId')
            ->hideOnIndex();
        yield TextField::new('extension')
            ->hideOnIndex();
        yield ArrayField::new('alternateUrls')
            ->hideOnIndex();
        yield JsonField::new('metadata')
            ->onlyOnDetail();
        yield DateTimeField::new('analyzedAt')
            ->onlyOnDetail();
        yield BooleanField::new('accepted')
            ->renderAsSwitch(false)
            ->onlyOnDetail();
        yield BooleanField::new('contentRejected')
            ->renderAsSwitch(false)
            ->onlyOnDetail();
        yield BooleanField::new('importPending')
            ->renderAsSwitch(false)
            ->onlyOnDetail();
        yield TextField::new('analysis?.status', 'Analysis status')
            ->onlyOnDetail();
        yield JsonField::new('analysis?.results', 'Analysis results')
            ->onlyOnDetail();
        yield DateTimeField::new('createdAt')
            ->hideOnForm();
        yield DateTimeField::new('updatedAt')
            ->onlyOnDetail();

    }
}
