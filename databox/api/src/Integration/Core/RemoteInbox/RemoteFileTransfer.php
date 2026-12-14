<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use Alchemy\StorageBundle\Upload\FileValidator;
use Alchemy\StorageBundle\Util\FileUtil;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Service\Import\Exception\InvalidImportEntryException;
use App\Service\Storage\FileManager;
use App\Service\Storage\TemporaryFiles;
use App\Util\Checksum;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Copies a file of a remote inbox to the main storage, as FileImporter does for a URL: the
 * bytes are hashed while they are read, checked against the expected checksum and by the
 * content validation before being stored.
 */
final readonly class RemoteFileTransfer
{
    private const int CHUNK_SIZE = 1024 * 1024;

    public function __construct(
        private FileManager $fileManager,
        private FileValidator $fileValidator,
        private TemporaryFiles $temporaryFiles,
    ) {
    }

    /**
     * @param string|null $expectedChecksum a normalized checksum (see Checksum::normalize())
     *
     * @return File persisted, not flushed
     *
     * @throws InvalidImportEntryException when the file is refused (checksum, content)
     */
    public function transfer(
        FilesystemOperator $filesystem,
        string $remotePath,
        Workspace $workspace,
        ?string $expectedChecksum = null,
        ?string $originalName = null,
        ?string $type = null,
    ): File {
        $originalName ??= basename($remotePath);
        $extension = FileUtil::getExtensionFromPath($originalName);
        $tmp = $this->temporaryFiles->createPath('remote-inbox-', $extension);

        try {
            $algorithm = null;
            $expectedHex = null;
            if (null !== $expectedChecksum) {
                [$algorithm, $expectedHex] = Checksum::parse($expectedChecksum);
            }

            $size = $this->copy($filesystem, $remotePath, $tmp, $algorithm, $actualHex);
            if (null !== $algorithm && null !== $mismatch = Checksum::describeMismatch($algorithm, $expectedHex, $actualHex)) {
                throw new InvalidImportEntryException($mismatch);
            }

            try {
                $contentType = $this->fileValidator->validateFileContent($tmp, $originalName, $type ?? FileUtil::getTypeFromExtension($extension));
            } catch (BadRequestHttpException $e) {
                throw new InvalidImportEntryException($e->getMessage(), 0, $e);
            }

            $path = $this->fileManager->storeFile($workspace, $tmp, $contentType->type, $extension, $originalName);

            $file = $this->fileManager->createFile(File::STORAGE_S3_MAIN, $path, $contentType->type, $size, $originalName, $workspace);
            $file->setDetectedType($contentType->detectedType);
            $file->setExpectedChecksum($expectedChecksum);

            return $file;
        } finally {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }

    /**
     * @param-out string|null $hex the digest of the copied bytes, when an algorithm is given
     *
     * @return int the size
     */
    private function copy(FilesystemOperator $filesystem, string $remotePath, string $tmp, ?string $algorithm, ?string &$hex): int
    {
        $hex = null;
        $source = $filesystem->readStream($remotePath);
        $target = fopen($tmp, 'w');
        if (false === $target) {
            throw new \RuntimeException(sprintf('Cannot write the temporary file "%s"', $tmp));
        }

        $context = null !== $algorithm ? hash_init($algorithm) : null;
        $size = 0;
        try {
            while (!feof($source)) {
                $chunk = fread($source, self::CHUNK_SIZE);
                if (false === $chunk) {
                    throw new \RuntimeException(sprintf('Cannot read the remote file "%s"', $remotePath));
                }
                if ('' === $chunk) {
                    continue;
                }
                $size += strlen($chunk);
                if (null !== $context) {
                    hash_update($context, $chunk);
                }
                if (false === fwrite($target, $chunk)) {
                    throw new \RuntimeException(sprintf('Cannot write the temporary file "%s"', $tmp));
                }
            }
        } finally {
            fclose($target);
            if (is_resource($source)) {
                fclose($source);
            }
        }

        if (null !== $context) {
            $hex = hash_final($context);
        }

        return $size;
    }
}
