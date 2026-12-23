# Test bundle

This trait does not provide bootKernel on purpose because you may need to add custom logic or combine other traits.
So you need to add `bootKernel` method to your (abstract) test class:

```php
namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Alchemy\TestBundle\Helper\FixturesTrait;

abstract class MyBaseTestCase extends KernelTestCase
{
    use FixturesTrait;

    protected static function bootKernel(array $options = []): KernelInterface
    {
        return static::bootKernelWithFixtures($options);
    }
}

class MyTest extends MyBaseTestCase
{
    public function testItIsWorking(): void
    {
        static::enableFixtures();
        
        $client = self::createClient();
        $client->disableReboot();
        
        $client->request(...);
    }
}
```

## SQLite middleware

The bundle registers a Doctrine middleware on the `default` connection that runs the throwaway SQLite test
database without fsync and with its journal kept in memory. SQLite ignores foreign keys (and so their
`ON DELETE CASCADE`) unless asked otherwise: enable them when the schema relies on the database to cascade.

```yaml
# config/packages/alchemy_test.yaml
when@test:
    alchemy_test:
        sqlite_middleware:
            # enabled: false
            # connections: [default]
            foreign_keys: true
```

## API tests

- `Alchemy\TestBundle\ApiTestCase`: a `WebTestCase` whose `request()` sends JSON with an optional bearer token
  (or an `[authType, token]` pair).
- `Alchemy\TestBundle\Helper\ApiTestTrait`: `UUID_REGEX`, `assertMatchesUuid()` and `findOneBy()`, on top of
  `TestServicesTrait` (`getService()`, `getEntityManager()`…). Use it with the `ApiTestCase` of API Platform.
- `Alchemy\TestBundle\OpenApiDescriptionsTestCase`: extend it with an empty class in an API to check that no
  description or summary of its OpenAPI document has a `<word>` outside code (`Helper\OpenApiMarkupFinder`):
  the documentation builder compiles them as MDX.

## Compact PHPUnit output

`Alchemy\TestBundle\PHPUnit\CompactResultExtension` drops the per-test progress output, keeps the full defect
traces and ends with a one-line-per-defect recap, so that a truncated log (`| tail -50`) still names every failing
test:

```bash
bin/phpunit --extension 'Alchemy\TestBundle\PHPUnit\CompactResultExtension'
```
