<?php

declare(strict_types=1);

namespace App\Elasticsearch\AQL\Function;

final readonly class ConcatFunction implements AQLFunctionInterface
{
    /**
     * @param list<mixed> $arguments
     */
    public function resolve(array $arguments): mixed
    {
        return sprintf('%s%s', $arguments[0], $arguments[1]);
    }

    public static function getName(): string
    {
        return 'concat';
    }

    /**
     * @return list<Argument>
     */
    public static function getArguments(): array
    {
        return [
            new Argument('left', TypeEnum::STRING, ''),
            new Argument('right', TypeEnum::STRING, ''),
        ];
    }

    public function getScript(array $arguments): string
    {
        // String concatenation accepts any value, numbers included, as sprintf() does
        return sprintf("('' + %s + %s)", $arguments[0], $arguments[1]);
    }

    public function getScriptDeclaration(): ?string
    {
        return null;
    }
}
