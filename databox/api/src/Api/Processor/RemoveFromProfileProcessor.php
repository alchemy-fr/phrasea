<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\RemoveFromProfileInput;
use App\Entity\Profile\Profile;
use App\Repository\Profile\ProfileRepository;
use App\Security\Voter\AbstractVoter;

/**
 * @implements ProcessorInterface<RemoveFromProfileInput, Profile>
 */
class RemoveFromProfileProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly ProfileRepository $repository,
    ) {
    }

    /**
     * @param RemoveFromProfileInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Profile
    {
        $id = (string) $uriVariables['id'];
        $profile = DoctrineUtil::findStrictByRepo($this->repository, $id);
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $profile);

        $this->repository->removeFromProfile($id, $data->items);

        return $profile;
    }
}
