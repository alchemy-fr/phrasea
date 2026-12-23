<?php

declare(strict_types=1);

namespace App\Security;

/**
 * What a valid token of a download link tells (see FileDownloadTokenManager).
 */
final readonly class FileDownloadToken
{
    /**
     * @param array{actorType: int, userId: ?string, userName: ?string, impersonatorId: ?string, clientId: ?string} $actor     who was given the link
     * @param string|null                                                                                           $assetName the name of the asset, as they may see it
     */
    public function __construct(
        public array $actor,
        public ?string $assetName = null,
    ) {
    }
}
