<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Export\ExportPathTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportPathTemplateTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function invalidTemplates(): array
    {
        return [
            'blank' => [' / '],
            'parent directory' => ['{collection}/../{assetId}'],
            'unknown variable' => ['{assetId}-{size}.{ext}'],
            'backslash' => ['{collection}\\{assetId}'],
            'control character' => ["{assetId}\n.{ext}"],
        ];
    }

    #[DataProvider('invalidTemplates')]
    public function testInvalidTemplates(string $template): void
    {
        $this->assertNotNull(ExportPathTemplate::validate($template));
    }

    public function testValidTemplates(): void
    {
        $this->assertNull(ExportPathTemplate::validate(ExportPathTemplate::DEFAULT));
        $this->assertNull(ExportPathTemplate::validate('exports/{workspace}/{date}/{title}-{rendition}.{ext}'));
        $this->assertNull(ExportPathTemplate::validate('{originalName}'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidArchiveTemplates(): array
    {
        return [
            'absolute' => ['/etc/{title}'],
            'parent directory' => ['{title}/../../x'],
            'backslash' => ['..\\x'],
            'current directory' => ['a/./b'],
            'too deep' => [implode('/', array_fill(0, 11, 'a')).'.{ext}'],
            'unknown variable' => ['{unknown}'],
        ];
    }

    #[DataProvider('invalidArchiveTemplates')]
    public function testInvalidArchiveTemplates(string $template): void
    {
        $this->assertNotNull(ExportPathTemplate::validateArchive($template));
    }

    public function testValidArchiveTemplates(): void
    {
        $this->assertNull(ExportPathTemplate::validateArchive(ExportPathTemplate::ARCHIVE_DEFAULT));
        $this->assertNull(ExportPathTemplate::validateArchive('{rendition}/{assetId}.{ext}'));
        $this->assertNull(ExportPathTemplate::validateArchive(implode('/', array_fill(0, 9, 'a')).'/{title}.{ext}'));
        // Remote export templates keep accepting a leading slash
        $this->assertNull(ExportPathTemplate::validate('/{title}'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeOriginalNames(): array
    {
        return [
            'parent directories' => ['../../evil.sh'],
            'parent directory' => ['..'],
            'backslashes' => ['a\\..\\b'],
            'drive' => ['C:\\x'],
            'nul byte' => ["x\u{0000}y"],
        ];
    }

    #[DataProvider('unsafeOriginalNames')]
    public function testValuesNeverEscapeTheirSegment(string $originalName): void
    {
        $path = ExportPathTemplate::render('{rendition}/{originalName}', [
            'rendition' => 'main',
            'originalName' => $originalName,
        ]);

        $segments = explode('/', $path);
        $this->assertSame('main', $segments[0]);
        // ".." is dropped, the other names stay in their own segment
        $this->assertLessThanOrEqual(2, count($segments), $path);
        $this->assertNotContains('..', $segments);
        $this->assertStringNotContainsString('\\', $path);
        $this->assertStringNotContainsString("\0", $path);
    }

    public function testRender(): void
    {
        $this->assertSame('photos/a1-preview.jpg', ExportPathTemplate::render(ExportPathTemplate::DEFAULT, [
            'collection' => 'photos',
            'assetId' => 'a1',
            'rendition' => 'preview',
            'ext' => 'jpg',
        ]));
    }

    public function testEmptyValuesDoNotLeaveEmptySegments(): void
    {
        // No reference collection, no extension
        $this->assertSame('a1-source', ExportPathTemplate::render(ExportPathTemplate::DEFAULT, [
            'collection' => null,
            'assetId' => 'a1',
            'rendition' => 'source',
            'ext' => '',
        ]));
    }

    public function testValuesCannotAddDirectories(): void
    {
        $this->assertSame('ws/a-b-c.txt', ExportPathTemplate::render('{workspace}/{originalName}', [
            'workspace' => 'ws',
            'originalName' => 'a/b\\c.txt',
        ]));
        $this->assertSame('ws/x', ExportPathTemplate::render('{workspace}/{originalName}/x', [
            'workspace' => 'ws',
            'originalName' => '..',
        ]));
    }

    public function testRenderRefusesAnEmptyPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ExportPathTemplate::render('{collection}/{title}', []);
    }

    public function testUsedVariables(): void
    {
        $this->assertSame(['collection', 'assetId', 'rendition', 'ext'], ExportPathTemplate::getUsedVariables(ExportPathTemplate::DEFAULT));
        $this->assertSame(['savedSearch', 'automation', 'datetime'], ExportPathTemplate::getUsedVariables(ExportPathTemplate::REPORT_DEFAULT, ExportPathTemplate::REPORT_VARIABLES));
    }

    public function testReportVariables(): void
    {
        $this->assertNull(ExportPathTemplate::validate(ExportPathTemplate::REPORT_DEFAULT, ExportPathTemplate::REPORT_VARIABLES));
        $this->assertNull(ExportPathTemplate::validate('reports/{date}/{runId}.xlsx', ExportPathTemplate::REPORT_VARIABLES));
        // The variables of an asset file are not available to a report, and conversely
        $this->assertStringContainsString('{assetId}', (string) ExportPathTemplate::validate('{assetId}.xlsx', ExportPathTemplate::REPORT_VARIABLES));
        $this->assertNotNull(ExportPathTemplate::validate('{automation}.xlsx'));

        $this->assertSame('my-search/daily-20261110-083000.xlsx', ExportPathTemplate::render(ExportPathTemplate::REPORT_DEFAULT, [
            'savedSearch' => 'my-search',
            'automation' => 'daily',
            'datetime' => '20261110-083000',
        ], ExportPathTemplate::REPORT_VARIABLES));
        // A variable of another set is left as is
        $this->assertSame('{assetId}.xlsx', ExportPathTemplate::render('{assetId}.xlsx', ['assetId' => 'a1'], ExportPathTemplate::REPORT_VARIABLES));
    }
}
