<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Everything a dump depends on. Written to the manifest of the dump, so that every worker
 * process and a later import rebuild exactly the same dataset.
 */
final readonly class DatasetConfig
{
    public const string MANIFEST = 'manifest.json';

    public const int TIER_LEAN = 0;
    public const int TIER_STANDARD = 1;
    public const int TIER_RICH = 2;

    /**
     * tier: which attribute definitions get values; renditions: rows per asset, source included;
     * metadata: share of the source files carrying metadata; storyEvery: one story every N assets;
     * the last three are rough per-asset sizes in bytes (compressed dump, raw dump, database).
     */
    public const array PRESETS = [
        'rich' => ['tier' => self::TIER_RICH, 'renditions' => 4, 'metadata' => 1.0, 'storyEvery' => 200, 'rows' => 38, 'gz' => 1800, 'raw' => 10900, 'db' => 12500],
        'standard' => ['tier' => self::TIER_STANDARD, 'renditions' => 2, 'metadata' => 0.25, 'storyEvery' => 500, 'rows' => 28, 'gz' => 1150, 'raw' => 7200, 'db' => 8600],
        'lean' => ['tier' => self::TIER_LEAN, 'renditions' => 1, 'metadata' => 0.02, 'storyEvery' => 1000, 'rows' => 13, 'gz' => 710, 'raw' => 3450, 'db' => 4400],
    ];

    /**
     * Years covered by the creation dates of the assets.
     */
    public const int SPAN_YEARS = 5;

    /**
     * @param list<array{id: string, username: string}> $users  the first one owns the workspace
     * @param list<array{id: string, name: string}>     $groups
     */
    public function __construct(
        public int $assets,
        public int $seed,
        public string $preset,
        public int $tier,
        public float $attributeFill,
        public int $renditions,
        public float $metadataRatio,
        public int $storyEvery,
        public int $partSize,
        public int $gzipLevel,
        public float $capScale,
        public int $endAt,
        public array $users,
        public array $groups,
    ) {
        if ($assets < 1) {
            throw new \InvalidArgumentException('At least one asset is required');
        }
        if ($partSize < 1000 || 0 !== $partSize % 1000) {
            throw new \InvalidArgumentException('The part size must be a positive multiple of 1000');
        }
        if (count($users) < 4 || count($groups) < 2) {
            throw new \InvalidArgumentException('At least 4 users and 2 groups are required');
        }
    }

    public static function presetFor(int $assets): string
    {
        return match (true) {
            $assets <= 1_000_000 => 'rich',
            $assets <= 20_000_000 => 'standard',
            default => 'lean',
        };
    }

    /**
     * Groups of a user, by index: a user out of five belongs to none, one out of five to two.
     *
     * @return list<int>
     */
    public static function groupIndexesOfUser(int $userIndex, int $groupCount): array
    {
        return match ($userIndex % 5) {
            3 => [],
            1 => array_values(array_unique([$userIndex % $groupCount, ($userIndex * 3 + 1) % $groupCount])),
            default => [$userIndex % $groupCount],
        };
    }

    public function partCount(): int
    {
        return intdiv($this->assets - 1, $this->partSize) + 1;
    }

    public function startAt(): int
    {
        return $this->endAt - self::SPAN_YEARS * 365 * 86400;
    }

    /**
     * Rows of a table whose size does not follow the number of assets.
     */
    public function cap(int $base): int
    {
        return max(1, (int) min($this->assets, $base * $this->capScale));
    }

    public function extension(): string
    {
        return $this->gzipLevel > 0 ? '.sql.gz' : '.sql';
    }

    public function headerFile(): string
    {
        return '00-header'.$this->extension();
    }

    public function partFile(int $part): string
    {
        return sprintf('10-assets-%06d%s', $part, $this->extension());
    }

    public function footerFile(): string
    {
        return '90-footer'.$this->extension();
    }

    /**
     * @return list<string> the files of the dump, in load order
     */
    public function files(): array
    {
        $files = [$this->headerFile()];
        for ($part = 0; $part < $this->partCount(); ++$part) {
            $files[] = $this->partFile($part);
        }
        $files[] = $this->footerFile();

        return $files;
    }

    /**
     * @return array{rows: int, gz: int, raw: int, db: int} rough totals: rows, then bytes
     */
    public function estimate(): array
    {
        $preset = self::PRESETS[$this->preset] ?? self::PRESETS['standard'];
        $scale = 0.4 + 0.6 * $this->attributeFill;

        return [
            'rows' => (int) ($this->assets * $preset['rows'] * $scale),
            'gz' => (int) ($this->assets * $preset['gz'] * $scale),
            'raw' => (int) ($this->assets * $preset['raw'] * $scale),
            'db' => (int) ($this->assets * $preset['db'] * $scale),
        ];
    }

    /**
     * Bytes the dump still needs on the disk: its estimated size, less the parts already in the
     * directory (kept by --resume).
     */
    public function bytesToWrite(string $directory): int
    {
        $estimate = $this->estimate();
        $bytes = $this->gzipLevel > 0 ? $estimate['gz'] : $estimate['raw'];
        for ($part = 0; $part < $this->partCount(); ++$part) {
            $path = $directory.'/'.$this->partFile($part);
            if (is_file($path)) {
                $bytes -= (int) filesize($path);
            }
        }

        return max(0, $bytes);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['assets'],
            (int) $data['seed'],
            (string) $data['preset'],
            (int) $data['tier'],
            (float) $data['attributeFill'],
            (int) $data['renditions'],
            (float) $data['metadataRatio'],
            (int) $data['storyEvery'],
            (int) $data['partSize'],
            (int) $data['gzipLevel'],
            (float) $data['capScale'],
            (int) $data['endAt'],
            $data['users'],
            $data['groups'],
        );
    }

    public static function read(string $directory): self
    {
        return self::fromArray(self::readManifest($directory)['config']);
    }

    /**
     * Whether the dump in the directory was started with the columns of the current schema: the
     * parts written by an earlier run cannot be mixed with parts of another schema.
     */
    public static function hasCurrentColumns(string $directory): bool
    {
        return DatasetSchema::COLUMNS === (self::readManifest($directory)['columns'] ?? null);
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function write(string $directory, array $extra = []): void
    {
        file_put_contents($directory.'/'.self::MANIFEST, json_encode([
            'config' => $this->toArray(),
            'columns' => DatasetSchema::COLUMNS,
            ...$extra,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private static function readManifest(string $directory): array
    {
        $path = $directory.'/'.self::MANIFEST;
        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('No manifest in "%s"', $directory));
        }

        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
