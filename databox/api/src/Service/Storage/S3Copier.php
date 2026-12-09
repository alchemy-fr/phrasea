<?php

declare(strict_types=1);

namespace App\Service\Storage;

use App\Entity\Core\File;
use App\Service\Asset\FileFetcher;
use Aws\S3\S3Client;

final readonly class S3Copier
{
    public function __construct(private FileFetcher $fileFetcher)
    {
    }

    /**
     * @param array{region: string, accessKeyId: string, accessKeySecret: string} $options
     */
    public function copyToS3(File $file, string $bucket, string $key, array $options): void
    {
        $client = $this->createClient($options);

        $src = $this->fileFetcher->getFile($file);

        $fd = fopen($src, 'r');
        try {
            $client->upload($bucket, $key, $fd);
        } finally {
            fclose($fd);
            unlink($src);
        }
    }

    /**
     * @param array{region: string, accessKeyId: string, accessKeySecret: string} $options
     */
    private function createClient(array $options): S3Client
    {
        return new S3Client([
            'region' => $options['region'],
            'credentials' => [
                'key' => $options['accessKeyId'],
                'secret' => $options['accessKeySecret'],
            ],
            'version' => 'latest',
        ]);
    }
}
