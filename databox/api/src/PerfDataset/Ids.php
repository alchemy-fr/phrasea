<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Deterministic UUIDs: TTSSSSSS-AAAA-4AAA-8AAA-RRRRRRRRRRRR.
 *
 * T is the table tag, S the seed, A a 40-bit index (the asset index for the rows of an
 * asset, a counter otherwise) and R the rank of the row. Version and variant nibbles are
 * the ones of a UUID v4, the only shape the strict validators accept.
 *
 * The ids of a table grow with the index: the B-tree indexes are filled by appending,
 * which keeps a multi-billion-row load at a constant speed. No table or dump part can
 * collide with another, so the parts are generated and loaded independently.
 */
final class Ids
{
    public const int WORKSPACE = 0x01;
    public const int COLLECTION = 0x02;
    public const int STORY_COLLECTION = 0x03;
    public const int ASSET = 0x04;
    public const int FILE = 0x05;
    public const int STATIC_FILE = 0x06;
    public const int FILE_METADATA = 0x07;
    public const int FILE_OVERRIDDEN_METADATA = 0x08;
    public const int FILE_ANALYSIS = 0x09;
    public const int ATTRIBUTE = 0x0A;
    public const int ASSET_RENDITION = 0x0B;
    public const int COLLECTION_ASSET = 0x0C;
    public const int ATTRIBUTE_DEFINITION = 0x0D;
    public const int ATTRIBUTE_ENTITY = 0x0E;
    public const int DOC_UNIQUE = 0x0F;
    /**
     * Every other table: its rows are numbered by a counter of their own.
     */
    public const int OTHER = 0x10;

    public const string ZERO_ROW = '000000000000';

    private readonly string $seedHex;

    /** @var array<string, int> */
    private array $counters = [];

    /**
     * @param int $space rank given to the ids of the counters: the footer of a dump takes another
     *                   one than its header, since both number their rows from zero
     */
    public function __construct(int $seed, private readonly int $space = 0)
    {
        $this->seedHex = sprintf('%06x', $seed & 0xFFFFFF);
    }

    /**
     * Leading part of the ids of a table, up to the index.
     */
    public function prefix(int $table): string
    {
        return sprintf('%02x%s-', $table, $this->seedHex);
    }

    /**
     * Middle part of an id: the index, with the version and variant nibbles.
     */
    public static function mid(int $index): string
    {
        return sprintf('%04x-4%03x-8%03x-', ($index >> 24) & 0xFFFF, ($index >> 12) & 0xFFF, $index & 0xFFF);
    }

    public function id(int $table, int $index, int $row = 0): string
    {
        return $this->prefix($table).self::mid($index).sprintf('%012x', $row);
    }

    /**
     * Next id of a counter. Tables without a tag of their own share the OTHER tag, the
     * name of the counter being hashed into the index.
     */
    public function next(string $counter): string
    {
        $n = $this->counters[$counter] ?? 0;
        $this->counters[$counter] = $n + 1;

        return $this->id(self::OTHER, ((crc32($counter) & 0xFFFF) << 24) | $n, $this->space);
    }

    /**
     * Id a counter gave (or will give) at a rank: how a file of the dump references the rows of another one.
     */
    public static function nth(int $seed, string $counter, int $n, int $space = 0): string
    {
        return new self($seed)->id(self::OTHER, ((crc32($counter) & 0xFFFF) << 24) | $n, $space);
    }

    /**
     * Next id of a counter in a table having its own tag.
     */
    public function nextOf(int $table): string
    {
        $key = '#'.$table;
        $n = $this->counters[$key] ?? 0;
        $this->counters[$key] = $n + 1;

        return $this->id($table, $n, $this->space);
    }
}
