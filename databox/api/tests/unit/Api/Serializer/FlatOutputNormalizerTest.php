<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Serializer;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\State\ResourceList;
use App\Api\Mapper\Output\OutputMapperInterface;
use App\Api\Mapper\Output\OutputMapperRegistry;
use App\Api\Serializer\CacheableEmbeddedOutputInterface;
use App\Api\Serializer\FlatOutputInterface;
use App\Api\Serializer\FlatOutputNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\MaxDepth;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class FlatOutputNormalizerTest extends TestCase
{
    private FlatOutputNormalizer $normalizer;
    private FlatTestApiNormalizer $apiNormalizer;
    private OutputMapperRegistry $registry;
    private ?string $securedProperty = null;

    protected function setUp(): void
    {
        $mapper = new class implements OutputMapperInterface {
            public function supports(object $data): bool
            {
                return true;
            }

            public function map(object $data, array $context = []): object
            {
                return $data->output;
            }
        };

        $resourceMetadataCollectionFactory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $resourceMetadataCollectionFactory->method('create')->willReturnCallback(
            static fn (string $class): ResourceMetadataCollection => new ResourceMetadataCollection($class, FlatTestDefinition::class === $class ? [
                new ApiResource(output: ['class' => FlatTestDefinitionOutput::class]),
            ] : []),
        );

        $this->registry = new OutputMapperRegistry(
            new ServiceLocator([
                FlatTestOutput::class => static fn (): OutputMapperInterface => $mapper,
                FlatTestDefinitionOutput::class => static fn (): OutputMapperInterface => $mapper,
            ]),
            $resourceMetadataCollectionFactory,
        );

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object $resource): string => '/flats/'.$resource->id);

        $propertyMetadataFactory = $this->createStub(PropertyMetadataFactoryInterface::class);
        $propertyMetadataFactory->method('create')->willReturnCallback(
            fn (string $class, string $property): ApiProperty => new ApiProperty(security: $property === $this->securedProperty ? 'is_granted("READ", object)' : null),
        );

        $this->apiNormalizer = new FlatTestApiNormalizer();
        $this->normalizer = new FlatOutputNormalizer(
            new ClassMetadataFactory(new AttributeLoader()),
            PropertyAccess::createPropertyAccessor(),
            new ReflectionExtractor(),
            $propertyMetadataFactory,
            $iriConverter,
            $this->registry,
        );
        $this->normalizer->setNormalizer($this->apiNormalizer);
    }

    public function testTheNextOutputsOfARelationAreReplayed(): void
    {
        $definition = new FlatTestDefinition('d1');
        $context = self::createContext();

        $this->normalizer->normalize($this->createOutput('a', 'one', $definition), 'jsonld', $context);
        $this->assertSame(1, $this->apiNormalizer->calls);

        $date = new \DateTimeImmutable('2026-01-02T03:04:05+00:00');
        $second = $this->createOutput('b', ['label' => 'two', 'at' => $date, 'nested' => [1, null]], $definition, $date);

        $this->assertSame([
            '@type' => 'flat',
            '@id' => '/flats/b',
            'id' => 'b',
            'value' => ['label' => 'two', 'at' => '2026-01-02T03:04:05+00:00', 'nested' => [1, null]],
            'createdAt' => '2026-01-02T03:04:05+00:00',
            'definition' => ['@id' => '/definitions/d1', 'call' => 1],
        ], $this->normalizer->normalize($second, 'jsonld', $context));
        $this->assertSame(1, $this->apiNormalizer->calls);
        $this->assertSame(['/flats/a' => '/flats/a', '/flats/b' => '/flats/b'], $context['resources']->getArrayCopy());
    }

    public function testEachRelationIsLearnedFromItsFirstOutput(): void
    {
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', 'one', new FlatTestDefinition('d1')), 'jsonld', $context);

        $other = new FlatTestDefinition('d2');
        $this->normalizer->normalize($this->createOutput('b', 'two', $other), 'jsonld', $context);

        $third = $this->normalizer->normalize($this->createOutput('c', 'three', $other), 'jsonld', $context);
        $this->assertSame(2, $this->apiNormalizer->calls);
        $this->assertSame(['@id' => '/definitions/d2', 'call' => 2], $third['definition']);
    }

    public function testAnOutputWithoutRelationIsReplayed(): void
    {
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', 'one', new FlatTestDefinition('d1')), 'jsonld', $context);

        // Null values are left out, as the context asks
        $this->assertSame(
            ['@type' => 'flat', '@id' => '/flats/b', 'id' => 'b'],
            $this->normalizer->normalize($this->createOutput('b', null, null), 'jsonld', $context),
        );
        $this->assertSame(1, $this->apiNormalizer->calls);
    }

    public function testAValueThatCannotBeReplayedGoesThroughTheApiNormalizer(): void
    {
        $definition = new FlatTestDefinition('d1');
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', 'one', $definition), 'jsonld', $context);

        foreach ([new \stdClass(), ['nested' => new \stdClass()]] as $i => $value) {
            $normalized = $this->normalizer->normalize($this->createOutput('b'.$i, $value, $definition), 'jsonld', $context);
            $this->assertSame(2 + $i, $this->apiNormalizer->calls);
            $this->assertSame(2 + $i, $normalized['definition']['call']);
        }

        // The class is still replayed
        $this->normalizer->normalize($this->createOutput('c', 'three', $definition), 'jsonld', $context);
        $this->assertSame(3, $this->apiNormalizer->calls);
    }

    public function testEnumsAndPropertiesReadThroughAGetterAreReplayed(): void
    {
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', 'one', null), 'jsonld', $context);

        $second = $this->createOutput('b', 'two', null);
        $second->state = FlatTestState::Done;
        $second->setLabel('Second');

        $this->assertSame(
            ['@type' => 'flat', '@id' => '/flats/b', 'id' => 'b', 'value' => 'two', 'state' => 'done', 'label' => 'SECOND'],
            $this->normalizer->normalize($second, 'jsonld', $context),
        );
        $this->assertSame(1, $this->apiNormalizer->calls);
    }

    public function testAPropertyWithItsOwnContextOrDepthIsOnlyReplayedWhenNull(): void
    {
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', 'one', null), 'jsonld', $context);

        foreach (['deep', 'contextual'] as $i => $property) {
            $output = $this->createOutput('b'.$i, 'two', null);
            $output->{$property} = 'set';

            $normalized = $this->normalizer->normalize($output, 'jsonld', $context);
            $this->assertSame(2 + $i, $this->apiNormalizer->calls);
            $this->assertSame('set', $normalized[$property]);
        }

        $this->normalizer->normalize($this->createOutput('c', 'three', null), 'jsonld', $context);
        $this->assertSame(3, $this->apiNormalizer->calls);
    }

    public function testAClassWithASecuredPropertyIsNeverReplayed(): void
    {
        $this->securedProperty = 'value';
        $context = self::createContext();

        foreach (['a', 'b', 'c'] as $i => $id) {
            $this->normalizer->normalize($this->createOutput($id, 'one', null), 'jsonld', $context);
            $this->assertSame($i + 1, $this->apiNormalizer->calls);
        }
    }

    public function testAClassNormalizedAnotherWayIsLeftToTheApiNormalizer(): void
    {
        $this->apiNormalizer->renamedValue = 'val';
        $definition = new FlatTestDefinition('d1');
        $context = self::createContext();

        foreach (['a', 'b', 'c'] as $i => $id) {
            $normalized = $this->normalizer->normalize($this->createOutput($id, 'one', $definition), 'jsonld', $context);
            $this->assertSame($i + 1, $this->apiNormalizer->calls);
            $this->assertSame('one', $normalized['val']);
        }
    }

    public function testAClassIsNotReplayedBeforeAReplayMatchedTheApiNormalizer(): void
    {
        $this->apiNormalizer->renamedValue = 'val';
        $context = self::createContext();

        // Its own replay fails: nothing tells yet that the class is normalized another way
        $this->normalizer->normalize($this->createOutput('a', new \stdClass(), null), 'jsonld', $context);
        $this->assertSame(1, $this->apiNormalizer->calls);

        foreach (['b', 'c'] as $i => $id) {
            $normalized = $this->normalizer->normalize($this->createOutput($id, 'two', null), 'jsonld', $context);
            $this->assertSame(2 + $i, $this->apiNormalizer->calls);
            $this->assertSame('two', $normalized['val']);
        }
    }

    public function testAClassIsReplayedOnceAReplayMatchedTheApiNormalizer(): void
    {
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', new \stdClass(), null), 'jsonld', $context);
        $this->normalizer->normalize($this->createOutput('b', 'two', null), 'jsonld', $context);
        $this->assertSame(2, $this->apiNormalizer->calls);

        $this->assertSame(
            ['@type' => 'flat', '@id' => '/flats/c', 'id' => 'c', 'value' => 'three'],
            $this->normalizer->normalize($this->createOutput('c', 'three', null), 'jsonld', $context),
        );
        $this->assertSame(2, $this->apiNormalizer->calls);
    }

    public function testNothingIsReplayedFromAnotherResponse(): void
    {
        $definition = new FlatTestDefinition('d1');
        $context = self::createContext();
        $this->normalizer->normalize($this->createOutput('a', 'one', $definition), 'jsonld', $context);

        $this->normalizer->normalize($this->createOutput('b', 'two', $definition), 'jsonld', self::createContext());
        $this->assertSame(2, $this->apiNormalizer->calls);

        // Nor from other serialization groups
        $this->normalizer->normalize($this->createOutput('c', 'three', $definition), 'jsonld', [...$context, 'groups' => ['g', 'other']]);
        $this->assertSame(3, $this->apiNormalizer->calls);

        $this->normalizer->reset();
        $this->normalizer->normalize($this->createOutput('d', 'four', $definition), 'jsonld', $context);
        $this->assertSame(4, $this->apiNormalizer->calls);
    }

    public function testPlainJsonIsReplayedWithoutTheJsonLdKeys(): void
    {
        $definition = new FlatTestDefinition('d1');
        $context = self::createContext();
        unset($context['jsonld_has_context']);

        $first = $this->createOutput('a', 'one', $definition);
        $this->assertTrue($this->normalizer->supportsNormalization($first, 'json', $context));
        $this->normalizer->normalize($first, 'json', $context);

        $this->assertSame(
            ['id' => 'b', 'value' => 'two', 'definition' => ['@id' => '/definitions/d1', 'call' => 1]],
            $this->normalizer->normalize($this->createOutput('b', 'two', $definition), 'json', $context),
        );
        $this->assertSame(1, $this->apiNormalizer->calls);
    }

    public function testOnlyTheEmbeddedOutputsOfAResponseAreSupported(): void
    {
        $output = $this->createOutput('a', 'one', null);
        $context = self::createContext();

        $this->assertTrue($this->normalizer->supportsNormalization($output, 'jsonld', $context));

        $root = $context;
        unset($root['jsonld_has_context']);
        $this->assertFalse($this->normalizer->supportsNormalization($output, 'jsonld', $root), 'The root of a JSON-LD response');

        $outside = $context;
        unset($outside['resources']);
        $this->assertFalse($this->normalizer->supportsNormalization($output, 'jsonld', $outside), 'Outside of a response');

        $this->assertFalse($this->normalizer->supportsNormalization($output, 'csv', $context), 'Another format');
        $this->assertFalse($this->normalizer->supportsNormalization(new FlatTestOutput(), 'jsonld', $context), 'An output not built by a mapper');
        $this->assertFalse($this->normalizer->supportsNormalization(new \stdClass(), 'jsonld', $context), 'Another class');
        $this->assertFalse($this->normalizer->supportsNormalization($output, 'jsonld', [...$context, 'attributes' => ['id']]), 'A selection of attributes');
        $this->assertFalse($this->normalizer->supportsNormalization($output, 'jsonld', [...$context, 'output' => ['class' => \stdClass::class]]), 'The output of another class');
    }

    /**
     * @return array<string, mixed>
     */
    private static function createContext(): array
    {
        return [
            'output' => ['class' => FlatTestOutput::class],
            'groups' => ['g'],
            'resources' => new ResourceList(),
            'jsonld_has_context' => true,
            'skip_null_values' => true,
        ];
    }

    private function createOutput(string $id, mixed $value, ?FlatTestDefinition $definition, ?\DateTimeImmutable $createdAt = null): FlatTestOutput
    {
        $output = new FlatTestOutput();
        $output->id = $id;
        $output->value = $value;
        $output->definition = $definition;
        $output->createdAt = $createdAt;

        $source = new \stdClass();
        $source->output = $output;
        $this->registry->map($source, FlatTestOutput::class);

        return $output;
    }
}

