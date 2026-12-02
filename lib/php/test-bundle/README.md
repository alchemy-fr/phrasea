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
