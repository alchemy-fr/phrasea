<?php

namespace Alchemy\RenditionFactory\Transformer\Video;

use Alchemy\RenditionFactory\Config\ModuleOptionsResolver;
use Alchemy\RenditionFactory\Context\TransformationContextInterface;
use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\DTO\InputFileInterface;
use Alchemy\RenditionFactory\DTO\OutputFile;
use Alchemy\RenditionFactory\DTO\OutputFileInterface;
use Alchemy\RenditionFactory\Transformer\Documentation;
use Alchemy\RenditionFactory\Transformer\FamilyAwareModuleInterface;
use Alchemy\RenditionFactory\Transformer\TransformerConfigHelper;
use Alchemy\RenditionFactory\Transformer\TransformerModuleInterface;
use Alchemy\RenditionFactory\Transformer\Video\Format\FormatInterface;
use Alchemy\RenditionFactory\Transformer\Video\Format\MkvFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\Mpeg4Format;
use Alchemy\RenditionFactory\Transformer\Video\Format\MpegFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\OgvFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\OutputFormatsDocumentation;
use Alchemy\RenditionFactory\Transformer\Video\Format\QuicktimeFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\WebmFormat;
use FFMpeg;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\Format\VideoInterface;
use Imagine\Image\ImagineInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[AsTaggedItem(index: self::NAME)]
final readonly class VideoSummaryTransformerModule implements TransformerModuleInterface, FamilyAwareModuleInterface
{
    public const string NAME = 'video_summary';
    public const int DEFAULT_MAX_CLIPS = 100;
    public const int MAX_CLIPS_LIMIT = 1000;
    /**
     * Above it, the duration a file announces is taken as forged rather than real.
     */
    public const int MAX_INPUT_DURATION = 24 * 3600;

    public function __construct(#[AutowireLocator(FormatInterface::TAG)] private ServiceLocator $formats,
        private ModuleOptionsResolver $optionsResolver,
        private ImagineInterface $imagine,
        private OutputFormatsDocumentation $outputFormatsDocumentation,
        private int $maxTimeout = FFMpegHelper::DEFAULT_MAX_TIMEOUT,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getSupportedInputFamilies(): ?array
    {
        return [FamilyEnum::Video];
    }

    public function getOutputFamily(array $options, FamilyEnum $inputFamily): ?FamilyEnum
    {
        return ModuleCommonArgs::getOutputFamily($this->formats, self::getSupportedOutputFormats(), $options);
    }

    private static function getSupportedOutputFormats(): array
    {
        return [
            MkvFormat::getFormat(),
            Mpeg4Format::getFormat(),
            MpegFormat::getFormat(),
            QuicktimeFormat::getFormat(),
            WebmFormat::getFormat(),
            OgvFormat::getFormat(),
        ];
    }

    public function getDocumentation(): Documentation
    {
        $treeBuilder = TransformerConfigHelper::createBaseTree(self::getName());
        $this->buildConfiguration($treeBuilder->getRootNode()->children());

        return new Documentation(
            $treeBuilder,
            <<<HEADER
            Assemble multiple extracts (clips) of the video.
            HEADER,
            $this->outputFormatsDocumentation->listFormats(self::getSupportedOutputFormats()),
        );
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        // @formatter:off
        $builder
            ->arrayNode('options')
                ->children()
                    ->scalarNode('start')
                        ->defaultValue(0)
                        ->info('Skip video start, in seconds or timecode')
                        ->example('2.5 ; "00:00:02.50" ; "{{ attr.start }}"')
                    ->end()
                    ->scalarNode('period')
                        ->isRequired()
                        ->info('Extract one video clip every period, in seconds or timecode')
                        ->example('5 ; "00:00:05.00"')
                    ->end()
                    ->scalarNode('duration')
                        ->isRequired()
                        ->info('Duration of each clip, in seconds or timecode')
                        ->example('0.25 ; "00:00:00.25"')
                   ->end()
                    ->integerNode('max_clips')
                        ->defaultValue(self::DEFAULT_MAX_CLIPS)
                        ->min(1)
                        ->max(self::MAX_CLIPS_LIMIT)
                        ->info('Maximum number of clips: on a long video, the summary stops after them')
                    ->end()
                   ->scalarNode('format')
                        ->isRequired()
                        ->info('output format')
                        ->example('video-mpeg')
                   ->end()
                    ->scalarNode('extension')
                        ->defaultValue('default extension from format')
                        ->info('extension of the output file')
                        ->example('mpeg')
                    ->end()
                    ->scalarNode('passes')
                        ->defaultValue(2)
                        ->info('Change the number of ffmpeg passes')
                    ->end()
                    ->append(FFMpegHelper::createTimeoutNode($this->maxTimeout))
                    ->scalarNode('threads')
                        ->info('Change the default number of threads used by ffmpeg')
                    ->end()
                ->end()
            ->end()
        ;
        // @formatter:on
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function transform(InputFileInterface $inputFile, array $options, TransformationContextInterface $context): OutputFileInterface
    {
        $context->log("Applying '".self::getName()."' module");

        if (FamilyEnum::Video !== $inputFile->getFamily()) {
            throw new \InvalidArgumentException(sprintf('Module "%s" cannot take a file of family "%s" as input, only video', self::getName(), $inputFile->getFamily()->value));
        }

        $commonArgs = new ModuleCommonArgs($this->formats, self::getSupportedOutputFormats(), $options, $context, $this->optionsResolver, $this->maxTimeout);
        $outputFormat = $commonArgs->getOutputFormat();
        $format = $outputFormat->getFormat();

        /** @var FFMpeg\Media\Video $video */
        $video = $commonArgs->getFFMpeg()->open($inputFile->getPath());

        $resolverContext = $context->getTemplatingContext();
        $resolverContext['input'] = $video->getStreams()->videos()->first()->all();

        $period = $this->optionsResolver->resolveOption($options['period'] ?? 0, $resolverContext);
        $periodAsTimecode = FFMpegHelper::optionAsTimecode($period);
        if (null === $periodAsTimecode || ($period = FFMpegHelper::timecodeToseconds($periodAsTimecode)) <= 0) {
            throw new \InvalidArgumentException(sprintf('Invalid period for module "%s"', self::getName()));
        }

        $start = $this->optionsResolver->resolveOption($options['start'] ?? 0, $resolverContext);
        $startAsTimecode = FFMpegHelper::optionAsTimecode($start);
        if (null === $startAsTimecode || ($start = FFMpegHelper::timecodeToseconds($startAsTimecode)) < 0) {
            throw new \InvalidArgumentException(sprintf('Invalid start for module "%s": got %s, should be >=0', self::getName(), json_encode($start)));
        }

        $clipDuration = $this->optionsResolver->resolveOption($options['duration'] ?? 0, $resolverContext);
        $clipDurationAsTimecode = FFMpegHelper::optionAsTimecode($clipDuration);
        if (null === $clipDurationAsTimecode || ($clipDuration = FFMpegHelper::timecodeToseconds($clipDurationAsTimecode)) <= 0 || $clipDuration >= $period) {
            // Name the values: without them the rendition definition at fault is
            // impossible to identify from the log alone.
            throw new \InvalidArgumentException(sprintf('Invalid duration for module "%s": got %s, should be >0 and <period (%s)', self::getName(), json_encode($clipDuration), json_encode($period)));
        }

        $context->log(sprintf('  start=%s (%.02f), period=%s (%.02f), duration=%s (%.02f)', $startAsTimecode, $start, $periodAsTimecode, $period, $clipDurationAsTimecode, $clipDuration));

        $inputDuration = self::resolveInputDuration(
            $video->getFFProbe()->format($inputFile->getPath())->get('duration'),
            $resolverContext['input']['duration'] ?? null,
        );
        $maxClips = self::resolveMaxClips($options['max_clips'] ?? null);

        if (FamilyEnum::Video === $outputFormat->getFamily()) {
            // The output formats are shared services: the settings below must not leak to the next renditions
            /** @var VideoInterface $FFMpegOutputFormat */
            $FFMpegOutputFormat = clone $outputFormat->getFFMpegFormat();
            if ($videoCodec = $this->optionsResolver->resolveOption($options['video_codec'] ?? null, $resolverContext)) {
                if (!in_array($videoCodec, $FFMpegOutputFormat->getAvailableVideoCodecs())) {
                    throw new \InvalidArgumentException(sprintf('Invalid video codec %s for format %s', $videoCodec, $format));
                }
                $FFMpegOutputFormat->setVideoCodec($videoCodec);
            }
            if ($audioCodec = $this->optionsResolver->resolveOption($options['audio_codec'] ?? null, $resolverContext)) {
                $normalizedCodec = AudioCodecNormalizer::normalize($audioCodec);
                if ($normalizedCodec !== $audioCodec) {
                    $context->log(sprintf('Audio codec "%s" is not available, using "%s"', $audioCodec, $normalizedCodec));
                    $audioCodec = $normalizedCodec;
                }
                if (!in_array($audioCodec, $FFMpegOutputFormat->getAvailableAudioCodecs())) {
                    throw new \InvalidArgumentException(sprintf('Invalid audio codec %s for format %s', $audioCodec, $format));
                }
                $FFMpegOutputFormat->setAudioCodec($audioCodec);
            }

            $clipsExtension = $commonArgs->getExtension();

            try {
                $clipsFiles = [];
                $gap = $period - $clipDuration;
                $usableInputDuration = ($inputDuration - $start) + $gap;
                $nClips = self::countClips($usableInputDuration, $period, $maxClips);

                $context->log(sprintf('  Video duration=%.02f, extracting %d clips of %.02f seconds from %s', $inputDuration, $nClips, $clipDuration, $startAsTimecode));
                $removeAudioFilter = new FFMpeg\Filters\Audio\SimpleFilter(['-an']);
                for ($i = 0; $i < $nClips; ++$i) {
                    $startAsTimecode = TimeCode::fromSeconds($start);
                    $context->log(sprintf('  - Extracting clip %d/%d, start=%s (%.02f)', $i + 1, $nClips, $startAsTimecode, $start));
                    $clip = $video->clip($startAsTimecode, $clipDurationAsTimecode);
                    $clip->addFilter($removeAudioFilter);
                    $clipPath = $context->createTmpFilePath($clipsExtension);
                    $clip->save($FFMpegOutputFormat, $clipPath);
                    unset($clip);
                    $clipsFiles[] = realpath($clipPath);
                    $start += $period;
                }
                unset($removeAudioFilter, $video);

                $outVideo = $commonArgs->getFFMpeg()->open($clipsFiles[0]);

                $outputPath = $context->createTmpFilePath($commonArgs->getExtension());

                $outVideo
                    ->concat($clipsFiles)
                    ->saveFromSameCodecs($outputPath, true);

                unset($outVideo);
            } finally {
                foreach ($clipsFiles as $clipFile) {
                    @unlink($clipFile);
                }
            }
        } elseif (FamilyEnum::Animation === $outputFormat->getFamily()) {
            $clipsExtension = $commonArgs->getExtension();
            try {
                $clipsFiles = [];
                $usableInputDuration = ($inputDuration - $start);
                $nClips = self::countClips($usableInputDuration, $period, $maxClips);

                $context->log(sprintf('  Video duration=%.02f, extracting %d frames from %s', $inputDuration, $nClips, $startAsTimecode));

                for ($i = 0; $i < $nClips; ++$i) {
                    $startAsTimecode = TimeCode::fromSeconds($start);
                    $context->log(sprintf('  - Extracting frame %d/%d, start=%s (%.02f)', $i + 1, $nClips, $startAsTimecode, $start));

                    $frame = $video->frame($startAsTimecode);
                    $clipPath = $context->createTmpFilePath($clipsExtension);
                    $frame->save($clipPath);
                    unset($clip);
                    $clipsFiles[] = realpath($clipPath);

                    $start += $period;
                }
                unset($video);

                $image = $this->imagine->open(array_shift($clipsFiles));
                foreach ($clipsFiles as $file) {
                    $image->layers()->add($this->imagine->open($file));
                }

                $outputPath = $context->createTmpFilePath($commonArgs->getExtension());
                $delay = (int) ($clipDuration * 1000);
                $image->save($outputPath, [
                    'animated' => true,
                    'animated.delay' => $delay,
                    'animated.loops' => 0,
                ]);

            } finally {
                foreach ($clipsFiles as $clipFile) {
                    @unlink($clipFile);
                }
            }
        }

        gc_collect_cycles();

        if (!file_exists($outputPath)) {
            throw new \RuntimeException('Failed to create summary video');
        }

        return new OutputFile(
            $outputPath,
            $outputFormat->getMimeType(),
            $outputFormat->getFamily(),
            false,
        );
    }

    /**
     * The container (format) and the video stream each announce a duration: both come from the
     * file, so the shortest is kept, and an absurd one is refused rather than trusted.
     */
    public static function resolveInputDuration(mixed $formatDuration, mixed $videoStreamDuration): float
    {
        $durations = array_filter(
            array_map(
                static fn (mixed $duration): ?float => is_numeric($duration) ? (float) $duration : null,
                [$formatDuration, $videoStreamDuration],
            ),
            static fn (?float $duration): bool => null !== $duration && $duration > 0,
        );
        if (empty($durations)) {
            throw new \InvalidArgumentException(sprintf('Module "%s": unable to read the duration of the video', self::NAME));
        }

        $duration = min($durations);
        if (!is_finite($duration) || $duration > self::MAX_INPUT_DURATION) {
            throw new \InvalidArgumentException(sprintf('Module "%s": the video announces a duration of %s seconds, more than the maximum of %d', self::NAME, $duration, self::MAX_INPUT_DURATION));
        }

        return $duration;
    }

    public static function resolveMaxClips(mixed $maxClips): int
    {
        if (null === $maxClips) {
            return self::DEFAULT_MAX_CLIPS;
        }
        if (is_string($maxClips) && ctype_digit($maxClips)) {
            $maxClips = (int) $maxClips;
        }
        if (!is_int($maxClips) || $maxClips < 1 || $maxClips > self::MAX_CLIPS_LIMIT) {
            throw new \InvalidArgumentException(sprintf('Invalid max_clips for module "%s": an integer between 1 and %d is expected, got %s', self::NAME, self::MAX_CLIPS_LIMIT, json_encode($maxClips)));
        }

        return $maxClips;
    }

    public static function countClips(float $usableInputDuration, float $period, int $maxClips): int
    {
        return (int) min($maxClips, max(0, floor($usableInputDuration / $period)));
    }
}