final class FlatTestOutput implements FlatOutputInterface
{
    #[Groups(['g'])]
    public ?string $id = null;

    #[Groups(['g'])]
    public mixed $value = null;

    #[Groups(['g'])]
    public ?\DateTimeImmutable $createdAt = null;

    #[Groups(['g'])]
    public ?FlatTestDefinition $definition = null;

    #[Groups(['g'])]
    public ?FlatTestState $state = null;

    #[Groups(['g'])]
    private ?string $label = null;

    #[Groups(['g'])]
    #[MaxDepth(1)]
    public ?string $deep = null;

    #[Groups(['g'])]
    #[Context(normalizationContext: ['groups' => ['other']])]
    public ?string $contextual = null;

    #[Groups(['other'])]
    public string $hidden = 'hidden';

    public function getLabel(): ?string
    {
        return null === $this->label ? null : strtoupper($this->label);
    }

    public function setLabel(?string $label): void
    {
        $this->label = $label;
    }
}

enum FlatTestState: string
{
    case Done = 'done';
}

final readonly class FlatTestDefinition
{
    public function __construct(public string $id)
    {
    }
}

final class FlatTestDefinitionOutput implements CacheableEmbeddedOutputInterface
{
}

/**
 * Stands for the serializer chain ending in the API Platform item normalizer.
 */
final class FlatTestApiNormalizer implements NormalizerInterface
{
    public int $calls = 0;
    public ?string $renamedValue = null;

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if (!$data instanceof FlatTestOutput) {
            return $this->normalizeValue($data);
        }

        ++$this->calls;
        $normalized = 'jsonld' === $format ? ['@type' => 'flat', '@id' => '/flats/'.$data->id] : [];
        $values = [
            'id' => $data->id,
            'value' => $data->value,
            'createdAt' => $data->createdAt,
            'definition' => $data->definition,
            'state' => $data->state,
            'label' => $data->getLabel(),
            'deep' => $data->deep,
            'contextual' => $data->contextual,
        ];
        foreach ($values as $property => $value) {
            if (null !== $value) {
                $normalized['value' === $property ? $this->renamedValue ?? $property : $property] = $this->normalizeValue($value);
            }
        }

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return true;
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    private function normalizeValue(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof FlatTestDefinition => ['@id' => '/definitions/'.$value->id, 'call' => $this->calls],
            \is_array($value) => array_map($this->normalizeValue(...), $value),
            \is_object($value) => ['object' => true],
            default => $value,
        };
    }
}
