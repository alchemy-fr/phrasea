<?php

declare(strict_types=1);

namespace App\Consumer\Handler\RemoteInbox;

use App\Integration\Core\RemoteInbox\RemoteInboxEntryOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class FinalizeRemoteInboxImportHandler
{
    public function __construct(
        private RemoteInboxEntryOutcome $outcome,
    ) {
    }

    public function __invoke(FinalizeRemoteInboxImport $message): void
    {
        $this->outcome->finalize($message->importId);
    }
}
