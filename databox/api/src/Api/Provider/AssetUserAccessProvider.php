<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Mapper\Output\UserOutputTrait;
use App\Api\Model\Output\Audit\AssetUserAccessOutput;
use App\Api\Traits\ParameterValuesTrait;
use App\Automation\Exception\AutomationOwnerUnavailableException;
use App\Automation\UserContextSwitcher;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Repository\Core\AssetRepository;
use App\Security\AssetAttributeFilterChecker;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\AssetVoter;
use App\Security\Voter\WorkspaceVoter;
use App\Service\Asset\Audit\AssetAccessExplainer;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * What another user may do on an asset, voted as if they were signed in, for the users managing its permissions.
 *
 * @implements ProviderInterface<AssetUserAccessOutput>
 */
final class AssetUserAccessProvider implements ProviderInterface
{
    use ParameterValuesTrait;
    use SecurityAwareTrait;
    use UserOutputTrait;

    private const array PERMISSIONS = [
        AssetAccessExplainer::VIEW => AbstractVoter::READ,
        AssetAccessExplainer::EDIT_ATTRIBUTES => AssetVoter::EDIT_ATTRIBUTES,
        AssetAccessExplainer::EDIT => AbstractVoter::EDIT,
        AssetAccessExplainer::SHARE => AssetVoter::SHARE,
        AssetAccessExplainer::DELETE => AbstractVoter::DELETE,
        AssetAccessExplainer::EDIT_PERMISSIONS => AbstractVoter::EDIT_PERMISSIONS,
    ];

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly UserContextSwitcher $userContextSwitcher,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AssetUserAccessOutput
    {
        $asset = $this->assetRepository->find((string) $uriVariables['id']);
        if (!$asset instanceof Asset) {
            return null;
        }
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT_PERMISSIONS, $asset);

        $userId = self::getParameterId($operation, 'userId');
        if (null === $userId) {
            throw new BadRequestHttpException('Missing "userId" parameter');
        }

        $output = new AssetUserAccessOutput();
        $output->user = $this->transformUser($userId);

        try {
            $this->userContextSwitcher->runAs($userId, function (JwtUser $user) use ($asset, $output): void {
                $output->admin = $this->isAdmin();
                $output->permissions = array_map(fn (string $attribute): bool => $this->isGranted($attribute, $asset), self::PERMISSIONS);
                if (!$output->permissions[AssetAccessExplainer::VIEW]) {
                    $output->denials = $this->getDenials($asset, $user);
                }
            });
        } catch (AutomationOwnerUnavailableException) {
            $output->available = false;
        }

        return $output;
    }

    /**
     * @return non-empty-list<string>
     */
    private function getDenials(Asset $asset, JwtUser $user): array
    {
        $workspace = $asset->getWorkspace();

        $denials = [];
        if (!$this->isGranted(WorkspaceVoter::READ_NO_TERMS, $workspace)) {
            $denials[] = AssetUserAccessOutput::DENIAL_WORKSPACE;
        } elseif (!$this->isGranted(AbstractVoter::READ, $workspace)) {
            $denials[] = AssetUserAccessOutput::DENIAL_TERMS;
        }
        if (!$this->attributeFilterChecker->isReadable($asset, $user->getId(), $user->getGroups())) {
            $denials[] = AssetUserAccessOutput::DENIAL_ATTRIBUTE_FILTER;
        }
        if ([] !== $denials) {
            // Each of them refuses every permission on the asset: the votes below would tell nothing more
            return $denials;
        }

        if ($asset->isDeleted() && !$this->isGranted(AbstractVoter::DELETE, $asset)) {
            $denials[] = AssetUserAccessOutput::DENIAL_DELETED;
        }
        if (AssetStatusEnum::Accepted !== $asset->getStatus() && !$this->isGranted(AssetVoter::QUARANTINE, $asset)) {
            $denials[] = AssetUserAccessOutput::DENIAL_QUARANTINE;
        }

        return [] !== $denials ? $denials : [AssetUserAccessOutput::DENIAL_NO_GRANT];
    }
}
