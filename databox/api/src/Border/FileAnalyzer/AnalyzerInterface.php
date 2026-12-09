<?php

declare(strict_types=1);

namespace App\Border\FileAnalyzer;

use Alchemy\RenditionFactory\Transformer\Documentation;
use App\Border\FileAnalyzer\Dto\AnalysisOutput;
use App\Entity\Core\File;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag(name: self::TAG)]
interface AnalyzerInterface
{
    final public const string TAG = 'app.file_analyzer';

    public static function getName(): string;

    /**
     * @param string|null          $path   The local path to the file content, if available
     * @param array<string, mixed> $config
     */
    public function analyzeFile(File $file, ?string $path, array $config): AnalysisOutput;

    /**
     * @param array<string, mixed> $config
     */
    public function requiresFileContent(File $file, array $config): bool;

    public function buildConfiguration(NodeBuilder $builder): void;

    /**
     * @param array<string, mixed> $config
     */
    public function validateConfiguration(array $config): void;

    public function getDocumentation(): Documentation;
}
