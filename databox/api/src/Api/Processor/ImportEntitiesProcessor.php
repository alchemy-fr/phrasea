<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\ImportEntitiesInput;
use App\Entity\Core\EntityList;
use App\Security\Voter\EntityListVoter;
use App\Service\Asset\Attribute\AttributeEntity\Importer\AttributeEntityImporterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @implements ProcessorInterface<ImportEntitiesInput, EntityList>
 */
class ImportEntitiesProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    /**
     * @param ServiceProviderInterface<AttributeEntityImporterInterface> $importers
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        #[AutowireLocator(AttributeEntityImporterInterface::TAG)]
        private readonly ServiceProviderInterface $importers,
    ) {
    }

    /**
     * @param ImportEntitiesInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): EntityList
    {
        $listId = (string) $uriVariables['id'];
        $list = DoctrineUtil::findStrict($this->em, EntityList::class, $listId);
        $this->denyAccessUnlessGranted(EntityListVoter::EDIT_VALUES, $list);

        if (empty($data->data)) {
            return $list;
        }

        try {
            /** @var AttributeEntityImporterInterface $importer */
            $importer = $this->importers->get($data->format);
        } catch (NotFoundExceptionInterface $e) {
            throw new BadRequestHttpException(sprintf('Unsupported import format "%s".', $data->format), previous: $e);
        }

        $importer->import($list, $data->data);

        return $list;
    }
}
