<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\RemoteInbox;

use App\Integration\Core\RemoteInbox\ManifestReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManifestReaderTest extends TestCase
{
    public function testCsv(): void
    {
        $content = "\xEF\xBB\xBF\nfile;title;keywords\r\na.jpg;Sunset;\"sea, sky\"\n\nb.jpg; ;x\n";

        $this->assertSame([
            ['file' => 'a.jpg', 'title' => 'Sunset', 'keywords' => 'sea, sky'],
            ['file' => 'b.jpg', 'keywords' => 'x'],
        ], ManifestReader::read($content, 'in/manifest.CSV'));
    }

    public function testCsvWithAGivenDelimiter(): void
    {
        $this->assertSame([
            ['file' => 'a.jpg', 'title' => 'a;b'],
        ], ManifestReader::read("file|title\na.jpg|a;b\n", 'manifest.csv', '|'));
        $this->assertSame([], ManifestReader::read("\n", 'manifest.csv'));
    }

    public function testNdjson(): void
    {
        $this->assertSame([
            ['file' => 'a.jpg'],
            ['file' => 'b.jpg', 'attributes' => ['title' => 'B']],
        ], ManifestReader::read("{\"file\":\"a.jpg\"}\r\n\n{\"file\":\"b.jpg\",\"attributes\":{\"title\":\"B\"}}", 'manifest.jsonl'));
    }

    public function testJson(): void
    {
        $this->assertSame([['file' => 'a.jpg']], ManifestReader::read('[{"file":"a.jpg"}]', 'manifest.json'));
        $this->assertSame([['file' => 'a.jpg']], ManifestReader::read('{"assets":[{"file":"a.jpg"}]}', 'manifest.json'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideInvalidManifests(): iterable
    {
        yield 'format' => ['a', 'manifest.txt', 'Unsupported manifest format "manifest.txt"'];
        yield 'invalid NDJSON' => ["{\"file\":\"a\"}\n{oops", 'manifest.ndjson', 'Invalid JSON (line 2)'];
        yield 'NDJSON list' => ['["a"]', 'manifest.ndjson', 'Invalid manifest (line 1): a JSON object is expected'];
        yield 'JSON object' => ['{"file":"a.jpg"}', 'manifest.json', 'must contain a list of objects'];
        yield 'JSON scalar row' => ['["a.jpg"]', 'manifest.json', 'Invalid manifest (entry 1)'];
    }

    #[DataProvider('provideInvalidManifests')]
    public function testInvalidManifest(string $content, string $path, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        ManifestReader::read($content, $path);
    }
}
