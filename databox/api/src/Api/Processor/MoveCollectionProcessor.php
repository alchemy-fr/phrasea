<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Core\Collection;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProcessorInterface<Collection, Response>
 */
class MoveCollectionProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param Collection $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        // The rights on a collection and on its assets are inherited from its parent: moving it takes
        // it out of its branch as a deletion does, and puts it under the rights of the destination.
        $this->denyAccessUnlessGranted(AbstractVoter::DELETE, $data);
        $dest = (string) $uriVariables['dest'];
        $isRoot = 'root' === $dest;

        if ($isRoot) {
            $destination = null;
        } else {
            $destination = $this->em->find(Collection::class, $dest);
            if (!$destination instanceof Collection) {
                throw new NotFoundHttpException(sprintf('Collection destination "%s" not found', $dest));
            }
            $this->denyAccessUnlessGranted(AbstractVoter::READ, $destination);
        }

        // As for a collection created at the destination, voted on a collection that is not the
        // moved one: a refused move leaves the managed entity untouched.
        $created = new Collection();
        $created->setWorkspace($data->getWorkspace());
        $created->setParent($destination);
        $this->denyAccessUnlessGranted(AbstractVoter::CREATE, $created);

        // A cycle would make every parent walk (permissions, paths, indexing) loop forever
        for ($ancestor = $destination; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            if ($ancestor === $data) {
                throw new BadRequestHttpException('Cannot move a collection into itself or one of its descendants');
            }
        }

        $data->setParent($destination);

        $this->em->persist($data);
        $this->em->flush();

        return new Response('', 204);
    }
}
