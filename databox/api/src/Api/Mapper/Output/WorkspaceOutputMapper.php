<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Api\Model\Output\WorkspaceOutput;
use App\Api\Model\Output\WorkspaceTermsOutput;
use App\Api\Traits\UserLocaleTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\TermsVersion;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\AssetContainerVoterInterface;
use App\Security\Voter\WorkspaceVoter;
use App\Service\Asset\FileUrlResolver;
use App\Service\Workspace\LogoManager;
use App\Service\Workspace\TermsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\Cache\CacheInterface;

#[AsTaggedItem(index: WorkspaceOutput::class)]
class WorkspaceOutputMapper implements OutputMapperInterface
{
    use SecurityAwareTrait;
    use GroupsHelperTrait;
    use UserLocaleTrait;
    use UserOutputTrait;

    private CacheInterface $capCache;

    public function __construct(
        TemporaryCacheFactory $cacheFactory,
        private readonly TermsManager $termsManager,
        private readonly LogoManager $logoManager,
        private readonly FileUrlResolver $fileUrlResolver,
        private readonly EntityManagerInterface $em,
    ) {
        $this->capCache = $cacheFactory->createCache();
    }

    public function supports(object $data): bool
    {
        return $data instanceof Workspace;
    }

    /**
     * @param Workspace $data
     */
    public function map(object $data, array $context = []): object
    {
        $output = new WorkspaceOutput();
        $output->setId($data->getId());
        $output->setName($data->getName());
        $output->displayName = $data->getTranslatedField(Workspace::TR_FIELD_NAME, $this->getPreferredLocales($data), $data->getName());
        $output->setSlug($data->getSlug());
        $output->setEnabledLocales($data->getEnabledLocales());
        $output->setPublic($data->isPublic());
        $output->setCreatedAt($data->getCreatedAt());
        $output->ownerId = $data->getOwnerId();

        $currentTerms = null;
        if ($this->hasGroup([
            Workspace::GROUP_READ,
        ], $context)) {
            $output->setLocaleFallbacks($data->getLocaleFallbacks());
            $output->trashRetentionDelay = $data->getTrashRetentionDelay();
            $output->attributeHistoryEnabled = $data->isAttributeHistoryEnabled();
            $output->attributeHistoryRetentionDelay = $data->getAttributeHistoryRetentionDelay();
            $output->assetDefaultStatus = $data->getAssetDefaultStatus();
            $output->fileAnalysisRequired = $data->isFileAnalysisRequired();
            $output->discussionMode = $data->getDiscussionMode();
            $output->exportFileNameTemplate = $data->getExportFileNameTemplate();
            $output->translations = $data->getTranslations();
            $output->owner = $this->transformUser($data->getOwnerId());

            $currentTerms = $this->termsManager->getCurrentTerms($data);
            if (null !== $currentTerms) {
                $userId = $this->getUser()?->getId();
                $output->terms = new WorkspaceTermsOutput(
                    $currentTerms->getTranslatedField(TermsVersion::TR_FIELD_TEXT, $this->getPreferredLocales($data), $currentTerms->getText()) ?: null,
                    $currentTerms->getVersion(),
                    null !== $userId ? $this->termsManager->hasSigned($currentTerms, $userId) : null,
                    $data->isAttachTermsToExports(),
                    $currentTerms->hasFile() ? $this->fileUrlResolver->resolveUrl($currentTerms->getFile()) : null,
                    $currentTerms->getText() ?: null,
                    $currentTerms->getFieldTranslations(TermsVersion::TR_FIELD_TEXT) ?: null,
                );
            }
        }

        $output->logo = $this->logoManager->resolveLogoUrl($data);

        if ($this->hasGroup([
            Workspace::GROUP_LIST,
            Workspace::GROUP_READ,
            Asset::GROUP_LIST,
        ], $context)) {
            $output->similarity = $this->capCache->get('w.sim.'.$data->getId(), fn (): bool => null !== $this->em
                ->getRepository(WorkspaceIntegration::class)
                ->findOneBy([
                    'workspace' => $data->getId(),
                    'integration' => SimilarityIntegration::getName(),
                    'enabled' => true,
                ]));
        }

        $userId = $this->getUser()?->getId();
        if (null !== $userId && $data->getOwnerId() !== $userId) {
            // The workspace is mapped once per asset of a list
            $output->termsUnsigned = $this->capCache->get('w.terms.'.$data->getId().$this->getUserCacheId(), function () use ($data, $userId, $currentTerms): bool {
                $currentTerms ??= $this->termsManager->getCurrentTerms($data);

                return null !== $currentTerms && !$this->termsManager->hasSigned($currentTerms, $userId);
            });
        } else {
            $output->termsUnsigned = false;
        }

        if ($this->hasGroup([
            Collection::GROUP_LIST,
            Workspace::GROUP_LIST,
        ], $context)) {
            $k = 'w.'.$data->getId().$this->getUserCacheId();
            $output->setCapabilities($this->capCache->get($k, fn (): array => [
                'createAsset' => $this->isGranted(AssetContainerVoterInterface::ASSET_CREATE, $data),
                'createCollection' => $this->isGranted(WorkspaceVoter::CREATE_COLLECTION, $data),
                'edit' => $this->isGranted(AbstractVoter::EDIT, $data),
                'delete' => $this->isGranted(AbstractVoter::DELETE, $data),
                'editPermissions' => $this->isGranted(AbstractVoter::EDIT_PERMISSIONS, $data),
            ]));
        }

        return $output;
    }
}
