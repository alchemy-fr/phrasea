<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\CollectionsDeleteInput;
use App\Consumer\Handler\Collection\CollectionsMoveToTrash;
use App\Consumer\Handler\Collection\DeleteCollection;
use App\Entity\Core\Collection;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<CollectionsDeleteInput, Response>
 */
class CollectionsDeleteProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * @param CollectionsDeleteInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $collections = DoctrineUtil::iterateIds($this->em->getRepository(Collection::class), $data->ids);
        $found = [];
        foreach ($collections as $collection) {
            $this->denyAccessUnlessGranted(AbstractVoter::DELETE, $collection);
            $found[] = $collection->getId();
        }
        $missing = array_diff(
            array_map(static fn ($id): string => \is_scalar($id) ? strtolower((string) $id) : '', $data->ids),
            $found,
        );
        if ([] !== $missing) {
            throw new NotFoundHttpException(sprintf('Collections not found: %s', implode(', ', array_unique($missing))));
        }

        if ($data->hardDelete) {
            foreach ($data->ids as $id) {
                $this->bus->dispatch(new DeleteCollection($id));
            }
        } else {
            $this->bus->dispatch(new CollectionsMoveToTrash($data->ids));
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
