<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Attribute;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

/**
 * Deletes the attribute versions of a workspace whose attribute history was turned off.
 */
#[MessengerMessage('p2')]
final readonly class PurgeWorkspaceAttributeVersions
{
    /**
     * @param int $maxSequence the sequence when the history was turned off: the versions
     *                         recorded after it (history turned on again) are kept
     */
    public function __construct(
        public string $workspaceId,
        public int $maxSequence,
    ) {
    }
}
