<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Attribute;

use App\Attribute\Version\AttributeVersionPurger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The setting is not read again: if the history was turned on again meanwhile, the versions
 * recorded since have a greater sequence and are kept.
 */
#[AsMessageHandler]
final readonly class PurgeWorkspaceAttributeVersionsHandler
{
    public function __construct(
        private AttributeVersionPurger $purger,
    ) {
    }

    public function __invoke(PurgeWorkspaceAttributeVersions $message): void
    {
        $this->purger->purge($message->workspaceId, $message->maxSequence);
    }
}
