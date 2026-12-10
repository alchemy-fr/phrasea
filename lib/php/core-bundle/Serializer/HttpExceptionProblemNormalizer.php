<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Serializer;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Errors of the routes which are not API Platform operations, rendered by the Symfony error renderer:
 * without debug, the problem normalizer replaces the message of every exception by the status text
 * ("Bad Request"). As API Platform does, the message of a 4xx HTTP exception is kept, as it is written
 * for the client (e.g. "The title is required"). The 401 and 403 keep the status text: their message
 * comes from the security layer.
 */
#[AsDecorator('serializer.normalizer.problem', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class HttpExceptionProblemNormalizer implements NormalizerInterface, SerializerAwareInterface, NormalizerAwareInterface
{
    public function __construct(
        #[AutowireDecorated]
        private NormalizerInterface $inner,
        #[Autowire('%kernel.debug%')]
        private bool $debug = false,
    ) {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $normalized = $this->inner->normalize($data, $format, $context);

        if (!$data instanceof FlattenException
            || !is_array($normalized)
            || ($this->debug && ($context['debug'] ?? true))
            || ($normalized['detail'] ?? null) !== $data->getStatusText()) {
            return $normalized;
        }

        $exception = $context['exception'] ?? null;
        if (!$exception instanceof HttpExceptionInterface) {
            return $normalized;
        }

        $status = $exception->getStatusCode();
        $message = $exception instanceof \Throwable ? $exception->getMessage() : '';
        if ($status < 400 || $status >= 500 || 401 === $status || 403 === $status || '' === $message) {
            return $normalized;
        }

        $normalized['detail'] = $message;

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $this->inner->supportsNormalization($data, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return $this->inner->getSupportedTypes($format);
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        if ($this->inner instanceof SerializerAwareInterface) {
            $this->inner->setSerializer($serializer);
        }
    }

    public function setNormalizer(NormalizerInterface $normalizer): void
    {
        if ($this->inner instanceof NormalizerAwareInterface) {
            $this->inner->setNormalizer($normalizer);
        }
    }
}
