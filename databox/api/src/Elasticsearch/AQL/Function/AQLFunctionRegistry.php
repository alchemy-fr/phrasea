<?php

declare(strict_types=1);

namespace App\Elasticsearch\AQL\Function;

final class AQLFunctionRegistry
{
    /**
     * @var array<string, AQLFunctionInterface>
     */
    private array $functions = [];

    public function __construct()
    {
        $this->register(new NowFunction());
        $this->register(new DateAddFunction());
        $this->register(new DateSubFunction());
        $this->register(new SubstringFunction());
        $this->register(new ConcatFunction());
    }

    public function register(AQLFunctionInterface $function): void
    {
        $this->functions[$function::getName()] = $function;
    }

    public function getFunction(string $name): ?AQLFunctionInterface
    {
        return $this->functions[$name] ?? null;
    }
}
