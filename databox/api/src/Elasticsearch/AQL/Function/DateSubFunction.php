<?php

declare(strict_types=1);

namespace App\Elasticsearch\AQL\Function;

final readonly class DateSubFunction extends AbstractDateFunction
{
    /**
     * @param list<mixed> $arguments
     */
    public function resolve(array $arguments): mixed
    {
        return $this->normalizeDate($arguments[0])->sub($this->createInterval($arguments[1]));
    }

    public static function getName(): string
    {
        return 'date_sub';
    }

    /**
     * @return list<Argument>
     */
    public static function getArguments(): array
    {
        return [
            new Argument('date', TypeEnum::DATE, 'The date to which the interval will be subtracted.'),
            new Argument('interval', TypeEnum::STRING, 'The interval to sub.'),
        ];
    }
}
