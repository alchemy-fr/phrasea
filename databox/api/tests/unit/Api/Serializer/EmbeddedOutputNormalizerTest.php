<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Serializer;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\State\ResourceList;
use App\Api\Mapper\Output\OutputMapperInterface;
use App\Api\Mapper\Output\OutputMapperRegistry;
use App\Api\Serializer\CacheableEmbeddedOutputInterface;
use App\Api\Serializer\EmbeddedOutputNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class EmbeddedOutputNormalizerTest extends TestCase
{
    private int $mapped = 0;
    private int $normalized = 0;

    public function testCacheableOutputIsNormalizedOncePerObjectOfAResponse(): void
    {
        $outputClass = (new class implements CacheableEmbeddedOutputInterface {})::class;
        $normalizer = $this->createNormalizer($outputClass);
        $context = ['output' => ['class' => $outputClass], 'groups' => ['asset:index'], 'resources' => new ResourceList()];
        $source = new \stdClass();

        $first = $normalizer->normalize($source, 'jsonld', $context);
        // Its position in the response does not matter
        $this->assertSame($first, $normalizer->normalize($source, 'jsonld', [...$context, 'api_sub_level' => true, 'iri' => '/x']));
        $this->assertSame([1, 1], [$this->mapped, $this->normalized]);

        // Another object is normalized on its own
        $normalizer->normalize(new \stdClass(), 'jsonld', $context);
        $this->assertSame([2, 2], [$this->mapped, $this->normalized]);

        // Another response is normalized on its own
        $this->assertNotSame($first, $normalizer->normalize($source, 'jsonld', [...$context, 'resources' => new ResourceList()]));
        $this->assertSame([3, 3], [$this->mapped, $this->normalized]);

        $normalizer->reset();
        $this->assertNotSame($first, $normalizer->normalize($source, 'jsonld', $context));
        $this->assertSame([4, 4], [$this->mapped, $this->normalized]);
    }

    public function testOutsideOfAResponseNothingIsReused(): void
    {
        $outputClass = (new class implements CacheableEmbeddedOutputInterface {})::class;
        $normalizer = $this->createNormalizer($outputClass);
        $context = ['output' => ['class' => $outputClass]];
        $source = new \stdClass();

        $normalizer->normalize($source, 'jsonld', $context);
        $normalizer->normalize($source, 'jsonld', $context);

        $this->assertSame([2, 2], [$this->mapped, $this->normalized]);
    }

    public function testOtherOutputsAreNormalizedEachTime(): void
    {
        $outputClass = (new class {})::class;
        $normalizer = $this->createNormalizer($outputClass);
        $context = ['output' => ['class' => $outputClass], 'resources' => new ResourceList()];
        $source = new \stdClass();

        $normalizer->normalize($source, 'jsonld', $context);
        $normalizer->normalize($source, 'jsonld', $context);

        $this->assertSame([2, 2], [$this->mapped, $this->normalized]);
    }

    private function createNormalizer(string $outputClass): EmbeddedOutputNormalizer
    {
        $mapper = new class($outputClass, $this->mapped) implements OutputMapperInterface {
            public function __construct(private readonly string $outputClass, private int &$mapped)
            {
            }

            public function supports(object $data): bool
            {
                return true;
            }

            public function map(object $data, array $context = []): object
            {
                ++$this->mapped;

                return new $this->outputClass();
            }
        };

        $normalizer = new EmbeddedOutputNormalizer(new OutputMapperRegistry(
            new ServiceLocator([$outputClass => static fn (): OutputMapperInterface => $mapper]),
            $this->createStub(ResourceMetadataCollectionFactoryInterface::class),
        ));
        $normalizer->setNormalizer(new class($this->normalized) implements NormalizerInterface {
            public function __construct(private int &$normalized)
            {
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                return ['call' => ++$this->normalized];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['object' => true];
            }
        });

        return $normalizer;
    }
}
