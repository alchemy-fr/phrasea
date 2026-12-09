<?php

declare(strict_types=1);

namespace App\Tests\Unit\Import;

use App\Service\Import\Profile\ImportEntryMapper;
use App\Service\Import\Profile\ImportProfile;
use PHPUnit\Framework\TestCase;

final class ImportEntryMapperTest extends TestCase
{
    public function testWithoutProfileRulesTheEntryIsKept(): void
    {
        $entry = ['key' => 'a', 'sourceUrl' => 'https://cdn.example.com/a.jpg', 'attributes' => ['title' => 'A']];

        $this->assertSame($entry, (new ImportEntryMapper())->map($entry, new ImportProfile()));
    }

    public function testMappingRules(): void
    {
        $profile = new ImportProfile(mapping: [
            self::rule('Ref', 'key'),
            self::rule('Url', 'sourceUrl'),
            self::rule('Titre', 'attributes.title', locale: 'fr'),
            self::rule('Mots-clés', 'attributes.keywords', split: ';'),
            self::rule('meta.photographer.name', 'attributes.credit'),
            self::rule('Folder', 'path'),
            self::rule('Missing', 'attributes.description'),
        ]);

        $entry = (new ImportEntryMapper())->map([
            'Ref' => 'SKU-1',
            'Url' => 'https://cdn.example.com/a.jpg',
            'Titre' => 'Coucher de soleil',
            'Mots-clés' => 'mer; ciel;;',
            'meta' => ['photographer' => ['name' => 'Jane']],
            'Folder' => 'Summer/2026',
            'Other' => 'kept',
        ], $profile);

        $this->assertSame([
            'meta' => ['photographer' => ['name' => 'Jane']],
            'Other' => 'kept',
            'key' => 'SKU-1',
            'sourceUrl' => 'https://cdn.example.com/a.jpg',
            'attributes' => [
                'title:fr' => 'Coucher de soleil',
                'keywords' => ['mer', 'ciel'],
                'credit' => 'Jane',
            ],
            'path' => 'Summer/2026',
        ], $entry);
    }

    public function testTwoRulesOnTheSameAttributeMakeAList(): void
    {
        $profile = new ImportProfile(mapping: [
            self::rule('Keyword1', 'attributes.keywords'),
            self::rule('Keyword2', 'attributes.keywords'),
        ]);

        $entry = (new ImportEntryMapper())->map(['Keyword1' => 'sea', 'Keyword2' => 'sky', 'attributes' => ['keywords' => 'sun']], $profile);

        $this->assertSame(['keywords' => ['sun', 'sea', 'sky']], $entry['attributes']);
    }

    public function testKeyTemplate(): void
    {
        $profile = new ImportProfile(keyTemplate: '{brand}-{Ref}', mapping: [self::rule('Ref', 'externalId')]);
        $mapper = new ImportEntryMapper();

        $this->assertSame('acme-42', $mapper->map(['brand' => 'acme', 'Ref' => 42], $profile)['key']);
        // Nothing rendered: the key of the entry is kept
        $this->assertSame('given', $mapper->map(['key' => 'given'], new ImportProfile(keyTemplate: '{missing}'))['key']);
    }

    public function testDefaultAttributes(): void
    {
        $profile = new ImportProfile(defaultAttributes: [
            ['attribute' => 'credit', 'value' => 'ACME', 'locale' => null],
            ['attribute' => 'title', 'value' => 'Untitled', 'locale' => 'fr'],
            ['attribute' => 'rights', 'value' => 'All rights reserved', 'locale' => null],
        ]);

        $entry = (new ImportEntryMapper())->map(['attributes' => ['credit' => 'Jane', 'title' => 'Sunset', 'rights' => '']], $profile);

        $this->assertSame([
            'credit' => 'Jane',
            'title' => 'Sunset',
            'rights' => 'All rights reserved',
            'title:fr' => 'Untitled',
        ], $entry['attributes']);
    }

    public function testCollectionPathOfARemoteInbox(): void
    {
        $mapper = new ImportEntryMapper();
        $raw = ['path' => 'acme/summer/a.jpg', 'dir' => 'acme/summer', 'brand' => 'acme'];

        $this->assertSame('acme/summer', $mapper->map($raw, new ImportProfile(collectionPath: '{dir}'))['path']);
        $this->assertSame('Brands/acme', $mapper->map($raw, new ImportProfile(collectionPath: '/Brands/{brand}/'))['path']);
        // The collection of the import
        $this->assertArrayNotHasKey('path', $mapper->map($raw, new ImportProfile(collectionPath: '')));
        $this->assertArrayNotHasKey('path', $mapper->map(['path' => 'a.jpg', 'dir' => ''], new ImportProfile(collectionPath: '{dir}')));
        // A collection given by the entry wins
        $this->assertArrayNotHasKey('path', $mapper->map($raw + ['collection' => 'c'], new ImportProfile(collectionPath: '{dir}')));
        // A mapping rule on "path" wins
        $this->assertSame('Other', $mapper->map($raw + ['Folder' => 'Other'], new ImportProfile(
            mapping: [self::rule('Folder', 'path')],
            collectionPath: '{dir}',
        ))['path']);
    }

    public function testRender(): void
    {
        $this->assertSame('a-x,y-1-', ImportEntryMapper::render('{a}-{list}-{n.b}-{missing}', ['a' => 'a', 'list' => ['x', 'y'], 'n' => ['b' => true]]));
        $this->assertSame('first', ImportEntryMapper::render('{a}', ['a' => 'first'], ['a' => 'second']));
        $this->assertSame('second', ImportEntryMapper::render('{a}', ['b' => 'first'], ['a' => 'second']));
    }

    /**
     * @return array{field: string, target: string, split: string|null, locale: string|null}
     */
    private static function rule(string $field, string $target, ?string $split = null, ?string $locale = null): array
    {
        return ['field' => $field, 'target' => $target, 'split' => $split, 'locale' => $locale];
    }
}
