<?php

declare(strict_types=1);

namespace App\Security;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\UuidUtil;
use ApiPlatform\Metadata\Operation;
use App\Api\Traits\ParameterValuesTrait;
use App\Entity\Core\EntityList;
use App\Entity\Core\Workspace;
use App\Security\Voter\AssetContainerVoterInterface;
use App\Security\Voter\EntityListVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves the visibility of the entity list values for the current user and the "list" and "workspace"
 * parameters of the collection operation, the same for the ORM listing and the Elasticsearch search.
 * It mirrors the READ rule of AttributeEntityVoter.
 */
final class AttributeEntityVisibilityResolver
{
    use ParameterValuesTrait;
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function resolve(?Operation $operation): AttributeEntityVisibility
    {
        // The editors of the requested list(s) also see the pending and rejected values
        $editableListIds = $this->getEditableListIds(null !== $operation ? self::getParameterValue($operation, 'list') : null);

        // Nobody is behind an integration (the forms filled through an upload link): the approved values only,
        // whatever its owner may edit or has created
        if ($this->security->getUser() instanceof IntegrationUser) {
            return new AttributeEntityVisibility();
        }

        if (null !== $editableListIds) {
            return new AttributeEntityVisibility(listIds: $editableListIds);
        }

        $userIdentifier = $this->getUserOrOAuthClient()?->getUserIdentifier();
        if (!$userIdentifier) {
            return new AttributeEntityVisibility();
        }

        // Whoever may set attribute values in a workspace may pick its pending values too
        $editableWorkspaces = [];
        $workspaceIds = null !== $operation ? (array) self::getParameterValue($operation, 'workspace', []) : [];
        $workspaceIds = array_filter($workspaceIds, static fn (mixed $id): bool => null !== $id && '' !== $id);
        $workspaceIds = array_values(array_unique(array_map(static fn (mixed $id): string => UuidUtil::assertValid(\is_string($id) ? basename($id) : $id, 'workspace'), $workspaceIds)));
        foreach (DoctrineUtil::getFromIds($this->em->getRepository(Workspace::class), $workspaceIds) as $workspace) {
            if ($this->isGranted(AssetContainerVoterInterface::ASSET_EDIT_ATTRIBUTES, $workspace)) {
                $editableWorkspaces[] = $workspace->getId();
            }
        }

        return new AttributeEntityVisibility(
            userId: $userIdentifier,
            pendingWorkspaceIds: $editableWorkspaces,
        );
    }

    /**
     * The "list" parameter: an ID or IRI, or a list of them, whatever their keys.
     *
     * @return list<string>|null the IDs of the lists, null unless every one of them is given as a string and has editable values
     */
    private function getEditableListIds(mixed $filter): ?array
    {
        $values = \is_array($filter) ? array_values($filter) : [$filter];
        if ([] === $values) {
            return null;
        }
        foreach ($values as $value) {
            if (!\is_string($value) || '' === $value) {
                return null;
            }
        }

        $listIds = array_values(array_unique(array_map(static fn (string $value): string => UuidUtil::assertValid(basename($value), 'list'), $values)));
        $lists = DoctrineUtil::getIndexFromIds($this->em->getRepository(EntityList::class), $listIds);
        $editsEveryList = true;
        foreach ($listIds as $listId) {
            $list = $lists[$listId] ?? throw new NotFoundHttpException(sprintf('List "%s" not found', $listId));
            $editsEveryList = $editsEveryList && $this->isGranted(EntityListVoter::EDIT_VALUES, $list);
        }

        return $editsEveryList ? $listIds : null;
    }
}
