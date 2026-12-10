<?php

declare(strict_types=1);

namespace App\Elasticsearch\AQL\Function;

use App\Elasticsearch\AQL\InvalidAQLException;

final readonly class NowFunction implements AQLFunctionInterface
{
    /**
     * @param list<mixed> $arguments
     */
    public function resolve(array $arguments): mixed
    {
        return time();
    }

    public static function getName(): string
    {
        return 'now';
    }

    /**
     * @return list<Argument>
     */
    public static function getArguments(): array
    {
        return [];
    }

    public function getScript(array $arguments): string
    {
        throw new InvalidAQLException(sprintf('Function "%s" is not supported in script conditions', self::getName()));
    }

    public function getScriptDeclaration(): ?string
    {
        return null;
    }
}
