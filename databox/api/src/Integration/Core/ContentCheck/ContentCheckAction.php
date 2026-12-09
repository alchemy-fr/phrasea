<?php

declare(strict_types=1);

namespace App\Integration\Core\ContentCheck;

use Alchemy\StorageBundle\Upload\ContentTypeDetector;
use Alchemy\StorageBundle\Upload\ContentTypeMismatchException;
use Alchemy\StorageBundle\Upload\FileValidator;
use Alchemy\StorageBundle\Upload\ValidatedContentType;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\State\JobState;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\File;
use App\Entity\Core\FileAnalysisStateEnum;
use App\File\FileTypeChanger;
use App\Integration\AbstractIntegrationAction;
use App\Service\Asset\FileFetcher;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Checks the content of the asset source file before the integrations that need it:
 * the type detected from the first bytes must belong to the family of the declared
 * type, be allowed (ALLOWED_FILE_TYPES), and not be a forbidden format.
 *
 * A refused file is not served and the asset is quarantined. The job fails,
 * so that the integrations (renditions, analyses…) depending on it never run.
 *
 * With "fixMimeType", a declared type of another family does not refuse the file:
 * the content is checked as if no type was declared, and the type of the file is
 * replaced with the one resolved from its content, with the extension of this type.
 */
class ContentCheckAction extends AbstractIntegrationAction
{
    public function __construct(
        private readonly FileFetcher $fileFetcher,
        private readonly FileValidator $fileValidator,
        private readonly ContentTypeDetector $contentTypeDetector,
    ) {
    }

    protected function doHandle(RunContext $context): void
    {
        $asset = $this->getAsset($context);
        $file = $asset->getSource();
        if (null === $file) {
            $context->setOutput('skipped', 'The asset has no source file.');

            return;
        }
        if (!$this->fileFetcher->isFetchable($file)) {
            // Nothing the platform could read, nothing it could serve or process either
            $context->setOutput('skipped', 'The source file is neither stored nor public: its content cannot be read.');

            return;
        }

        $fixMimeType = (bool) ($this->getIntegrationConfig($context)['fixMimeType'] ?? false);
        $head = $this->fileFetcher->getHead($file, ContentTypeDetector::HEAD_SIZE);

        $validated = null;
        $refusal = null;
        try {
            $file->setDetectedType($this->contentTypeDetector->detectFromBuffer($head));
            $validated = $this->validate($head, $file, $fixMimeType);
        } catch (BadRequestHttpException $e) {
            $refusal = $e->getMessage();
        }

        if (null !== $validated) {
            $context->setOutput('detectedType', $file->getDetectedType());
            if ($fixMimeType && $validated->type !== $file->getType()) {
                FileTypeChanger::changeType($file, $validated->type);
                $context->setOutput('correctedType', $validated->type);
            }
            $this->accept($file, $asset);
        } elseif (FileAnalysisStateEnum::Bypassed === $file->getAnalysisState()) {
            // An admin accepted the file despite its refusal
            $context->setOutput('refusal', $refusal);
        } else {
            $context->setOutput('refusal', $refusal);
            $this->reject($file, $asset, (string) $refusal);
            $context->setEndStatus(JobState::STATUS_FAILURE);
        }

        $this->em->persist($file);
        $this->em->flush();
    }

    /**
     * @throws BadRequestHttpException
     */
    private function validate(string $head, File $file, bool $fixMimeType): ValidatedContentType
    {
        try {
            return $this->fileValidator->validateHead($head, $file->getFileName(), $file->getType());
        } catch (ContentTypeMismatchException $e) {
            if (!$fixMimeType) {
                throw $e;
            }

            // The declared type is wrong: the content alone decides
            return $this->fileValidator->validateHead($head, $file->getFileName(), null);
        }
    }

    private function accept(File $file, Asset $asset): void
    {
        if (!$file->isContentRejected()) {
            return;
        }

        // Refused by a former check (allowed types changed since)
        $file->clearContentRejection();
        if (AssetStatusEnum::Quarantined === $asset->getStatus()) {
            $asset->setStatus($asset->getWorkspace()->getAssetDefaultStatus());
            $this->em->persist($asset);
        }
    }

    private function reject(File $file, Asset $asset, string $refusal): void
    {
        $file->rejectContent($refusal);
        $asset->setStatus(AssetStatusEnum::Quarantined);
        $this->em->persist($asset);
    }
}
