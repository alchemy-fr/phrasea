<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Repository\IdentityProjection;
use Alchemy\AuthBundle\Repository\UserRepositoryInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\ResolveEntitiesInput;
use App\Api\Model\Output\ResolveEntitiesOutput;
use App\Entity\Core\Asset;
use App\Security\Voter\AbstractVoter;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * @implements ProcessorInterface<ResolveEntitiesInput, ResolveEntitiesOutput>
 */
class ResolveEntitiesProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IriConverterInterface $iriConverter,
        private readonly UserRepositoryInterface $userRepository,
    ) {
    }

    /**
     * @param ResolveEntitiesInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ResolveEntitiesOutput
    {
        $userIri = '/users/';
        $userIriLength = strlen($userIri);
        $assetIri = '/assets/';
        $assetIriLength = strlen($assetIri);

        $isAssetIri = fn (string $iri): bool => str_starts_with($iri, $assetIri)
            && Uuid::isValid(substr($iri, $assetIriLength));

        // Users are only disclosed to authenticated users (as /users is)
        $canReadUsers = $this->isGranted(JwtUser::IS_AUTHENTICATED_FULLY);

        $users = [];
        $assetIds = [];
        foreach ($data->entities as $iri) {
            if ($canReadUsers && str_starts_with($iri, $userIri)) {
                $users[] = substr($iri, $userIriLength);
            } elseif ($isAssetIri($iri)) {
                $assetIds[] = substr($iri, $assetIriLength);
            }
        }

        // Read through the service account: the full IdP records are not disclosed
        $fetchedUsers = !empty($users) ? IdentityProjection::users($this->userRepository->getUsersByIds($users)) : [];

        $fetchedAssets = [];
        if (!empty($assetIds)) {
            $fetchedAssets = DoctrineUtil::getIndexFromIds($this->em->getRepository(Asset::class), $assetIds);
        }

        $entities = [];
        foreach ($data->entities as $iri) {
            try {
                if (str_starts_with($iri, $userIri)) {
                    $entities[$iri] = $canReadUsers
                        ? $fetchedUsers[substr($iri, $userIriLength)] ?? null
                        : ['notAllowed' => true];
                } elseif ($isAssetIri($iri)) {
                    $entities[$iri] = $this->resolveReadableEntity($fetchedAssets[substr($iri, $assetIriLength)] ?? null);
                } else {
                    $entities[$iri] = $this->resolveReadableEntity($this->iriConverter->getResourceFromIri($iri));
                }
            } catch (ItemNotFoundException|ConversionException) {
                $entities[$iri] = null;
            }
        }

        return new ResolveEntitiesOutput($entities);
    }

    /**
     * An entity the user may not read resolves as an unknown one: telling them apart
     * would disclose which IRIs exist.
     */
    private function resolveReadableEntity(?object $entity): ?object
    {
        if (null === $entity || !$this->isGranted(AbstractVoter::READ, $entity)) {
            return null;
        }

        return $entity;
    }
}
