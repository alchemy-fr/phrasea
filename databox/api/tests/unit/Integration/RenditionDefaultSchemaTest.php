<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration;

use App\Integration\Config\ConfigSchemaCustomizerInterface;
use App\Integration\Config\ConfigSchemaDumper;
use App\Integration\Core\FaceRecognition\FaceRecognitionIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Integration\IntegrationInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * Rendition names are workspace-specific: the form must not suggest one that may not exist.
 */
class RenditionDefaultSchemaTest extends TestCase
{
    public function testFaceRecognitionRenditionIsOptionalWithoutDefault(): void
    {
        $rendition = $this->getRenditionSchema(FaceRecognitionIntegration::class);

        $this->assertArrayNotHasKey('default', $rendition);
        $this->assertArrayNotHasKey('required', $rendition);
    }

    public function testSimilarityRenditionIsRequiredWithoutDefault(): void
    {
        $rendition = $this->getRenditionSchema(SimilarityIntegration::class);

        $this->assertArrayNotHasKey('default', $rendition);
        $this->assertTrue($rendition['required'] ?? false);
    }

    /**
     * The schema built as IntegrationManager::getIntegrationSchema() does.
     *
     * @param class-string<IntegrationInterface> $integrationClass
     *
     * @return array<string, mixed>
     */
    private function getRenditionSchema(string $integrationClass): array
    {
        // Describing the configuration needs none of the services of the integration
        $integration = new \ReflectionClass($integrationClass)->newInstanceWithoutConstructor();
        $treeBuilder = new TreeBuilder('root');
        $integration->buildConfiguration($treeBuilder->getRootNode()->children());
        $schema = new ConfigSchemaDumper()->dump($treeBuilder->buildTree());
        if ($integration instanceof ConfigSchemaCustomizerInterface) {
            $schema = $integration->customizeConfigSchema($schema);
        }

        $this->assertArrayHasKey('rendition', $schema['properties']);
        $this->assertSame('rendition', $schema['properties']['rendition']['widget'] ?? null);

        return $schema['properties']['rendition'];
    }
}
