<?php

declare(strict_types=1);

namespace App\Tests\Functional\Serializer;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The errors of the routes which are not API Platform operations, as the Symfony error renderer
 * serializes them without debug (the test kernel runs in debug, hence the context).
 */
final class ProblemNormalizerTest extends KernelTestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function render(\Throwable $exception): array
    {
        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('serializer');

        $json = $serializer->serialize(FlattenException::createFromThrowable($exception), 'json', [
            'exception' => $exception,
            'debug' => false,
        ]);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testShowsTheMessageOfAClientError(): void
    {
        $this->assertSame('The title is required', self::render(new BadRequestHttpException('The title is required'))['detail']);
    }

    public function testHidesTheMessageOfASecurityRefusal(): void
    {
        $this->assertSame('Forbidden', self::render(new AccessDeniedHttpException('Cannot interact with this integration'))['detail']);
    }
}
