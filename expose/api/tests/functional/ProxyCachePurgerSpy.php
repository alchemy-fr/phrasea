<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Http\Cache\ProxyCachePurger;

/**
 * Records the routes to purge instead of purging them.
 */
final class ProxyCachePurgerSpy extends ProxyCachePurger
{
    /**
     * @var list<string> each purged route, as "<route name>:<parameter values>"
     */
    public array $purged = [];

    public function __construct()
    {
    }

    public function purgeRoute(string $routeName, array $parameter = []): void
    {
        $this->purged[] = implode(':', [$routeName, ...array_values($parameter)]);
    }
}
