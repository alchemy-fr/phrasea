<?php

declare(strict_types=1);

namespace App\Api\Mapper\Input;

use App\Api\Model\Input\CollectionInput;
use App\Api\Processor\WithOwnerIdProcessorTrait;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Repository\Core\CollectionRepository;
use App\Security\Voter\AbstractVoter;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

#[AsTaggedItem(index: CollectionInput::class)]
class CollectionInputMapper extends AbstractInputMapper implements InputMapperInterface
{
    use WithOwnerIdProcessorTrait;

    /**
     * @param CollectionInput $data
     */
    public function map(object $data, ?object $target, array $context = []): ?object
    {
        $isNew = null === $target;
        /** @var Collection $object */
        $object = $target ?? new Collection();

        $workspace = null;
        if ($data->workspace) {
            $workspace = $data->workspace;
        } elseif (null !== $data->parent) {
            $workspace = $data->parent->getWorkspace();
        }

        if ($isNew) {
            if (!$workspace instanceof Workspace) {
                throw new BadRequestHttpException('Missing workspace');
            }

            if ($data->key) {
                /** @var CollectionRepository $repository */
                $repository = $this->em->getRepository(Collection::class);
                $collection = $repository->findByKey($data->key, $workspace->getId());

                if ($collection) {
                    // The POST operation only checks CREATE on the container:
                    // upserting an existing collection by its key requires EDIT on it.
                    if (!$this->isGranted(AbstractVoter::EDIT, $collection)) {
                        throw new AccessDeniedHttpException(sprintf('Not allowed to update collection with key "%s"', $data->key));
                    }

                    $isNew = false;
                    $object = $collection;
                }
            }
        }

        if (self::hasKey('name', $data->name, $context)) {
            $object->setName($data->name);
        }

        if ($isNew) {
            $object->setWorkspace($workspace);

            if (null !== $ownerId = $this->getInputOwnerId($data)) {
                $object->setOwnerId($ownerId);
            }
        }

        if (null !== $data->parent) {
            if ($isNew) {
                $object->setParent($data->parent);
            } elseif (!$data->key) {
                throw new BadRequestHttpException(sprintf('Cannot change parent. Use POST /collections/%s/move', $object->getId()));
            }
        }

        if (null !== $data->key) {
            $object->setKey($data->key);
        }
        if (null !== $data->getExtraMetadata()) {
            $object->setExtraMetadata($data->getExtraMetadata());
        }
        if (null !== $data->translations) {
            $object->setTranslations($data->translations);
        }

        $this->transformPrivacy($data, $object);

        return $this->processOwnerId($object);
    }
}
