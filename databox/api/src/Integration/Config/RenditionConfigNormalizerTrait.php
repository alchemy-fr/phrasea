<?php

declare(strict_types=1);

namespace App\Integration\Config;

use App\Entity\Core\Workspace;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * For integrations whose configuration references renditions: stores rendition definition IDs,
 * exposes rendition names. Implement getRenditionConfigPaths() to declare the config paths.
 */
trait RenditionConfigNormalizerTrait
{
    private RenditionConfigNormalizer $renditionConfigNormalizer;

    #[Required]
    public function setRenditionConfigNormalizer(RenditionConfigNormalizer $renditionConfigNormalizer): void
    {
        $this->renditionConfigNormalizer = $renditionConfigNormalizer;
    }

    /**
     * @return list<string> dot-separated config paths holding a rendition name or a list of rendition names
     */
    abstract protected function getRenditionConfigPaths(): array;

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function normalizeConfiguration(array $config, ?Workspace $workspace): array
    {
        return $this->renditionConfigNormalizer->normalize($config, $workspace, $this->getRenditionConfigPaths());
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function denormalizeConfiguration(array $config, ?Workspace $workspace): array
    {
        return $this->renditionConfigNormalizer->denormalize($config, $workspace, $this->getRenditionConfigPaths());
    }
}
