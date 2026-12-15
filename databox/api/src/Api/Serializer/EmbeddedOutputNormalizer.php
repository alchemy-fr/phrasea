<?php

declare(strict_types=1);

namespace App\Api\Serializer;

use App\Api\Mapper\Output\OutputMapperRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Exposes the resources embedded in a response (relations of an output DTO, items
 * of a non mapped collection...) through their output DTO, as the operation output
 * is only applied to its root object.
 *
 * The objects whose output is a CacheableEmbeddedOutputInterface are mapped and
 * normalized once per response: API Platform gives each response it serializes
 * (sub-requests included) its own list of "resources".
 *
 * Runs right before the API Platform item normalizers (-890 for JSON-LD).
 *
 * @phpstan-type Normalized array<mixed>|string|int|float|bool|\ArrayObject<array-key, mixed>|null
 */
#[AutoconfigureTag('serializer.normalizer', ['priority' => -889])]
final class EmbeddedOutputNormalizer implements NormalizerInterface, NormalizerAwareInterface, ResetInterface
{
    use NormalizerAwareTrait;

    /**
     * The normalized objects of each response being serialized.
     *
     * @var \WeakMap<object, \WeakMap<object, Normalized>>
     */
    private \WeakMap $normalized;

    public function __construct(
        private readonly OutputMapperRegistry $outputMapperRegistry,
    ) {
        $this->normalized = new \WeakMap();
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $outputClass = $this->getOutputClass($data, $context);
        $response = $context['resources'] ?? null;
        if (!\is_object($response) || null === $outputClass || !is_a($outputClass, CacheableEmbeddedOutputInterface::class, true)) {
            return $this->doNormalize($data, $outputClass, $format, $context);
        }

        $normalized = $this->normalized[$response] ?? null;
        if (null === $normalized) {
            /** @var \WeakMap<object, Normalized> $normalized */
            $normalized = new \WeakMap();
            $this->normalized[$response] = $normalized;
        }

        if (!$normalized->offsetExists($data)) {
            $normalized[$data] = $this->doNormalize($data, $outputClass, $format, $context);
        }

        return $normalized[$data];
    }

    public function reset(): void
    {
        $this->normalized = new \WeakMap();
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if (!\is_object($data) || $data instanceof \Traversable) {
            return false;
        }

        $outputClass = $this->getOutputClass($data, $context);

        return null !== $outputClass && $this->outputMapperRegistry->supports($data, $outputClass);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<mixed>|string|int|float|bool|\ArrayObject<array-key, mixed>|null
     */
    private function doNormalize(object $data, string $outputClass, ?string $format, array $context): array|string|int|float|bool|\ArrayObject|null
    {
        $output = $this->outputMapperRegistry->map($data, $outputClass, $context);
        $context['output']['class'] = $outputClass;

        return $this->normalizer->normalize($output, $format, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getOutputClass(object $data, array $context): ?string
    {
        return $context['output']['class'] ?? $this->outputMapperRegistry->getOutputClass($data);
    }
}
