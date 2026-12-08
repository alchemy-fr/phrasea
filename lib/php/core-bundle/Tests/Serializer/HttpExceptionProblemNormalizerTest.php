<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\Serializer;

use Alchemy\CoreBundle\Serializer\HttpExceptionProblemNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\ProblemNormalizer;

class HttpExceptionProblemNormalizerTest extends TestCase
{
    private static function normalize(\Throwable $exception, bool $debug = false, array $context = []): array
    {
        $normalizer = new HttpExceptionProblemNormalizer(new ProblemNormalizer($debug), $debug);

        return $normalizer->normalize(FlattenException::createFromThrowable($exception), 'json', $context + [
            'exception' => $exception,
        ]);
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function provideExceptions(): iterable
    {
        yield 'bad request' => [new BadRequestHttpException('The title is required'), 'The title is required'];
        yield 'not found' => [new NotFoundHttpException('Basket "42" not found'), 'Basket "42" not found'];
        yield 'unprocessable' => [new UnprocessableEntityHttpException('The slug is already used'), 'The slug is already used'];
        yield 'forbidden' => [new AccessDeniedHttpException('Access Denied by #[IsGranted("ROLE_ADMIN")]'), 'Forbidden'];
        yield 'unauthorized' => [new UnauthorizedHttpException('Bearer', 'Invalid JWT token'), 'Unauthorized'];
        yield 'server error' => [new HttpException(500, 'Connection refused to db:5432'), 'Internal Server Error'];
        yield 'service unavailable' => [new HttpException(503, 'Elasticsearch is down'), 'Service Unavailable'];
        yield 'not an HTTP exception' => [new \InvalidArgumentException('Missing integration token'), 'Internal Server Error'];
        yield 'empty message' => [new BadRequestHttpException(), 'Bad Request'];
    }

    #[DataProvider('provideExceptions')]
    public function testShowsTheMessageOfAClientErrorOnly(\Throwable $exception, string $expectedDetail): void
    {
        $this->assertSame($expectedDetail, self::normalize($exception)['detail']);
    }

    public function testKeepsTheDebugOutput(): void
    {
        $exception = new HttpException(500, 'Connection refused to db:5432');

        $normalized = self::normalize($exception, true);

        $this->assertSame('Connection refused to db:5432', $normalized['detail']);
        $this->assertSame(HttpException::class, $normalized['class']);
    }

    public function testAppliesTheRuleWhenTheContextDisablesTheDebug(): void
    {
        $this->assertSame('Forbidden', self::normalize(new AccessDeniedHttpException('Access Denied.'), true, ['debug' => false])['detail']);
        $this->assertSame('The title is required', self::normalize(new BadRequestHttpException('The title is required'), true, ['debug' => false])['detail']);
    }

    public function testKeepsTheViolationsOfADenormalization(): void
    {
        $violation = NotNormalizableValueException::createForUnexpectedDataType('Unexpected type', 'abc', ['int'], 'age', true);
        $exception = new UnprocessableEntityHttpException('Unprocessable', new PartialDenormalizationException(null, [$violation]));

        $normalized = self::normalize($exception);

        $this->assertSame('age: This value should be of type int.', $normalized['detail']);
        $this->assertCount(1, $normalized['violations']);
    }

    public function testDelegatesTheSupport(): void
    {
        $normalizer = new HttpExceptionProblemNormalizer(new ProblemNormalizer());

        $this->assertTrue($normalizer->supportsNormalization(FlattenException::createFromThrowable(new \RuntimeException()), 'json'));
        $this->assertFalse($normalizer->supportsNormalization(new \RuntimeException(), 'json'));
        $this->assertSame([FlattenException::class => true], $normalizer->getSupportedTypes('json'));
    }
}
