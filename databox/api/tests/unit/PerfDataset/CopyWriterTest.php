<?php

declare(strict_types=1);

namespace App\Tests\Unit\PerfDataset;

use App\PerfDataset\CopyWriter;
use App\PerfDataset\DumpReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CopyWriterTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/perf-dataset-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    #[DataProvider('provideValues')]
    public function testValueIsDecodedBack(mixed $value, ?string $expected): void
    {
        $this->assertSame([$expected], DumpReader::decode(CopyWriter::value($value)));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function provideValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'true' => [true, 't'];
        yield 'false' => [false, 'f'];
        yield 'int' => [42, '42'];
        yield 'float' => [0.25, '0.25'];
        yield 'tab, line breaks and backslash' => ["a\tb\nc\rd\\e", "a\tb\nc\rd\\e"];
        yield 'a literal \N is not NULL' => ['\N', '\N'];
        yield 'unicode' => ['Événement 😀', 'Événement 😀'];
        yield 'json keeps slashes, unicode and float zeros' => [['url' => 'https://a/b', 'é' => 1.0, 't' => "x\ty"], '{"url":"https://a/b","é":1.0,"t":"x\ty"}'];
        yield 'empty array' => [[], '[]'];
    }

    #[DataProvider('provideExtensions')]
    public function testFileIsReadBack(string $extension, int $gzipLevel): void
    {
        $path = $this->directory.'/part'.$extension;
        $writer = new CopyWriter($path, $gzipLevel);
        $writer->comment("a comment\non two lines");
        // Written before its parent table: the flush puts the blocks back in the order of the foreign keys
        $writer->row('workspace_env', ['id' => 'e1', 'workspace_id' => 'w1', 'name' => 'A', 'value' => "tab\there", 'created_at' => 'now', 'updated_at' => 'now']);
        $writer->row('workspace', ['id' => 'w1', 'name' => 'Workspace', 'config' => ['a' => true], 'public' => false]);
        $writer->statement('UPDATE "workspace" SET "name" = \'x\'');
        $this->assertFileDoesNotExist($path);

        $counts = $writer->close();

        $this->assertSame(['workspace_env' => 1, 'workspace' => 1], $counts);
        $this->assertFileExists($path);
        $this->assertFileDoesNotExist($path.'.tmp');

        $blocks = [];
        $statements = [];
        DumpReader::read($path, static function (string $table, string $quotedColumns, string $lines) use (&$blocks): void {
            $blocks[] = [$table, array_combine(DumpReader::columnNames($quotedColumns), DumpReader::decode($lines))];
        }, static function (string $sql) use (&$statements): void {
            $statements[] = $sql;
        });

        $this->assertSame(['workspace', 'workspace_env'], array_column($blocks, 0));
        $this->assertSame('{"a":true}', $blocks[0][1]['config']);
        $this->assertSame('f', $blocks[0][1]['public']);
        $this->assertNull($blocks[0][1]['deleted_at']);
        $this->assertSame("tab\there", $blocks[1][1]['value']);
        $this->assertSame(['UPDATE "workspace" SET "name" = \'x\';'], $statements);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideExtensions(): iterable
    {
        yield 'gzip' => ['.sql.gz', 1];
        yield 'plain' => ['.sql', 0];
    }

    public function testBigBlockIsReadInChunksOfWholeRows(): void
    {
        $path = $this->directory.'/part.sql';
        $writer = new CopyWriter($path, 0);
        for ($i = 0; $i < 500; ++$i) {
            $writer->row('thread', ['id' => 't'.$i, 'key' => str_repeat('k', 40), 'created_at' => 'now', 'updated_at' => 'now']);
        }
        $writer->close();

        $rows = 0;
        $calls = 0;
        DumpReader::read($path, static function (string $table, string $quotedColumns, string $lines) use (&$rows, &$calls): void {
            ++$calls;
            self::assertStringEndsWith("\n", $lines);
            $rows += substr_count($lines, "\n");
        }, static fn () => null, 4096);

        $this->assertSame(500, $rows);
        $this->assertGreaterThan(1, $calls);
    }

    public function testUnknownColumnIsRefused(): void
    {
        $writer = new CopyWriter($this->directory.'/part.sql', 0);

        try {
            $this->expectException(\InvalidArgumentException::class);
            $writer->row('thread', ['id' => 't', 'nope' => 1]);
        } finally {
            $writer->close();
        }
    }

    public function testStatementMustHoldOnOneLine(): void
    {
        $writer = new CopyWriter($this->directory.'/part.sql', 0);

        try {
            $this->expectException(\InvalidArgumentException::class);
            $writer->statement("UPDATE a\nSET b = 1");
        } finally {
            $writer->close();
        }
    }

    public function testTruncatedBlockIsDetected(): void
    {
        $path = $this->directory.'/part.sql';
        file_put_contents($path, "COPY \"thread\" (\"id\") FROM stdin;\nt1\n");

        $this->expectException(\RuntimeException::class);
        DumpReader::read($path, static fn () => null, static fn () => null);
    }
}
