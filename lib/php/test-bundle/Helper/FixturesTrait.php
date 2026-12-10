<?php

declare(strict_types=1);

namespace Alchemy\TestBundle\Helper;

use Hautelook\AliceBundle\PhpUnit\BaseDatabaseTrait;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * This trait does not provide bootKernel on purpose because you may need to add custom logic or combine other traits.
 * So you need to add this to your (abstract) test class:.
 *
 *  protected static function bootKernel(array $options = []): KernelInterface
 *  {
 *      return static::bootKernelWithFixtures($options);
 *  }
 */
trait FixturesTrait
{
    use BaseDatabaseTrait;

    private static bool $withFixtures = false;

    protected static function bootKernelWithFixtures(array $options = []): KernelInterface
    {
        if (static::$kernel) {
            return static::$kernel;
        }

        static::ensureKernelTestCase();
        parent::bootKernel($options);
        $container = static::$kernel->getContainer();

        $dbPath = $container->getParameter('alchemy_test.db_path');
        $dbFilledPath = $container->getParameter('alchemy_test.db_filled_path');
        $dbEmptyPath = $container->getParameter('alchemy_test.db_empty_path');

        if ($dbPath) {
            if (!file_exists($dbEmptyPath)) {
                copy($dbPath, $dbEmptyPath);
            }

            if (self::$withFixtures) {
                if (file_exists($dbFilledPath)) {
                    copy($dbFilledPath, $dbPath);
                } else {
                    static::populateFixtures();
                    copy($dbPath, $dbFilledPath);
                }
                $container->get('doctrine')->getConnection()->executeQuery('PRAGMA foreign_keys = ON');
            } else {
                if (file_exists($dbEmptyPath)) {
                    copy($dbEmptyPath, $dbPath);
                }
            }
        } elseif (self::$withFixtures) {
            static::populateFixtures();
        }

        return static::$kernel;
    }

    /**
     * Loads the fixtures, then resets the services as at the end of a request: what they kept
     * while the fixtures were flushed (request caches filled before every row was inserted) must
     * not leak into the test, which a database copied from a former load never sees.
     */
    private static function populateFixtures(): void
    {
        static::populateDatabase();
        static::$kernel->getContainer()->get('services_resetter')->reset();
    }

    /**
     * Copies of the database saved by saveDatabaseSnapshot(), by name.
     *
     * @var array<string, string>
     */
    private static array $databaseSnapshots = [];

    /**
     * Saves the database as it is now, so that the next tests of a class restore the data set
     * built by the first one instead of building it again.
     */
    protected static function saveDatabaseSnapshot(string $name): void
    {
        $dbPath = static::getContainer()->getParameter('alchemy_test.db_path');
        if (!$dbPath) {
            throw new \LogicException('Database snapshots require the alchemy_test.db_path parameter');
        }

        $snapshotPath = preg_replace('#\.db$#', '', $dbPath).'.snapshot.'.md5($name).'.db';
        copy($dbPath, $snapshotPath);
        self::$databaseSnapshots[$name] = $snapshotPath;
    }

    /**
     * Replaces the database of the booted kernel by the copy saved under this name.
     *
     * @return bool false when nothing has been saved under this name yet
     */
    protected static function restoreDatabaseSnapshot(string $name): bool
    {
        if (!isset(self::$databaseSnapshots[$name])) {
            return false;
        }

        $container = static::getContainer();
        $container->get('doctrine')->getManager()->clear();
        // The file is opened again by the next query
        $container->get('doctrine')->getConnection()->close();
        copy(self::$databaseSnapshots[$name], $container->getParameter('alchemy_test.db_path'));

        return true;
    }

    public static function enableFixtures(): void
    {
        self::$withFixtures = true;
    }

    public static function disableFixtures(): void
    {
        self::$withFixtures = false;
    }
}
