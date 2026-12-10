<?php

declare(strict_types=1);

namespace App\OperationTask\Task;

use App\OperationTask\OperationTaskInterface;
use App\OperationTask\RunContext;
use App\Service\Asset\WorkspaceAssetIngester;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

#[AsTaggedItem(index: self::NAME)]
final readonly class IngestWorkspaceAssetsTask implements OperationTaskInterface
{
    public const string NAME = 'ingest_workspace_assets';
    public const int DEFAULT_CONCURRENCY = 10;
    public const int MAX_CONCURRENCY = 100;

    public function __construct(
        private WorkspaceAssetIngester $workspaceAssetIngester,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): void
    {
        if (empty($payload['workspaceId'] ?? null)) {
            throw new BadRequestHttpException('workspaceId is required');
        }

        self::getConcurrency($payload);
    }

    /**
     * Number of assets whose ingest workflows run at the same time. The form of the
     * client sends it as a string.
     *
     * @param array<string, mixed> $payload
     */
    private static function getConcurrency(array $payload): int
    {
        $concurrency = $payload['concurrency'] ?? null;
        if (null === $concurrency || '' === $concurrency) {
            return self::DEFAULT_CONCURRENCY;
        }

        if (!is_int($concurrency) && !(is_string($concurrency) && ctype_digit($concurrency))) {
            throw new BadRequestHttpException('concurrency must be an integer');
        }

        $concurrency = (int) $concurrency;
        if ($concurrency < 1 || $concurrency > self::MAX_CONCURRENCY) {
            throw new BadRequestHttpException(sprintf('concurrency must be between 1 and %d', self::MAX_CONCURRENCY));
        }

        return $concurrency;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, RunContext $context): void
    {
        $this->workspaceAssetIngester->ingestWorkspaceAssets(
            $payload['workspaceId'],
            $context,
            self::getConcurrency($payload),
        );
    }
}
