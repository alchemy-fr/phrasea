<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use App\Automation\Export\ExportPathTemplate;
use App\Entity\Core\DiscussionModeEnum;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class WorkspaceInput extends AbstractOwnerIdInput
{
    public ?string $name = null;
    public ?string $slug = null;

    #[Assert\Range(min: 0, max: 365 * 2)]
    public int|string|null $trashRetentionDelay = null;

    /**
     * Whether the attribute changes are versioned. Turning it off deletes the versions already recorded.
     */
    public ?bool $attributeHistoryEnabled = null;

    /**
     * Number of days the attribute versions are kept, 0 for no limit.
     */
    #[Assert\Range(min: 0, max: 3650)]
    public int|string|null $attributeHistoryRetentionDelay = null;

    public ?bool $public = null;
    /**
     * @var string[]|null
     */
    public ?array $enabledLocales = null;
    /**
     * @var string[]|null
     */
    public ?array $localeFallbacks = null;
    public ?int $assetDefaultStatus = null;
    public ?bool $fileAnalysisRequired = null;
    public ?DiscussionModeEnum $discussionMode = null;
    /**
     * @var array<string, array<string, string|null>>|null
     */
    public ?array $translations = null;

    /**
     * Terms & Conditions text. An empty string clears the terms
     * (a new empty version is recorded to keep signature history).
     * A PDF can be provided instead through POST /workspaces/{id}/terms
     * (multipart) and takes precedence over the text.
     */
    public ?string $terms = null;

    /**
     * Terms & Conditions text translations, indexed by locale
     * (e.g. {"fr": "...", "de": "..."}). Null = untouched.
     *
     * @var array<string, string>|null
     */
    public ?array $termsTranslations = null;

    public ?bool $attachTermsToExports = null;

    /**
     * The path of the rendition files in the export archives (see ExportPathTemplate).
     * Null = untouched, an empty string restores the default one.
     */
    public ?string $exportFileNameTemplate = null;

    #[Assert\Callback]
    public function validateExportFileNameTemplate(ExecutionContextInterface $context): void
    {
        if (null === $this->exportFileNameTemplate || '' === trim($this->exportFileNameTemplate)) {
            return;
        }

        if (null !== $error = ExportPathTemplate::validateArchive(trim($this->exportFileNameTemplate))) {
            $context->buildViolation($error)
                ->atPath('exportFileNameTemplate')
                ->addViolation();
        }
    }
}
