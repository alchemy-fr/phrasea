<?php

declare(strict_types=1);

namespace App\Tests\Unit\OpenApi;

use Alchemy\TestBundle\Helper\OpenApiMarkupFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenApiMarkupFinderTest extends TestCase
{
    /**
     * @param array<string, mixed> $document
     * @param list<string>         $expected
     */
    #[DataProvider('documentProvider')]
    public function testFind(array $document, array $expected): void
    {
        self::assertSame($expected, OpenApiMarkupFinder::find($document));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function documentProvider(): iterable
    {
        $operation = static fn (array $operation): array => ['paths' => ['/uploads/{id}/parts' => ['post' => $operation]]];

        yield 'bare placeholder in a description' => [
            $operation(['description' => 'Every part PUT must send the header "Content-Type: <partContentType>".']),
            ['/paths/~1uploads~1{id}~1parts/post/description: <partContentType>'],
        ];

        yield 'placeholder in inline code' => [
            $operation(['description' => 'Every part PUT must send the header `Content-Type: <partContentType>`.']),
            [],
        ];

        yield 'placeholder in a fenced code block' => [
            $operation(['description' => "Send:\n\n```http\nContent-Type: <partContentType>\n```\n\nfor every part."]),
            [],
        ];

        yield 'comparison signs' => [
            $operation(['description' => 'Refused when a < b, when the size is <= 3 or > 5, and when 1<2.']),
            [],
        ];

        yield 'summary' => [
            $operation(['summary' => 'Get the URLs of <id>.']),
            ['/paths/~1uploads~1{id}~1parts/post/summary: <id>'],
        ];

        yield 'HTML, closing tags and several placeholders' => [
            $operation(['parameters' => [['name' => 'query', 'description' => 'A <b>tag</b>, or "<namespace>:<tag prefix>"']]]),
            ['/paths/~1uploads~1{id}~1parts/post/parameters/0/description: <b>, </b>, <namespace>, <tag prefix>'],
        ];

        yield 'values of the API' => [
            ['components' => ['schemas' => ['Page' => [
                'type' => 'object',
                'example' => ['description' => '<p>Hello</p>'],
                'properties' => [
                    'body' => [
                        'type' => 'string',
                        'example' => '<p>Hello</p>',
                        'examples' => [['summary' => '<p>Hello</p>']],
                        'default' => '<p></p>',
                        'enum' => ['<p></p>'],
                        'const' => '<p></p>',
                    ],
                ],
            ]]]],
            [],
        ];

        yield 'properties named as a keyword' => [
            ['components' => ['schemas' => ['Page' => [
                'type' => 'object',
                'properties' => [
                    'summary' => ['type' => 'string', 'example' => '<p>Hello</p>'],
                    'description' => ['type' => 'string', 'description' => 'The <html> of the page'],
                    'default' => ['type' => 'object', 'properties' => [
                        'example' => ['type' => 'string', 'description' => 'As <locale>'],
                    ]],
                ],
            ]]]],
            [
                '/components/schemas/Page/properties/description/description: <html>',
                '/components/schemas/Page/properties/default/properties/example/description: <locale>',
            ],
        ];
    }
}
