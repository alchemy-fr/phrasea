<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use App\Api\Provider\ShareReadProvider;
use App\Entity\Core\Share;
use App\Security\Voter\AssetVoter;
use App\Security\Voter\RenditionDefinitionVoter;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProcessorInterface<Share, Share>
 */
class ShareProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;
    use WithOwnerIdProcessorTrait;

    final public const int PASSWORD_MIN_LENGTH = 4;
    final public const int PASSWORD_MAX_LENGTH = 255;

    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private readonly ShareReadProvider $shareReadProvider,
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $decorated,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * @param Share $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Share
    {
        $assets = $data->getAssetsList();
        if (empty($assets)) {
            throw new BadRequestHttpException('A share must contain at least one asset');
        }

        $password = $data->getPlainPassword();
        if (null !== $password) {
            $length = mb_strlen($password);
            if ($length < self::PASSWORD_MIN_LENGTH || $length > self::PASSWORD_MAX_LENGTH) {
                throw new BadRequestHttpException(sprintf('The password must be %d to %d characters long', self::PASSWORD_MIN_LENGTH, self::PASSWORD_MAX_LENGTH));
            }
        }

        $workspaceId = $assets[0]->getWorkspaceId();
        foreach ($assets as $asset) {
            if ($asset->getWorkspaceId() !== $workspaceId) {
                throw new BadRequestHttpException('All shared assets must belong to the same workspace');
            }
        }

        // Only the definitions added by this write are checked, for its author: a
        // policy made private after the selection only stops delivering the
        // renditions it was not granted for (see ShareReadProvider::isRenditionShared()),
        // and a right withdrawn afterwards keeps delivering the granted ones:
        // neither locks the share against further edits.
        $definitions = $data->getRenditionDefinitions();
        $addedDefinitions = $definitions instanceof PersistentCollection ? $definitions->getInsertDiff() : $definitions->toArray();
        foreach ($definitions as $definition) {
            if ($definition->getWorkspace()->getId() !== $workspaceId) {
                throw new BadRequestHttpException(sprintf('Rendition definition "%s" does not belong to the workspace of the shared assets', $definition->getName()));
            }
            if (!in_array($definition, $addedDefinitions, true)) {
                continue;
            }
            if (!$this->isGranted(RenditionDefinitionVoter::SHARE, $definition)) {
                throw new AccessDeniedHttpException(sprintf('You are not allowed to share rendition "%s"', $definition->getName()));
            }
            if (true !== $definition->getPolicy()?->isPublic()) {
                $data->grantRenditionDefinition($definition);
            }
        }
        foreach ($data->getGrantedRenditionDefinitions()->toArray() as $granted) {
            if (!$definitions->contains($granted)) {
                $data->revokeRenditionDefinition($granted);
            }
        }

        // On update, EDIT is granted on the share before the payload is read:
        // the assets it adds must be readable and shareable, as on creation.
        $collection = $data->getAssets();
        $addedAssets = $collection instanceof PersistentCollection ? $collection->getInsertDiff() : $assets;
        foreach ($addedAssets as $asset) {
            if (!$this->isGranted(AssetVoter::READ, $asset) || !$this->isGranted(AssetVoter::SHARE, $asset)) {
                throw new AccessDeniedHttpException(sprintf('You are not allowed to share asset "%s"', $asset->getId()));
            }
        }

        $item = $this->decorated->process($this->processOwnerId($data), $operation, $uriVariables, $context);
        $this->validator->validate($item);

        return $this->shareReadProvider->provideShare($item);
    }
}
