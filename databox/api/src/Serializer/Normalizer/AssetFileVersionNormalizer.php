<?php

declare(strict_types=1);

namespace App\Serializer\Normalizer;

use App\Entity\Core\AssetFileVersion;
use App\Security\Voter\FileVoter;
use App\Service\Asset\FileDownloadUrlGenerator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Gives the download link of a version to the users who get the URL of its file (see
 * FileOutputMapper): the readers of the rendition used as source.
 */
#[AutoconfigureTag('serializer.normalizer', ['priority' => 1042])]
final class AssetFileVersionNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const string ALREADY_CALLED = self::class.'_AC';

    public function __construct(
        private readonly Security $security,
        private readonly FileDownloadUrlGenerator $downloadUrlGenerator,
    ) {
    }

    /**
     * @param AssetFileVersion $data
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $context[self::ALREADY_CALLED] = true;

        $file = $data->getFile();
        $data->downloadUrl = null !== $file && $this->security->isGranted(FileVoter::READ_CONTENT, $file)
            ? $this->downloadUrlGenerator->generateFileVersionUrl($data)
            : null;

        return $this->normalizer->normalize($data, $format, $context);
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AssetFileVersion && !isset($context[self::ALREADY_CALLED]);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            AssetFileVersion::class => false,
        ];
    }
}
