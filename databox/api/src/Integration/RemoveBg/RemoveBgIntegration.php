<?php

declare(strict_types=1);

namespace App\Integration\RemoveBg;

use Alchemy\Workflow\Model\Workflow;
use App\Consumer\WorkerQueue;
use App\Integration\AbstractIntegration;
use App\Integration\Action\FileUserActionsTrait;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationContext;
use App\Integration\IntegrationDataTransformerInterface;
use App\Integration\PusherTrait;
use App\Integration\RemoveBg\Message\RemoveBgCall;
use App\Integration\UserActionsIntegrationInterface;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsTaggedItem(index: self::NAME)]
class RemoveBgIntegration extends AbstractIntegration implements IntegrationDataTransformerInterface, WorkflowIntegrationInterface, UserActionsIntegrationInterface
{
    use PusherTrait;
    use FileUserActionsTrait;

    public const string NAME = 'remove.bg';
    private const string ACTION_PROCESS = 'process';

    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $builder
            ->scalarNode('apiKey')
                ->defaultValue('${REMOVE_BG_API_KEY}')
                ->cannotBeEmpty()
                ->attribute(ConfigWidget::ATTR_SECRET, true)
            ->end()
            ->booleanNode('processIncoming')
                ->defaultFalse()
            ->end()
        ;

        $builder->append($this->createBudgetLimitConfigNode(
            true,
            5,
            '1 day'
        ));
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        if ($config['processIncoming']) {
            yield WorkflowHelper::createIntegrationJob(
                $config,
                RemoveBgAction::class,
                queue: WorkerQueue::HEAVY_LOW,
            );
        }
    }

    public function handleUserAction(string $action, Request $request, IntegrationConfig $config): ?Response
    {
        $file = $this->getProcessableFile($request);

        match ($action) {
            self::ACTION_PROCESS => $this->bus->dispatch(new RemoveBgCall($file->getId(), $config->getIntegrationId())),
            default => throw new BadRequestHttpException(sprintf('Unsupported action "%s"', $action)),
        };

        return null;
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getDisplayName(): string
    {
        return 'Remove BG';
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Ai,
            IntegrationCategory::Editor,
        ];
    }

    #[\Override]
    public function getSupportedContexts(): array
    {
        return [IntegrationContext::AssetView];
    }
}
