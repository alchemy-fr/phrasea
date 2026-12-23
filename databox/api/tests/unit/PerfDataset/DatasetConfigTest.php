<?php

declare(strict_types=1);

namespace App\Tests\Unit\PerfDataset;

use App\PerfDataset\DatasetConfig;
use App\PerfDataset\KeycloakProvisioner;
use App\PerfDataset\PgImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatasetConfigTest extends TestCase
{
    public function testPresetFollowsTheNumberOfAssets(): void
    {
        $this->assertSame('rich', DatasetConfig::presetFor(1_000_000));
        $this->assertSame('standard', DatasetConfig::presetFor(1_000_001));
        $this->assertSame('standard', DatasetConfig::presetFor(20_000_000));
        $this->assertSame('lean', DatasetConfig::presetFor(300_000_000));
    }

    public function testPartsAndFiles(): void
    {
        $config = self::config(600_001, partSize: 250_000);

        $this->assertSame(3, $config->partCount());
        $this->assertSame(['00-header.sql.gz', '10-assets-000000.sql.gz', '10-assets-000001.sql.gz', '10-assets-000002.sql.gz', '90-footer.sql.gz'], $config->files());
        $this->assertSame(1, self::config(250_000, partSize: 250_000)->partCount());
        $this->assertSame('00-header.sql', self::config(1000, gzipLevel: 0)->headerFile());
        // Loaded by a shell glob: the names sort in load order
        $files = $config->files();
        sort($files);
        $this->assertSame($config->files(), $files);
    }

    public function testCapsNeverExceedTheAssets(): void
    {
        $this->assertSame(200, self::config(1_000_000)->cap(200));
        $this->assertSame(150, self::config(150)->cap(200));
        $this->assertSame(2000, self::config(1_000_000, capScale: 10.0)->cap(200));
        $this->assertSame(1, self::config(1_000_000, capScale: 0.0)->cap(200));
    }

    public function testBytesToWriteLeaveOutThePartsAlreadyWritten(): void
    {
        $config = self::config(600_001, partSize: 250_000);
        $directory = sys_get_temp_dir().'/perf-dataset-'.bin2hex(random_bytes(4));
        mkdir($directory);
        try {
            $this->assertSame($config->estimate()['gz'], $config->bytesToWrite($directory));

            file_put_contents($directory.'/'.$config->partFile(1), str_repeat('x', 1000));
            file_put_contents($directory.'/'.$config->headerFile(), str_repeat('x', 500));
            $this->assertSame($config->estimate()['gz'] - 1000, $config->bytesToWrite($directory));
        } finally {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    }

    public function testManifestRoundTrip(): void
    {
        $config = self::config(5000);

        $this->assertEquals($config, DatasetConfig::fromArray(json_decode(json_encode($config->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)));
    }

    #[DataProvider('provideInvalidPartSizes')]
    public function testPartSizeKeepsStoriesInsideAPart(int $partSize): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::config(5000, partSize: $partSize);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideInvalidPartSizes(): iterable
    {
        yield 'not a multiple of 1000' => [1500];
        yield 'no asset per part' => [0];
        yield 'negative' => [-1000];
    }

    public function testUsersAreSpreadOverTheGroups(): void
    {
        $memberships = array_map(static fn (int $user): array => DatasetConfig::groupIndexesOfUser($user, 8), range(0, 39));

        $this->assertContains([], $memberships);
        $this->assertNotEmpty(array_filter($memberships, static fn (array $groups): bool => 2 === count($groups)));
        $this->assertEqualsCanonicalizing(range(0, 7), array_values(array_unique(array_merge(...$memberships))));
    }

    public function testSchemaDifferencesAreNamed(): void
    {
        $dump = ['asset' => ['id', 'key'], 'collection_access' => ['collection_id'], 'gone' => ['id']];
        $database = ['asset' => ['id', 'status'], 'collection_access' => ['id', 'collection_id'], 'added' => ['id'], 'cache_items' => ['item_id']];

        $this->assertSame([
            'column "asset"."status" is not in the dump',
            'column "asset"."key" is not in the database',
            'table "added" is not in the dump',
            'table "gone" is not in the database',
        ], PgImporter::compareColumns($dump, $database));
        $this->assertSame([], PgImporter::compareColumns(['asset' => ['id']], ['asset' => ['id'], 'messenger_messages' => ['id']]));
    }

    private static function config(int $assets, int $partSize = 250_000, int $gzipLevel = 1, float $capScale = 1.0): DatasetConfig
    {
        $accounts = KeycloakProvisioner::synthetic(6, 3, 'perf-', 1);

        return new DatasetConfig($assets, 1, 'rich', DatasetConfig::TIER_RICH, 1.0, 4, 1.0, 200, $partSize, $gzipLevel, $capScale, 1_780_000_000, $accounts['users'], $accounts['groups']);
    }
}
