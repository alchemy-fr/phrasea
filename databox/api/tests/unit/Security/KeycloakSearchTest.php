<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use Alchemy\AuthBundle\Repository\KeycloakSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class KeycloakSearchTest extends TestCase
{
    #[DataProvider('getCases')]
    public function testInfix(string $query, ?string $expected): void
    {
        $this->assertSame($expected, KeycloakSearch::infix($query));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function getCases(): array
    {
        return [
            'word' => ['jo', '*jo*'],
            'domain' => ['acme.com', '*acme.com*'],
            'several words' => ['jean  dupont', '*jean* *dupont*'],
            'surrounding blanks' => ["  jean\tdupont ", '*jean* *dupont*'],
            'explicit prefix' => ['jo*', 'jo*'],
            'explicit suffix' => ['*acme', '*acme'],
            'exact match' => ['"john"', '"john"'],
            'lone quote' => ['"', '*"*'],
            'mixed syntax' => ['"john" acme*  dup', '"john" acme* *dup*'],
            'empty' => ['', null],
            'blank' => ['   ', null],
        ];
    }
}
