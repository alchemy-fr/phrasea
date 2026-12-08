<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance\Message;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Integration\Message\AbstractFileActionMessage;

/**
 * Checks an asset on demand; the report is attached to the file shown to the user.
 */
#[MessengerMessage('heavy')]
final readonly class BrandComplianceCheckAsset extends AbstractFileActionMessage
{
    public function __construct(
        private string $assetId,
        string $fileId,
        string $integrationId,
    ) {
        parent::__construct($fileId, $integrationId);
    }

    public function getAssetId(): string
    {
        return $this->assetId;
    }
}
