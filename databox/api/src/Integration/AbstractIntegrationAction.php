<?php

declare(strict_types=1);

namespace App\Integration;

use Alchemy\Workflow\Executor\Expression\ExpressionParser;
use Alchemy\Workflow\Executor\JobContext;
use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use App\Entity\Core\Asset;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Traits\ErrorDisableInterface;
use App\Notification\EntityDisableNotifyableException;
use App\Notification\ExceptionNotifier;
use App\Notification\UserNotifyableException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Contracts\Service\Attribute\Required;

abstract class AbstractIntegrationAction implements IfActionInterface
{
    protected const string SKIP_NO_SOURCE = 'Asset has no source file';
    protected const string SKIP_PRIVATE_SOURCE = 'Source file has a private path and cannot be fetched';

    private IntegrationManager $integrationManager;
    protected EntityManagerInterface $em;
    private ExpressionParser $expressionParser;
    private ExceptionNotifier $exceptionNotifier;

    /**
     * @return array{integration: IntegrationInterface, workspaceIntegration: WorkspaceIntegration, integrationId: string, workspaceId: string}
     */
    protected function getIntegrationConfig(JobExecutionContext|JobContext $context): IntegrationConfig
    {
        $integration = $this->integrationManager->loadIntegration($context->getInputs()['integrationId']);

        return $this->integrationManager->getIntegrationConfiguration($integration);
    }

    protected function getAsset(JobExecutionContext|JobContext $context): Asset
    {
        $assetId = $context->getInputs()['assetId'];
        $asset = $this->em->find(Asset::class, $assetId);

        if (!$asset instanceof Asset) {
            throw new \InvalidArgumentException(sprintf('Asset "%s" not found for %s', $assetId, static::class));
        }

        return $asset;
    }

    #[Required]
    public function setIntegrationManager(IntegrationManager $integrationManager): void
    {
        $this->integrationManager = $integrationManager;
    }

    #[Required]
    public function setEntityManager(EntityManagerInterface $em): void
    {
        $this->em = $em;
    }

    #[Required]
    public function setExpressionParser(ExpressionParser $expressionParser): void
    {
        $this->expressionParser = $expressionParser;
    }

    #[Required]
    public function setExceptionNotifier(ExceptionNotifier $exceptionNotifier): void
    {
        $this->exceptionNotifier = $exceptionNotifier;
    }

    public function evaluateIf(JobExecutionContext $context): bool
    {
        try {
            $asset = $this->getAsset($context);
        } catch (\InvalidArgumentException $e) {
            $context->setSkipReason($e->getMessage());

            return false;
        }

        if (null !== $skipReason = $this->getJobSkipReason($asset, $context)) {
            $context->setSkipReason($skipReason);

            return false;
        }

        $config = $this->getIntegrationConfig($context);
        if (null !== $if = $config->getWorkspaceIntegration()->getIf()) {
            if (!$this->expressionParser->evaluateIf($if, $context, [
                'asset' => $asset,
            ])) {
                $context->setSkipReason(sprintf('Integration condition not met: %s', $if));

                return false;
            }
        }

        return true;
    }

    protected function handleException(\Throwable $e, RunContext $context): void
    {
        if (self::isDisablingError($e)) {
            $workspaceIntegration = $this->getIntegrationConfig($context)->getWorkspaceIntegration();
            $this->notifyEntityError(
                $workspaceIntegration,
                sprintf('Integration "%s" error', $workspaceIntegration->getName() ?? $workspaceIntegration->getIntegration()),
                $e,
            );
        }

        throw $e;
    }

    /**
     * The errors counted against an entity, which is disabled once it has too many of them.
     */
    protected static function isDisablingError(\Throwable $e): bool
    {
        return $e instanceof UserNotifyableException
            || $e instanceof \InvalidArgumentException
            || $e instanceof RateLimitExceededException;
    }

    protected function notifyEntityError(ErrorDisableInterface $entity, string $subject, \Throwable $e): void
    {
        $exception = new EntityDisableNotifyableException(
            $entity,
            $subject,
            $e->getMessage(),
            previous: $e
        );
        if ($e instanceof UserNotifyableException) {
            $exception->addSubscribers($e->getSubscribers());
        }

        $this->exceptionNotifier->notifyException($exception);
    }

    final public function handle(RunContext $context): void
    {
        try {
            $this->doHandle($context);
        } catch (\Throwable $e) {
            $this->handleException($e, $context);
        }
    }

    abstract protected function doHandle(RunContext $context): void;

    /**
     * @return string|null why the job must be skipped for this asset, null to run it
     */
    protected function getSkipReason(Asset $asset): ?string
    {
        return null;
    }

    /**
     * Same as getSkipReason(), for the actions whose skip depends on the job inputs.
     *
     * @return string|null why the job must be skipped for this asset, null to run it
     */
    protected function getJobSkipReason(Asset $asset, JobExecutionContext $context): ?string
    {
        return $this->getSkipReason($asset);
    }
}
