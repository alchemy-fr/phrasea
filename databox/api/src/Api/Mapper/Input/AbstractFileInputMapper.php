<?php

declare(strict_types=1);

namespace App\Api\Mapper\Input;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use Alchemy\StorageBundle\Api\Dto\MultipartUploadInput;
use Alchemy\StorageBundle\Upload\FileValidator;
use Alchemy\StorageBundle\Upload\UploadManager;
use Alchemy\StorageBundle\Util\FileUtil;
use App\Api\Model\Input\FileSourceInput;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Http\FileUploadManager;
use App\Security\Voter\FileVoter;
use App\Service\Storage\RenditionManager;
use App\Util\Checksum;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Service\Attribute\Required;

abstract class AbstractFileInputMapper extends AbstractInputMapper
{
    protected PostFlushStack $postFlushStackListener;
    protected RenditionManager $renditionManager;
    private UploadManager $uploadManager;
    private FileUploadManager $fileUploadManager;
    private RequestStack $requestStack;
    private FileValidator $fileValidator;

    protected function handleFromFile(?string $fileId, Workspace $workspace): ?File
    {
        if (null === $fileId) {
            return null;
        }

        $file = $this->getEntity(File::class, $fileId);
        if ($file->getWorkspaceId() !== $workspace->getId()) {
            throw new BadRequestHttpException(sprintf('Copy error: File "%s" does not belong to workspace "%s"', $fileId, $workspace->getId()));
        }

        // The file becomes the user's to use: they must be able to get its content where it is used
        // (see FileVoter), which the source of a readable asset does not grant by itself.
        // A file used nowhere readable (message attachment, asset relationship…) cannot be referenced.
        if (!$this->isGranted(FileVoter::READ_CONTENT, $file)) {
            throw new AccessDeniedHttpException(sprintf('Copy error: Cannot read file "%s"', $fileId));
        }

        return $file;
    }

    protected function handleUpload(?MultipartUploadInput $multipart, Workspace $workspace): ?File
    {
        if ($multipart) {
            $multipartUpload = $this->uploadManager->handleMultipartUpload($multipart, $this->getStrictUserOrOAuthClient()->getUserIdentifier());

            $file = new File();
            $file->setWorkspace($workspace);
            $file->setStorage(File::STORAGE_S3_MAIN);
            $file->setType($multipartUpload->getType());
            $file->setExtension(FileUtil::guessExtension($multipartUpload->getType(), $multipartUpload->getFilename()));
            $file->setSize($multipartUpload->getSize());
            $file->setOriginalName($multipartUpload->getFilename());
            $file->setPath($multipartUpload->getPath());

            return $file;
        }

        if (null === $request = $this->requestStack->getCurrentRequest()) {
            return null;
        }

        /** @var UploadedFile|null $uploadedFile */
        $uploadedFile = $request->files->get('file');
        if (null !== $uploadedFile) {
            return $this->fileUploadManager->storeUploadedFile($workspace, $uploadedFile);
        }

        return null;
    }

    protected function handleSource(?FileSourceInput $source, Workspace $workspace): ?File
    {
        if (null === $source) {
            return null;
        }

        $name = $source->originalName ?: FileUtil::getPathFromUrl($source->url);
        $extension = FileUtil::getExtensionFromPath($name);
        $type = $source->type ?? FileUtil::getTypeFromExtension($extension);
        $this->fileValidator->validateFile($name, $type);

        $expectedChecksum = null;
        if (null !== $source->checksum && '' !== trim($source->checksum)) {
            if (!$source->importFile) {
                throw new BadRequestHttpException('"checksum" is only checked when the file is imported ("importFile": true)');
            }
            try {
                $expectedChecksum = Checksum::normalize($source->checksum);
            } catch (\InvalidArgumentException $e) {
                throw new BadRequestHttpException(sprintf('"checksum": %s', $e->getMessage()), $e);
            }
        }

        $file = new File();
        $file->setPath($source->url);
        $file->setOriginalName($source->originalName);
        $file->setExtension($extension);
        $file->setType($type);
        $file->setPathPublic(!$source->isPrivate);
        $file->setStorage(File::STORAGE_URL);
        $file->setImportPending($source->importFile);
        $file->setExpectedChecksum($expectedChecksum);
        $file->setWorkspace($workspace);

        if (null !== $source->alternateUrls) {
            foreach ($source->alternateUrls as $altUrl) {
                $file->setAlternateUrl($altUrl->type, $altUrl->url);
            }
        }

        $this->em->persist($file);

        return $file;
    }

    #[Required]
    public function setRenditionManager(RenditionManager $renditionManager): void
    {
        $this->renditionManager = $renditionManager;
    }

    #[Required]
    public function setUploadManager(UploadManager $uploadManager): void
    {
        $this->uploadManager = $uploadManager;
    }

    #[Required]
    public function setFileUploadManager(FileUploadManager $fileUploadManager): void
    {
        $this->fileUploadManager = $fileUploadManager;
    }

    #[Required]
    public function setPostFlushStackListener(PostFlushStack $postFlushStackListener): void
    {
        $this->postFlushStackListener = $postFlushStackListener;
    }

    #[Required]
    public function setFileValidator(FileValidator $fileValidator): void
    {
        $this->fileValidator = $fileValidator;
    }

    #[Required]
    public function setRequestStack(RequestStack $requestStack): void
    {
        $this->requestStack = $requestStack;
    }
}
