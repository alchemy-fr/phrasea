<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Core\Asset;
use App\Entity\Core\Share;

final readonly class ClientUrlHelper
{
    private const string UNKNOWN_RENDITION = '_';

    public function __construct(
        private string $databoxClientBaseUrl,
    ) {
    }

    public function generateAssetUrl(Asset $asset): string
    {
        return sprintf(
            '%s/assets/%s/%s',
            $this->databoxClientBaseUrl,
            $asset->getId(),
            self::UNKNOWN_RENDITION
        );
    }

    /**
     * The public link of a share. It holds the token of the share: only for the users allowed to read it.
     */
    public function generateShareUrl(Share $share): string
    {
        return sprintf(
            '%s/s/%s/%s',
            rtrim($this->databoxClientBaseUrl, '/'),
            $share->getId(),
            $share->getToken(),
        );
    }
}
