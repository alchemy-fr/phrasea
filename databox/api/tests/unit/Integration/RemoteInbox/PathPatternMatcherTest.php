<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\RemoteInbox;

use App\Integration\Core\RemoteInbox\PathPatternMatcher;
use PHPUnit\Framework\TestCase;

final class PathPatternMatcherTest extends TestCase
{
    public function testIsValid(): void
    {
        $this->assertTrue(PathPatternMatcher::isValid('^a/#b\.jpg$'));
        $this->assertFalse(PathPatternMatcher::isValid('(unclosed'));
    }

    public function testMatchesAny(): void
    {
        $this->assertTrue(PathPatternMatcher::matchesAny(['\.png$', '\.jpe?g$'], 'a/b.jpg'));
        $this->assertFalse(PathPatternMatcher::matchesAny(['\.png$'], 'a/b.jpg'));
        $this->assertFalse(PathPatternMatcher::matchesAny([], 'a/b.jpg'));
    }

    public function testExtract(): void
    {
        $this->assertSame([
            'path' => 'acme/SS26/AB12_front.jpg',
            'dir' => 'acme/SS26',
            'filename' => 'AB12_front.jpg',
            'basename' => 'AB12_front',
            'extension' => 'jpg',
            'brand' => 'acme',
            'season' => 'SS26',
            'sku' => 'AB12',
        ], PathPatternMatcher::extract([
            '^(?<nomatch>x)/',
            '^(?<brand>[^/]+)/(?<season>[^/]+)/(?<sku>[A-Z0-9]+)_(?<view>z)?',
            '^(?<other>.+)$',
        ], 'acme/SS26/AB12_front.jpg'));
    }

    public function testStandardFieldsOfAFileAtTheRoot(): void
    {
        $this->assertSame([
            'path' => 'README',
            'dir' => '',
            'filename' => 'README',
            'basename' => 'README',
            'extension' => '',
        ], PathPatternMatcher::getStandardFields('README'));
    }
}
