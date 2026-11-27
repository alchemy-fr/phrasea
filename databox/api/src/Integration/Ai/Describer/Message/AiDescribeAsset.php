<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer\Message;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Integration\Message\AbstractFileActionMessage;

/**
 * Describes an asset on demand; the result is attached to the file shown to the user.
 */
#[MessengerMessage('heavy')]
final readonly class AiDescribeAsset extends AbstractFileActionMessage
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
