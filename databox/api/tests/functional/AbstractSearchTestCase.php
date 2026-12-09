<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Functional\Search\SearchTestTrait;
use Symfony\Component\HttpKernel\KernelInterface;

abstract class AbstractSearchTestCase extends AbstractDataboxTestCase
{
    use SearchTestTrait;

    /**
     * @param array<string, mixed> $options
     */
    #[\Override]
    protected static function bootKernel(array $options = []): KernelInterface
    {
        if (static::$kernel) {
            return static::$kernel;
        }
        $kernel = static::bootKernelWithFixtures($options);
        self::bootSearch($kernel);

        return $kernel;
    }
}
