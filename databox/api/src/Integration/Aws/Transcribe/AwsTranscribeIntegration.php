<?php

declare(strict_types=1);

namespace App\Integration\Aws\Transcribe;

use Alchemy\CoreBundle\Util\LocaleUtil;
use Alchemy\StorageBundle\Util\FileUtil;
use Alchemy\Workflow\Model\Workflow;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeActionInput;
use App\Attribute\BatchAttributeManager;
use App\Border\UriDownloader;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Attribute;
use App\Integration\Aws\AbstractAwsIntegration;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
class AwsTranscribeIntegration extends AbstractAwsIntegration implements WorkflowIntegrationInterface
{
    public const string NAME = 'aws.transcribe';

    private const string VERSION = '1.0';
    final public const string SNS_PREFIX = 'databox:integration:transcribe:';

    public function __construct(
        private readonly AwsTranscribeClient $client,
        private readonly BatchAttributeManager $batchAttributeManager,
        private readonly UriDownloader $fileDownloader,
    ) {
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $this->addCredentialConfigNode($builder);
        $this->addRegionConfigNode($builder);

        $builder
            ->arrayNode('attributes')
                ->children()
                    ->scalarNode('language')
                        ->cannotBeEmpty()
                        ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                    ->end()
                    ->scalarNode('vtt')
                        ->cannotBeEmpty()
                        ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                    ->end()
                    ->scalarNode('srt')
                        ->cannotBeEmpty()
                        ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                    ->end()
                    ->scalarNode('transcript')
                        ->cannotBeEmpty()
                        ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                    ->end()
                ->end()
            ->end()
            ->scalarNode('workloadS3Bucket')
                ->isRequired()
                ->cannotBeEmpty()
                ->example('my-source-bucket')
            ->end()
        ;

        $builder->append($this->createBudgetLimitConfigNode(true));
    }

    protected function getSupportedRegions(): array
    {
        return [
            'ap-northeast-1',
            'ap-northeast-2',
            'ap-south-1',
            'ap-southeast-1',
            'ap-southeast-2',
            'eu-central-1',
            'eu-west-1',
            'eu-west-2',
            'eu-west-3',
            'us-east-1',
            'us-east-2',
            'us-west-2',
        ];
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        yield WorkflowHelper::createIntegrationJob(
            $config,
            TranscribeAction::class,
            queue: WorkerQueue::HEAVY_LOW,
        );
    }

    /**
     * @param array{message: array<string, mixed>} $args
     */
    public function handlePostComplete(IntegrationConfig $config, array $args): void
    {
        $detail = $args['message']['detail'];
        $jobName = $detail['TranscriptionJobName'];
        $job = $this->client->getJob($jobName, $config);
        $attributesConfig = $config['attributes'];

        $input = new AssetAttributeBatchUpdateInput();
        $locale = LocaleUtil::normalizeLocale($job['LanguageCode']);

        if (!empty($attributesConfig['language'])) {
            $input->actions[] = $this->createAttribute(
                $attributesConfig['language'],
                $locale,
                $job['IdentifiedLanguageScore'],
                null
            );
        }

        if (!empty($attributesConfig['transcript'])) {
            $transcriptUri = $job['Transcript']['TranscriptFileUri'] ?? null;
            if (null !== $transcriptUri) {
                $input->actions[] = $this->createAttribute(
                    $attributesConfig['transcript'],
                    $this->readRemoteFile($transcriptUri),
                    null,
                    $locale
                );
            }
        }

        if (isset($job['Subtitles'])) {
            $subtitles = $job['Subtitles'];

            $formatAttrs = [
                'vtt' => 'vtt',
                'srt' => 'srt',
            ];
            foreach ($subtitles['SubtitleFileUris'] as $subtitleUri) {
                $extension = FileUtil::getExtensionFromPath($subtitleUri) ?? '';
                $format = $formatAttrs[$extension];
                if (!empty($attributesConfig[$format])) {
                    $input->actions[] = $this->createAttribute(
                        $attributesConfig[$format],
                        $this->readRemoteFile($subtitleUri),
                        null,
                        $locale
                    );
                }
            }
        }

        $assetId = $this->getTagByKey($job['Tags'], 'assetId');

        $this->batchAttributeManager->handleBatch(
            $config->getWorkspaceId(),
            [$assetId],
            $input,
            null
        );
    }

    private function readRemoteFile(string $uri): string
    {
        $path = $this->fileDownloader->download($uri);
        try {
            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function createAttribute(string $name, string $value, ?float $confidence, ?string $locale): AttributeActionInput
    {
        $i = new AttributeActionInput();
        $i->originVendor = self::getName();
        $i->origin = Attribute::ORIGIN_LABELS[Attribute::ORIGIN_MACHINE];
        $i->originVendorContext = 'v'.self::VERSION;
        $i->name = $name;
        $i->confidence = $confidence;
        $i->value = $value;
        $i->locale = $locale;

        return $i;
    }

    public function getMessageId(string $fileId): string
    {
        return self::SNS_PREFIX.$fileId;
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getDisplayName(): string
    {
        return 'AWS Transcribe';
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Ai,
            IntegrationCategory::Processing,
        ];
    }
}
