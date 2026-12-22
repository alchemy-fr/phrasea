<?php

declare(strict_types=1);

namespace App\Service\Asset\Audit;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Api\Mapper\Output\UserOutputTrait;
use App\Api\Model\Output\Audit\AssetAuditBasketOutput;
use App\Api\Model\Output\Audit\AssetAuditOutput;
use App\Api\Model\Output\Audit\AssetAuditPublicationOutput;
use App\Api\Model\Output\Audit\AssetAuditShareOutput;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\IntegrationManager;
use App\Integration\Phrasea\Expose\ExposeIntegration;
use App\Repository\Basket\BasketRepository;
use App\Repository\Core\ShareRepository;
use App\Repository\Integration\IntegrationDataRepository;
use App\Security\ClientUrlHelper;
use App\Security\Voter\AbstractVoter;
use App\Service\User\UserPreloader;
use Arthem\ObjectReferenceBundle\Mapper\ObjectMapper;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where an asset is distributed: its share links, the baskets holding it and the Expose publications
 * synchronized with these baskets.
 *
 * The publications made by an automation, and those left online once their synchronization is stopped,
 * are not recorded in Databox: they are unknown here.
 */
final class AssetDistributionResolver
{
    use SecurityAwareTrait;
    use UserOutputTrait;

    public function __construct(
        private readonly ShareRepository $shareRepository,
        private readonly BasketRepository $basketRepository,
        private readonly IntegrationDataRepository $integrationDataRepository,
        private readonly IntegrationManager $integrationManager,
        private readonly ObjectMapper $objectMapper,
        private readonly ClientUrlHelper $clientUrlHelper,
        private readonly UserPreloader $userPreloader,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The share links holding the asset the current user may read.
     *
     * @return Share[]
     */
    public function getReadableShares(Asset $asset): array
    {
        return array_values(array_filter(
            $this->shareRepository->getSharesOfAssets([$asset->getId()]),
            fn (Share $share): bool => $this->isGranted(AbstractVoter::READ, $share),
        ));
    }

    public function resolve(Asset $asset, AssetAuditOutput $output): void
    {
        $shares = $this->shareRepository->getSharesOfAssets([$asset->getId()]);

        /** @var array<string, non-empty-list<BasketAsset>> $itemsByBasket */
        $itemsByBasket = [];
        foreach ($this->basketRepository->getItemsOfAsset($asset->getId()) as $item) {
            $itemsByBasket[$item->getBasket()->getId()][] = $item;
        }

        $publications = $this->integrationDataRepository->findOfObjects(
            ExposeIntegration::NAME,
            $this->objectMapper->getObjectKey(Basket::class),
            array_map(strval(...), array_keys($itemsByBasket)),
            ExposeIntegration::DATA_PUBLICATION_ID,
        );

        /** @var array<string, non-empty-list<BasketAsset>> $readableItems */
        $readableItems = array_filter(
            $itemsByBasket,
            fn (array $items): bool => $this->isGranted(AbstractVoter::READ, $items[0]->getBasket()),
        );

        $this->userPreloader->preload([
            ...array_map(static fn (Share $share): ?string => $share->getOwnerId(), $shares),
            ...array_values(array_map(static fn (array $items): ?string => $items[0]->getBasket()->getOwnerId(), $readableItems)),
            ...array_map(static fn (IntegrationData $data): ?string => $data->getUserId(), $publications),
        ]);

        $baskets = array_map($this->createBasket(...), $readableItems);

        $output->shares = array_map(fn (Share $share): AssetAuditShareOutput => $this->createShare($share, $asset), $shares);
        $output->baskets = array_values($baskets);
        $output->hiddenBasketCount = count($itemsByBasket) - count($readableItems);
        $output->publications = array_map(fn (IntegrationData $data): AssetAuditPublicationOutput => $this->createPublication(
            $data,
            $asset,
            $itemsByBasket[$data->getObjectId()],
            $baskets[$data->getObjectId()] ?? null,
        ), $publications);
    }

    private function createShare(Share $share, Asset $asset): AssetAuditShareOutput
    {
        $output = new AssetAuditShareOutput();
        $output->id = $share->getId();
        $output->name = $share->getName();
        $output->owner = $this->transformUser($share->getOwnerId());
        $output->createdAt = $share->getCreatedAt();
        $output->startsAt = $share->getStartsAt();
        $output->expiresAt = $share->getExpiresAt();
        $output->hasPassword = $share->getHasPassword();
        $output->assetCount = $share->getAssets()->count();
        $output->renditionDefinitions = array_map(
            static fn (RenditionDefinition $definition): string => (string) $definition->getName(),
            $share->getRenditionDefinitions()->getValues(),
        );
        $output->renditionsRestricted = $share->isRenditionsRestricted();
        $output->status = self::getShareStatus($share);
        $output->delivered = in_array($asset, $share->getDeliverableAssets(), true);
        if ($this->isGranted(AbstractVoter::READ, $share)) {
            $output->url = $this->clientUrlHelper->generateShareUrl($share);
        }

        return $output;
    }

    /**
     * As ShareAccessManager opens the link.
     */
    private static function getShareStatus(Share $share): string
    {
        $now = new \DateTimeImmutable();

        return match (true) {
            !$share->isEnabled() => AssetAuditShareOutput::STATUS_DISABLED,
            null !== $share->getExpiresAt() && $share->getExpiresAt() < $now => AssetAuditShareOutput::STATUS_EXPIRED,
            null !== $share->getStartsAt() && $share->getStartsAt() > $now => AssetAuditShareOutput::STATUS_NOT_STARTED,
            default => AssetAuditShareOutput::STATUS_ACTIVE,
        };
    }

    /**
     * @param non-empty-list<BasketAsset> $items the items of the asset, the first added first
     */
    private function createBasket(array $items): AssetAuditBasketOutput
    {
        $basket = $items[0]->getBasket();

        $output = new AssetAuditBasketOutput();
        $output->id = $basket->getId();
        $output->name = $basket->hasName() ? (string) $basket->getName() : $this->translator->trans(Basket::DEFAULT_NAME_KEY);
        $output->owner = $this->transformUser($basket->getOwnerId());
        $output->archived = $basket->isArchived();
        $output->addedAt = $items[0]->getCreatedAt();

        return $output;
    }

    /**
     * @param non-empty-list<BasketAsset> $items the items of the asset in the synchronized basket
     */
    private function createPublication(IntegrationData $data, Asset $asset, array $items, ?AssetAuditBasketOutput $basket): AssetAuditPublicationOutput
    {
        $publication = ExposeIntegration::readPublicationData($data);

        $output = new AssetAuditPublicationOutput();
        $output->id = $publication['id'];
        $output->title = $publication['title'];
        $output->url = $this->getPublicationUrl($data->getIntegration(), $publication['id']);
        $output->user = $this->transformUser($data->getUserId());
        $output->createdAt = $data->getCreatedAt();
        $output->basket = $basket;
        [$output->state, $output->reason] = self::getPublicationState($publication, $asset, $items);

        return $output;
    }

    /**
     * @param array{skipped: list<array<string, mixed>>, skippedTotal: int, ...} $publication
     * @param non-empty-list<BasketAsset>                                        $items
     *
     * @return array{0: string, 1: string|null} the state, and the reason of a refusal
     */
    private static function getPublicationState(array $publication, Asset $asset, array $items): array
    {
        $reasons = [];
        foreach ($publication['skipped'] as $skipped) {
            if (is_string($skipped['basketAssetId'] ?? null)) {
                $reasons[$skipped['basketAssetId']] = $skipped['reason'] ?? null;
            }
        }
        $skippedItems = array_filter($items, static fn (BasketAsset $item): bool => array_key_exists($item->getId(), $reasons));

        if (count($skippedItems) === count($items)) {
            $reason = $reasons[$items[0]->getId()];

            return [AssetAuditPublicationOutput::STATE_REFUSED, is_string($reason) ? $reason : null];
        }

        if (null === $asset->getSource()) {
            return [AssetAuditPublicationOutput::STATE_NOT_PUBLISHED, null];
        }

        // The recorded list is truncated: the other items may be among those left out
        if ($publication['skippedTotal'] > count($publication['skipped'])) {
            return [AssetAuditPublicationOutput::STATE_UNKNOWN, null];
        }

        return [AssetAuditPublicationOutput::STATE_PUBLISHED, null];
    }

    private function getPublicationUrl(?WorkspaceIntegration $integration, string $publicationId): ?string
    {
        if (null === $integration) {
            return null;
        }

        try {
            return ExposeIntegration::getPublicationUrl($this->integrationManager->getIntegrationConfiguration($integration), $publicationId);
        } catch (\Throwable $e) {
            $this->logger->warning('Unreadable configuration of an Expose integration: the publication URL is unknown', [
                'exception' => $e,
                'integrationId' => $integration->getId(),
            ]);

            return null;
        }
    }
}
