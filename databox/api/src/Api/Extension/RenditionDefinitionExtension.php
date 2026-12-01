<?php

declare(strict_types=1);

namespace App\Api\Extension;

use Alchemy\AclBundle\Mapping\ObjectMapping;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\UuidUtil;
use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Api\Traits\ParameterValuesTrait;
use App\Entity\Core\RenditionDefinition;
use App\Repository\Core\AssetRepository;
use App\Repository\Core\RenditionDefinitionRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class RenditionDefinitionExtension implements QueryCollectionExtensionInterface
{
    use ParameterValuesTrait;
    use SecurityAwareTrait;

    private const int MAX_ASSET_IDS = 100;

    public function __construct(
        private readonly ObjectMapping $objectMapping,
        private readonly RenditionDefinitionRepository $renditionDefinitionRepository,
        private readonly AssetPolicyManager $assetPolicyManager,
        private readonly AssetRepository $assetRepository,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->addWhere($queryBuilder, $resourceClass, $operation);
    }

    private function addWhere(QueryBuilder $queryBuilder, string $resourceClass, ?Operation $operation): void
    {
        if (RenditionDefinition::class !== $resourceClass) {
            return;
        }

        if (!$this->isGranted(AbstractVoter::LIST, new RenditionDefinition())) {
            $user = $this->security->getUser();
            $userId = $user instanceof JwtUser ? $user->getId() : null;
            $groupIds = $user instanceof JwtUser ? $user->getGroups() : [];

            $this->renditionDefinitionRepository->addAclConditions($queryBuilder, $userId, $groupIds);
        }

        if (null === $operation) {
            return;
        }

        $hidden = $this->getHiddenDefinitionIds($operation);
        if (!empty($hidden)) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->notIn(
                    $queryBuilder->getRootAliases()[0].'.id',
                    ':hiddenRenditionDefinitions'
                )
            );
            $queryBuilder->setParameter('hiddenRenditionDefinitions', $hidden);
        }
    }

    /**
     * The definitions the asset policies hide on every given asset of their workspace: a definition
     * still delivered for one of the assets stays listed. A definition of a workspace no given asset
     * belongs to is never hidden.
     *
     * @return string[]
     */
    private function getHiddenDefinitionIds(Operation $operation): array
    {
        $assetIds = self::getParameterIds($operation, 'assetIds');
        $assetId = self::getParameterValue($operation, 'assetId');
        if (null !== $assetId && '' !== $assetId) {
            $assetIds[] = UuidUtil::assertValid($assetId, 'assetId');
        }
        $assetIds = array_values(array_unique($assetIds));
        if (empty($assetIds)) {
            return [];
        }
        if (\count($assetIds) > self::MAX_ASSET_IDS) {
            throw new BadRequestHttpException(sprintf('At most %d assets can be given', self::MAX_ASSET_IDS));
        }

        $assets = $this->assetRepository->findByIds($assetIds);
        // An unknown asset and an unreadable one answer the same, so that the response tells nothing about its existence
        if (\count($assets) !== \count($assetIds)) {
            throw new NotFoundHttpException('Asset not found');
        }
        $this->attributeFilterChecker->preloadForCurrentUser($assets);

        /** @var array<string, string[]> $hiddenByWorkspace */
        $hiddenByWorkspace = [];
        foreach ($assets as $asset) {
            if (!$this->isGranted(AbstractVoter::READ, $asset)) {
                throw new NotFoundHttpException('Asset not found');
            }

            $hidden = $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredRenditions();
            $workspaceId = $asset->getWorkspaceId();
            $hiddenByWorkspace[$workspaceId] = \array_key_exists($workspaceId, $hiddenByWorkspace)
                ? array_values(array_intersect($hiddenByWorkspace[$workspaceId], $hidden))
                : $hidden;
        }

        return array_values(array_unique(array_merge(...array_values($hiddenByWorkspace))));
    }
}
