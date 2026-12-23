<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Serializer;

use App\Api\Serializer\NormalizedArrayNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;

class NormalizedArrayNormalizerTest extends TestCase
{
    private const array SUB_LEVEL = ['api_sub_level' => true];

    public function testAnArrayOfScalarsIsReturnedAsItIs(): void
    {
        $normalizer = new NormalizedArrayNormalizer();
        $data = ['@id' => '/assets/1', 'size' => 12, 'ratio' => 1.5, 'deleted' => false, 'name' => null, 'tags' => ['a', ['b' => []]], 'empty' => []];

        $this->assertTrue($normalizer->supportsNormalization($data, 'jsonld', self::SUB_LEVEL));
        $this->assertSame($data, $normalizer->normalize($data, 'jsonld', self::SUB_LEVEL));
        $this->assertTrue($normalizer->supportsNormalization([], 'json', self::SUB_LEVEL));
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('provideUnsupported')]
    public function testWhatMayStillChangeIsLeftToTheOtherNormalizers(mixed $data, array $context): void
    {
        $this->assertFalse(new NormalizedArrayNormalizer()->supportsNormalization($data, 'jsonld', $context));
    }

    /**
     * @return iterable<string, array{mixed, array<string, mixed>}>
     */
    public static function provideUnsupported(): iterable
    {
        yield 'an object' => [['a' => new \stdClass()], self::SUB_LEVEL];
        yield 'a nested date' => [['a' => 1, 'b' => ['c' => [new \DateTimeImmutable()]]], self::SUB_LEVEL];
        yield 'not an array' => ['a', self::SUB_LEVEL];
        yield 'a traversable' => [new \ArrayObject(['a']), self::SUB_LEVEL];
        yield 'the root collection of a response' => [['a', 'b'], ['resource_class' => \stdClass::class]];
        yield 'outside of an API response' => [['a', 'b'], []];
        yield 'empty arrays turned into objects' => [['a' => []], [...self::SUB_LEVEL, Serializer::EMPTY_ARRAY_AS_OBJECT => true]];
    }
}
