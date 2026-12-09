<?php

declare(strict_types=1);

namespace App\Tests\Unit\Import;

use App\Service\Import\Exception\InvalidImportEntryException;
use App\Service\Import\ImportEntryNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportEntryNormalizerTest extends TestCase
{
    public function testKnownFieldsAreKeptAndUnknownOnesIgnored(): void
    {
        $normalized = (new ImportEntryNormalizer())->normalize([
            'key' => 123,
            'externalId' => ' ext-1 ',
            'name' => 'Sunset',
            'path' => ' Sport / /Football/ ',
            'privacy' => 'public',
            'attributes' => ['title' => 'Sunset', 'keywords' => ['sea', 'sky'], 'description:fr' => 'Coucher', 'empty' => null],
            'sourceUrl' => 'https://cdn.example.com/a.jpg',
            'sourceName' => 'a.jpg',
            'sourceType' => 'image/jpeg',
            'previewUrl' => 'https://cdn.example.com/a-preview.jpg',
            'renditions' => ['thumbnail' => 'http://cdn.example.com/a-thumb.jpg'],
            'futureField' => true,
        ]);

        $this->assertSame([
            'key' => '123',
            'externalId' => 'ext-1',
            'name' => 'Sunset',
            'path' => ['Sport', 'Football'],
            'sourceName' => 'a.jpg',
            'sourceType' => 'image/jpeg',
            'sourceUrl' => 'https://cdn.example.com/a.jpg',
            'previewUrl' => 'https://cdn.example.com/a-preview.jpg',
            'privacy' => 'public',
            'attributes' => ['title' => 'Sunset', 'keywords' => ['sea', 'sky'], 'description:fr' => 'Coucher'],
            'renditions' => ['thumbnail' => 'http://cdn.example.com/a-thumb.jpg'],
        ], $normalized);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidEntries(): iterable
    {
        yield 'nothing to import' => [['key' => 'a'], 'must have a "sourceUrl"'];
        yield 'empty renditions only' => [['renditions' => []], 'must have a "sourceUrl"'];
        yield 'collection and path' => [['name' => 'a', 'collection' => 'c', 'path' => 'A/B'], '"collection" and "path" cannot be used together'];
        yield 'empty path' => [['name' => 'a', 'path' => ' / '], '"path" must contain at least one collection name'];
        yield 'not a string' => [['name' => ['a']], '"name" must be a string'];
        yield 'not an HTTP URL' => [['sourceUrl' => 'file:///etc/passwd'], '"sourceUrl" must be an HTTP(S) URL'];
        yield 'invalid URL' => [['previewUrl' => 'https://'], '"previewUrl" must be an HTTP(S) URL'];
        yield 'invalid rendition URL' => [['renditions' => ['preview' => 'ftp://host/a.jpg']], '"renditions.preview" must be an HTTP(S) URL'];
        yield 'renditions not an object' => [['renditions' => ['https://cdn.example.com/a.jpg']], '"renditions" must be an object'];
        yield 'tags' => [['name' => 'a', 'tags' => ['sea']], '"tags" is no longer supported: use the attribute of the entity list'];
        yield 'empty tags' => [['name' => 'a', 'tags' => []], '"tags" is no longer supported'];
        yield 'invalid privacy' => [['name' => 'a', 'privacy' => 1.5], '"privacy" must be an integer or a privacy label'];
        yield 'attributes not an object' => [['name' => 'a', 'attributes' => ['a', 'b']], '"attributes" must be an object'];
        yield 'nested attribute value' => [['name' => 'a', 'attributes' => ['title' => ['a' => 'b']]], 'Attribute "title"'];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('provideInvalidEntries')]
    public function testInvalidEntry(array $entry, string $expectedMessage): void
    {
        $this->expectException(InvalidImportEntryException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ImportEntryNormalizer())->normalize($entry);
    }

    public function testChecksum(): void
    {
        $normalizer = new ImportEntryNormalizer();
        $md5 = '5d41402abc4b2a76b9719d911017c592';

        $this->assertSame('md5:'.$md5, $normalizer->normalize([
            'sourceUrl' => 'https://cdn.example.com/a.jpg',
            'checksum' => strtoupper($md5),
        ], 'md5')['checksum']);
        $this->assertSame('md5:'.$md5, $normalizer->normalize([
            'sourceUrl' => 'https://cdn.example.com/a.jpg',
            'checksum' => 'MD5:'.$md5,
        ])['checksum']);
        // Nothing to check without a file
        $this->assertArrayNotHasKey('checksum', $normalizer->normalize(['name' => 'a', 'checksum' => 'md5:'.$md5]));
        $this->assertSame(['name' => 'a'], $normalizer->normalize(['name' => 'a'], checksumRequired: true));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidChecksums(): iterable
    {
        yield 'invalid' => [['sourceUrl' => 'https://cdn.example.com/a.jpg', 'checksum' => 'abc'], '"checksum": Invalid sha256 checksum'];
        yield 'unknown algorithm' => [['sourceUrl' => 'https://cdn.example.com/a.jpg', 'checksum' => 'crc32:abc'], '"checksum": Unsupported checksum algorithm "crc32"'];
        yield 'required' => [['sourceUrl' => 'https://cdn.example.com/a.jpg'], '"checksum" is required'];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('provideInvalidChecksums')]
    public function testInvalidChecksum(array $entry, string $expectedMessage): void
    {
        $this->expectException(InvalidImportEntryException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ImportEntryNormalizer())->normalize($entry, checksumRequired: true);
    }

    public function testRemotePathIsOnlyReadFromARemoteInbox(): void
    {
        $normalizer = new ImportEntryNormalizer();

        $this->assertSame(['remotePath' => 'in/a.jpg'], $normalizer->normalize(['remotePath' => ' in/a.jpg '], allowRemotePath: true));

        $this->expectException(InvalidImportEntryException::class);
        $this->expectExceptionMessage('must have a "sourceUrl"');
        $normalizer->normalize(['remotePath' => 'in/a.jpg']);
    }

    public function testRemotePathAndSourceUrl(): void
    {
        $this->expectException(InvalidImportEntryException::class);
        $this->expectExceptionMessage('"remotePath" and "sourceUrl" cannot be used together');

        (new ImportEntryNormalizer())->normalize(['remotePath' => 'a.jpg', 'sourceUrl' => 'https://cdn.example.com/a.jpg'], allowRemotePath: true);
    }
}
