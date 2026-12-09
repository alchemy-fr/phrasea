<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\BatchAttributeManager;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Integration\AbstractIntegrationAction;
use App\Integration\IfActionInterface;
use App\Integration\IntegrationConfig;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Service\Asset\FileFetcher;

final class TextExtractionAction extends AbstractIntegrationAction implements IfActionInterface
{
    /** Seconds given to Tika besides the OCR (download of the request, parsing) */
    private const int BASE_DURATION = 300;

    public function __construct(
        private readonly FileFetcher $fileFetcher,
        private readonly TikaClient $tikaClient,
        private readonly PdfPageLimiter $pdfPageLimiter,
        private readonly BatchAttributeManager $batchAttributeManager,
        private readonly AttributeDefinitionRepository $attributeDefinitionRepository,
    ) {
    }

    protected function doHandle(RunContext $context): void
    {
        $asset = $this->getAsset($context);
        $config = $this->getIntegrationConfig($context);
        $source = $asset->getSource();
        if (null === $source || null !== $this->getSkipReason($asset)) {
            return;
        }

        $type = $source->getType();
        $isImage = TextExtractionSupportedTypes::isImage($type);
        if ($isImage && !$config['ocrImages']) {
            return;
        }

        $path = $this->fileFetcher->getFile($source);
        $pages = 1;
        $truncatedPdf = null;
        if (TextExtractionSupportedTypes::isPdf($type)) {
            $maxPages = (int) $config['maxPages'];
            $count = $this->pdfPageLimiter->countPages($path);
            $truncatedPdf = $this->pdfPageLimiter->limit($path, $maxPages, $count);
            $pages = min($count ?? $maxPages, $maxPages);
        }

        try {
            // The embedded resources of a document (its images) are not parsed: only the PDF pages
            // and the images themselves are recognized
            $ocr = $isImage || TikaOptions::PDF_OCR_NONE !== $config['pdfOcrStrategy'];
            $result = $this->tikaClient->extract($truncatedPdf ?? $path, $type, new TikaOptions(
                languages: array_values($config['languages']),
                ocr: $ocr,
                pdfOcrStrategy: $config['pdfOcrStrategy'],
                maxLength: (int) $config['maxLength'],
                ocrTimeout: (int) $config['ocrTimeout'],
                duration: self::BASE_DURATION + ($ocr ? (int) $config['ocrTimeout'] * max(1, $pages) : 0),
            ));
        } finally {
            if (null !== $truncatedPdf) {
                @unlink($truncatedPdf);
            }
        }

        // A file Tika cannot read leaves the attribute as it is
        if (null === $result) {
            return;
        }

        $this->writeValue($asset, $config, self::normalizeText($result->text));

        // For dev flow
        $this->em->getUnitOfWork()->removeFromIdentityMap($asset);
    }

    /**
     * An empty text removes the value previously extracted.
     */
    private function writeValue(Asset $asset, IntegrationConfig $config, string $text): void
    {
        $definition = $this->attributeDefinitionRepository->getAttributeDefinitionBySlug($asset->getWorkspaceId(), (string) $config['attribute']);
        $locale = $definition?->isTranslatable() ? $config['locale'] : null;

        $input = new AssetAttributeBatchUpdateInput();

        $delete = $this->createActionInput($config);
        $delete->action = BatchAttributeManager::ACTION_DELETE;
        $input->actions[] = $delete;

        if ('' !== $text) {
            $set = $this->createActionInput($config);
            $set->action = BatchAttributeManager::ACTION_SET;
            $set->locale = $locale;
            $set->value = $text;
            $input->actions[] = $set;
        }

        $this->batchAttributeManager->handleBatch(
            $asset->getWorkspaceId(),
            [$asset->getId()],
            $input,
            null,
        );
    }

    private function createActionInput(IntegrationConfig $config): AttributeActionInput
    {
        $i = new AttributeActionInput();
        $i->name = $config['attribute'];
        $i->origin = Attribute::ORIGIN_LABELS[Attribute::ORIGIN_MACHINE];
        $i->originVendor = TextExtractionIntegration::NAME;
        $i->originVendorContext = 'v'.TextExtractionIntegration::VERSION;

        return $i;
    }

    /**
     * Trims the text and its lines, and keeps one empty line at most between paragraphs.
     */
    public static function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[^\S\n]+$/mu', '', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    #[\Override]
    protected function getSkipReason(Asset $asset): ?string
    {
        if (null === $asset->getSource()) {
            return self::SKIP_NO_SOURCE;
        }

        $type = $asset->getSource()->getType();
        if (!TextExtractionSupportedTypes::isDocument($type) && !TextExtractionSupportedTypes::isImage($type)) {
            return sprintf('Source file type "%s" has no text to extract', $type);
        }

        return $this->fileFetcher->isFetchable($asset->getSource()) ? null : self::SKIP_PRIVATE_SOURCE;
    }

    #[\Override]
    protected function getJobSkipReason(Asset $asset, JobExecutionContext $context): ?string
    {
        if (null !== $reason = $this->getSkipReason($asset)) {
            return $reason;
        }

        $type = $asset->getSource()?->getType();
        if (TextExtractionSupportedTypes::isImage($type) && !$this->getIntegrationConfig($context)['ocrImages']) {
            return sprintf('Source file type "%s" is an image and the OCR of the images is disabled', $type);
        }

        return null;
    }
}
