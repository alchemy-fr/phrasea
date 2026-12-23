<?php

declare(strict_types=1);

namespace App\Attribute;

use Alchemy\CoreBundle\Util\LocaleUtil;
use Alchemy\ESBundle\Listener\DeferredIndexListener;
use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Consumer\Handler\Asset\AttributeChanged;
use App\Doctrine\Listener\AuditLogListener;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Model\AuditLogActionEnum;
use App\Repository\Core\AttributeRepository;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Accepts or declines the suggestions of an asset (values waiting for a review, written by an
 * integration): an accepted suggestion becomes a value of the asset, a declined one is kept
 * aside, so that the same value is not suggested again; the asset index only counts it
 * (AttributeInterface::DECLINED_VALUES_FIELD).
 */
final readonly class AttributeSuggestionReviewer
{
    final public const string ACCEPT = 'accept';
    final public const string DECLINE = 'decline';

    final public const array DECISIONS = [
        self::ACCEPT,
        self::DECLINE,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private AttributeRepository $attributeRepository,
        private DeferredIndexListener $deferredIndexListener,
        private PostFlushStack $postFlushStack,
        private AuditLogManager $auditLogManager,
        private AttributeEntriesValidator $entriesValidator,
    ) {
    }

    /**
     * @param Attribute[] $suggestions the suggestions, whose rights were checked by the caller
     * @param string|null $userId      the user or the OAuth client reviewing them
     */
    public function review(array $suggestions, string $decision, ?string $userId): void
    {
        if (!in_array($decision, self::DECISIONS, true)) {
            throw new BadRequestHttpException(sprintf('Invalid decision "%s", allowed ones are: %s', $decision, implode(', ', self::DECISIONS)));
        }
        foreach ($suggestions as $suggestion) {
            if (Attribute::STATUS_REVIEW_PENDING !== $suggestion->getStatus()) {
                throw new BadRequestHttpException(sprintf('Attribute "%s" is not a suggestion waiting for a review', $suggestion->getId()));
            }
        }
        if ([] === $suggestions) {
            return;
        }
        if (self::ACCEPT === $decision) {
            // Before the transaction, which an exception would leave with a closed entity manager
            $this->entriesValidator->validateAcceptedSuggestions($suggestions);
        }

        DeferredIndexListener::disable();
        $tracked = AuditLogListener::$trackAttributes;
        // The decisions are logged as such, not as attribute changes
        AuditLogListener::$trackAttributes = false;
        try {
            // The value stays a machine one, validated by this user (see Attribute::isValidated()); an OAuth client is no user
            $acceptedBy = null !== $userId && Uuid::isValid($userId) ? $userId : null;
            $this->em->wrapInTransaction(function () use ($suggestions, $decision, $userId, $acceptedBy): void {
                $assets = [];
                $entries = [];
                $changedDefinitions = [];
                /** @var array<string, Attribute> $accepted the suggestions accepted by key, for the ones of a same value */
                $accepted = [];

                foreach ($suggestions as $suggestion) {
                    $asset = $suggestion->getAsset();
                    $assets[$asset->getId()] = $asset;
                    $entry = self::createEntry($suggestion);

                    if (self::DECLINE === $decision) {
                        $suggestion->setStatus(Attribute::STATUS_DECLINED);
                    } else {
                        $entry['replaced'] = $this->accept($suggestion, $accepted, $acceptedBy);
                        $changedDefinitions[$asset->getId()][$suggestion->getDefinition()->getId()] = true;
                    }

                    $entries[$asset->getId()][] = $entry;
                }

                $acceptedAssetIds = array_keys($changedDefinitions);
                if ([] !== $acceptedAssetIds) {
                    $this->em->createQueryBuilder()
                        ->update()
                        ->from(Asset::class, 't')
                        ->set('t.attributesEditedAt', ':now')
                        ->andWhere('t.id IN (:ids)')
                        ->setParameter('now', new \DateTimeImmutable())
                        ->setParameter('ids', $acceptedAssetIds)
                        ->getQuery()
                        ->execute();
                }

                $action = self::ACCEPT === $decision ? AuditLogActionEnum::AttributeSuggestionAccepted : AuditLogActionEnum::AttributeSuggestionDeclined;
                foreach ($assets as $assetId => $asset) {
                    $this->attributeRepository->resetAssetCache($asset);
                    // Its values or its declined suggestions changed (see AssetIndexPreloader::getDeclinedValues())
                    $this->deferredIndexListener->scheduleForUpdate($asset);
                    if (isset($changedDefinitions[$assetId])) {
                        // Run its "attributes update" workflows
                        $this->postFlushStack->addBusMessage(new AttributeChanged(
                            array_keys($changedDefinitions[$assetId]),
                            $assetId,
                            $userId,
                        ));
                    }

                    $this->auditLogManager->log($action, $asset, [
                        'suggestions' => $entries[$assetId],
                    ]);
                }

                $this->em->flush();
            });
        } finally {
            AuditLogListener::$trackAttributes = $tracked;
            DeferredIndexListener::enable();
        }
    }

    /**
     * A single-valued suggestion replaces the value of the asset; a multi-valued one is added to
     * them, unless the asset has the value already.
     *
     * @param array<string, Attribute> $accepted
     * @param string|null              $acceptedBy the user accepting it
     *
     * @return string[] the values replaced
     */
    private function accept(Attribute $suggestion, array &$accepted, ?string $acceptedBy): array
    {
        $suggestion->setOriginUserId($acceptedBy);
        $definition = $suggestion->getDefinition();
        $key = $definition->getId().'|'.self::getLocaleKey($suggestion);
        $replaced = [];

        if (!$definition->isMultiple()) {
            foreach ($this->getValues($suggestion) as $value) {
                $replaced[] = $value->getValue();
                $this->em->remove($value);
            }
            // Two suggestions of a same value accepted at once: the last one wins
            if (isset($accepted[$key])) {
                $this->em->remove($accepted[$key]);
            }
            $accepted[$key] = $suggestion;
            $suggestion->setStatus(Attribute::STATUS_VALID);

            return $replaced;
        }

        $valueKey = $key.'|'.$suggestion->getValue();
        $exists = isset($accepted[$valueKey]);
        foreach ($this->getValues($suggestion) as $value) {
            if ($value->getValue() === $suggestion->getValue()) {
                $exists = true;
                break;
            }
        }

        if ($exists) {
            $this->em->remove($suggestion);
        } else {
            $suggestion->setStatus(Attribute::STATUS_VALID);
            $accepted[$valueKey] = $suggestion;
        }

        return $replaced;
    }

    /**
     * The values of the asset the suggestion is for, in its locale.
     *
     * @return Attribute[]
     */
    private function getValues(Attribute $suggestion): array
    {
        $definition = $suggestion->getDefinition();
        $criteria = [
            'asset' => $suggestion->getAsset()->getId(),
            'definition' => $definition->getId(),
            'status' => Attribute::STATUS_VALID,
        ];
        if ($definition->isTranslatable()) {
            $criteria['locale'] = $suggestion->getLocale();
        }

        return $this->attributeRepository->findBy($criteria);
    }

    private static function getLocaleKey(Attribute $attribute): string
    {
        $locale = $attribute->getDefinition()->isTranslatable() ? $attribute->getLocale() : null;

        return null !== $locale && '' !== $locale ? LocaleUtil::normalizeLocale($locale) : '';
    }

    /**
     * @return array{attributeId: string, definitionId: string, definitionName: ?string, locale: ?string, value: ?string, originVendor: ?string, originVendorContext: ?string}
     */
    private static function createEntry(Attribute $suggestion): array
    {
        $definition = $suggestion->getDefinition();

        return [
            'attributeId' => $suggestion->getId(),
            'definitionId' => $definition->getId(),
            'definitionName' => $definition->getName(),
            'locale' => $definition->isTranslatable() ? $suggestion->getLocale() : null,
            'value' => $suggestion->getValue(),
            'originVendor' => $suggestion->getOriginVendor(),
            'originVendorContext' => $suggestion->getOriginVendorContext(),
        ];
    }
}
