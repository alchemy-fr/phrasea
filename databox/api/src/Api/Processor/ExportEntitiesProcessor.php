<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\LocaleUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\ExportEntitiesInput;
use App\Attribute\AttributeInterface;
use App\Entity\Core\EntityList;
use App\Security\Voter\EntityListVoter;
use App\Service\Asset\Attribute\AttributeEntity\Exporter\AttributeEntityExporterInterface;
use App\Util\ContentDispositionUtil;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @implements ProcessorInterface<ExportEntitiesInput, Response>
 */
class ExportEntitiesProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    /**
     * @param ServiceProviderInterface<AttributeEntityExporterInterface> $exporters
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        #[AutowireLocator(AttributeEntityExporterInterface::TAG)]
        private readonly ServiceProviderInterface $exporters,
    ) {
    }

    /**
     * @param ExportEntitiesInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        if (null !== $data->locale) {
            if (AttributeInterface::NO_LOCALE === $data->locale) {
                $data->locale = null;
            } else {
                $data->locale = LocaleUtil::normalizeLocale($data->locale);
            }
        }

        $listId = (string) $uriVariables['id'];
        $list = DoctrineUtil::findStrict($this->em, EntityList::class, $listId);
        $this->denyAccessUnlessGranted(EntityListVoter::EDIT_VALUES, $list);

        try {
            /** @var AttributeEntityExporterInterface $exporter */
            $exporter = $this->exporters->get($data->format);
        } catch (NotFoundExceptionInterface $e) {
            throw new BadRequestHttpException(sprintf('Unsupported export format "%s".', $data->format), previous: $e);
        }

        return new StreamedResponse($exporter->export($list, $data), Response::HTTP_OK, [
            'Content-Type' => $exporter->getMimeType($data),
            'Content-Disposition' => ContentDispositionUtil::make(HeaderUtils::DISPOSITION_ATTACHMENT, $exporter->getFilename($list, $data)),
        ]);
    }
}
