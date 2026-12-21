<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\NotifierBundle\Manager\SubscriptionManager;
use App\Api\Model\Output\AssetOutput;
use App\Api\Model\Output\ResolveEntitiesOutput;
use App\Api\Provider\ShareReadProvider;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\Attribute;
use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAsset;
use App\Entity\Core\DiscussionModeEnum;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use App\Repository\Core\AssetRenditionRepository;
use App\Security\ClientUrlHelper;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\AssetVoter;
use App\Serializer\Normalizer\ShareNormalizer;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\Attribute\AttributesResolver;
use App\Service\Asset\StoryRenditionPreference;
use App\Service\Discussion\DiscussionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsTaggedItem(index: AssetOutput::class)]
class AssetOutputMapper implements OutputMapperInterface
{
    use SecurityAwareTrait;
    use UserOutputTrait;
    use GroupsHelperTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributesResolver $attributesResolver,
        private readonly AssetNameResolver $assetNameResolver,
        private readonly DiscussionManager $discussionManager,
        private readonly SubscriptionManager $subscriptionManager,
        #[Autowire(env: 'API_ASSET_OWNER_PROPERTY_REQUIRED_ROLE')]
        private readonly string $ownerPropertyRequiredRole,
        private readonly ClientUrlHelper $clientUrlHelper,
        private readonly AssetPolicyManager $assetPolicyManager,
    ) {
    }

    public function supports(object $data): bool
    {
        return $data instanceof Asset;
    }

    /**
     * @param Asset $data
     */
    public function map(object $data, array $context = []): object
    {
        $output = new AssetOutput();
        $output->setId($data->getId());

        if ($this->hasGroup(BasketAsset::GROUP_LIST, $context)) {
            if (!$this->isGranted(AbstractVoter::READ, $data)) {
                return $output;
            }
        }

        $user = $this->getUser();

        $output->setExtraMetadata($data->getExtraMetadata());
        $output->deleted = $data->isDeleted();
        $output->trackingId = $data->getTrackingId();
        $output->externalId = $data->getExternalId();
        $output->resolvedTrackingId = $data->getResolvedTrackingId();
        $output->status = $data->getStatus();
        $output->roi = $data->getMediaClip()?->toArray();
        $output->setCreatedAt($data->getCreatedAt());
        $output->setUpdatedAt($data->getUpdatedAt());
        $output->editedAt = $data->getEditedAt();
        $output->attributesEditedAt = $data->getAttributesEditedAt();

        // Full representation (list/read/share…) vs. the story-only context,
        // where an embedded story asset only exposes its name.
        $fullOutput = $this->hasGroup([
            Asset::GROUP_LIST,
            Share::GROUP_READ,
            Share::GROUP_PUBLIC_READ,
            ResolveEntitiesOutput::GROUP_READ,
        ], $context);

        if ($fullOutput || $this->hasGroup(Asset::GROUP_STORY, $context)) {
            $attributesIndex = $data->attributesIndex ?? $this->attributesResolver->resolveAssetAttributes($data, true);
            $highlights = $data->getElasticHighlights();

            if ($fullOutput) {
                // The index already leaves out the definitions hidden by the asset policies
                $attributes = $attributesIndex->getFlattenAttributes();

                if (!empty($highlights)) {
                    $this->attributesResolver->assignHighlight($attributes, $highlights);
                }
                $output->setAttributes($attributes);
            }

            $nameAttribute = $this->assetNameResolver->resolveName($data, $attributesIndex);
            if ($nameAttribute instanceof Attribute) {
                $output->setName($nameAttribute->getValue());
                $output->setNameHighlight($nameAttribute->getHighlight());
            } else {
                $output->setName($nameAttribute);
                if (isset($highlights['name'])) {
                    $output->setNameHighlight(reset($highlights['name']));
                }
            }

            $output->setGroupValue($data->groupValue);
        }

        if ($fullOutput) {
            $output->setPrivacy($data->getPrivacy());
            $output->setWorkspace($data->getWorkspace());

            /** @var AssetRenditionRepository $renditionRepository */
            $renditionRepository = $this->em->getRepository(AssetRendition::class);
            $renditions = $renditionRepository->getCachedAssetRenditions($data->getId(), [
                AssetRenditionRepository::OPT_USED_AS => true,
                AssetRenditionRepository::OPT_EXCLUDE_DEFINITIONS => $this->assetPolicyManager->getPolicyApplicationFilter($data)->getFilteredRenditions(),
            ]);

            // A share link is opened with its token by viewers who may not read the asset
            $sharedPublicly = $this->hasGroup(Share::GROUP_PUBLIC_READ, $context);
            $shareId = $sharedPublicly ? $context[ShareNormalizer::CONTEXT_SHARE_ID] ?? null : null;
            $share = null !== $shareId ? $this->em->find(Share::class, $shareId) : null;
            foreach (RenditionDefinition::BUILT_IN_RENDITIONS as $type) {
                $candidates = StoryRenditionPreference::sort($data, $type, $renditions);
                if (null !== $file = $this->getRenditionUsedAsType($candidates, $type, $sharedPublicly, $share)) {
                    $output->{'set'.ucfirst($type)}($file);
                }
            }

            $output->webUrl = $this->clientUrlHelper->generateAssetUrl($data);

            $referenceCollection = $data->getReferenceCollection();
            if (null !== $referenceCollection && $this->isGranted(AbstractVoter::READ, $referenceCollection)) {
                $output->referenceCollection = $referenceCollection;
            }

            $output->setCollections($data->getCollections()->map(function (CollectionAsset $collectionAsset,
            ): Collection {
                $collection = $collectionAsset->getCollection();
                $collection->setRelationExtraMetadata($collectionAsset->getExtraMetadata());

                return $collection;
            })
                ->filter(fn (Collection $collection): bool => !$collection->isDeleted() && $this->isGranted(AbstractVoter::READ, $collection))
                ->getValues());

            $output->storyCollection = $data->getStoryCollection();
        }

        // The admins, granted everything, do not see a disabled discussion either
        $readDiscussion = $this->hasGroup([Asset::GROUP_READ], $context)
            && DiscussionModeEnum::Disabled !== $data->getWorkspace()?->getDiscussionMode()
            && $this->isGranted(AssetVoter::DISCUSSION_READ, $data);

        if ($this->hasGroup([Asset::GROUP_LIST], $context)) {
            $editAttributes = $this->isGranted(AssetVoter::EDIT_ATTRIBUTES, $data);
            $capabilities = [
                'edit' => $this->isGranted(AbstractVoter::EDIT, $data),
                'editAttributes' => $editAttributes,
                'attributeHistory' => $editAttributes && true === $data->getWorkspace()?->isAttributeHistoryEnabled(),
                'share' => $this->isGranted(AssetVoter::SHARE, $data),
                'delete' => $this->isGranted(AbstractVoter::DELETE, $data),
            ];

            if (AssetStatusEnum::Quarantined === $data->getStatus()) {
                $capabilities['bypassQuarantine'] = $this->isGranted(AssetVoter::QUARANTINE_BYPASS, $data);
            }

            if ($this->hasGroup([Asset::GROUP_READ], $context)) {
                $capabilities['editPermissions'] = $this->isGranted(AbstractVoter::EDIT_PERMISSIONS, $data);
                $capabilities['readDiscussion'] = $readDiscussion;
                $capabilities['postDiscussion'] = $readDiscussion && $this->isGranted(AssetVoter::DISCUSSION_POST, $data);
            }

            $output->setCapabilities($capabilities);

            if (empty($this->ownerPropertyRequiredRole) || $this->hasRole($this->ownerPropertyRequiredRole)) {
                $output->owner = $this->transformUser($data->getOwnerId());
            }

            $output->threadKey = $this->discussionManager->getObjectKey($data);
        }

        if ($this->hasGroup([Asset::GROUP_READ], $context)) {
            if ($user instanceof JwtUser) {
                $output->topicSubscriptions = $this->subscriptionManager->getSubscribedEvents(
                    $user->getId(),
                    $data->getObjectType(),
                    $data->getId(),
                );
            }

            $output->thread = $readDiscussion ? $this->discussionManager->getThreadOfObject($data) : null;
            $output->attachments = array_filter($data->getAttachments()->getValues(), fn (AssetAttachment $attachment): bool => !$attachment->getAsset()->isDeleted() && $this->isGranted(AbstractVoter::READ, $attachment->getAsset()));
        }

        return $output;
    }

    /**
     * @param AssetRendition[] $assetRenditions
     * @param Share|null       $share           The link the asset is shared publicly from; unknown: no rendition at all
     */
    private function getRenditionUsedAsType(
        array $assetRenditions,
        string $type,
        bool $sharedPublicly,
        ?Share $share,
    ): ?AssetRendition {
        foreach ($assetRenditions as $rendition) {
            if ($rendition->getDefinition()?->{'isUseAs'.ucfirst($type)}()) {
                // Return the first viewable sub def for user (or for the share link)
                $viewable = $sharedPublicly
                    ? null !== $share && ShareReadProvider::isRenditionShared($share, $rendition)
                    : $this->isGranted(AbstractVoter::READ, $rendition);
                if ($viewable) {
                    return $rendition;
                }
            }
        }

        return null;
    }
}
