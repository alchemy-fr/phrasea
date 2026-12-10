<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Doctrine\ORM\EntityManagerInterface;
use Elastica\Index;
use FOS\ElasticaBundle\Configuration\ManagerInterface;
use FOS\ElasticaBundle\Elastica\Client;
use FOS\ElasticaBundle\Index\IndexManager;
use FOS\ElasticaBundle\Index\Resetter;
use FOS\ElasticaBundle\Persister\InPlacePagerPersister;
use FOS\ElasticaBundle\Persister\PersisterRegistry;
use FOS\ElasticaBundle\Provider\PagerProviderRegistry;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

trait SearchTestTrait
{
    /** @var array<string, Index> */
    protected static array $documentIndices = [];

    /**
     * The test class whose first boot recreated the indices.
     */
    private static ?string $indicesRecreatedFor = null;

    protected static function bootSearch(KernelInterface $kernel): void
    {
        $container = static::getContainer();

        $indexes = [
            'asset',
            'collection',
            'asset_data_template',
            'basket',
            'attribute_entity',
        ];
        self::$documentIndices = [];
        foreach ($indexes as $indexName) {
            /* @var Index $documentIndices */
            self::$documentIndices[$indexName] = $container->get('fos_elastica.index.'.$indexName);
        }

        // The dynamic mapping of the attributes grows with every attribute definition indexed, up to
        // the field limit beyond which new fields are left unindexed: each test class starts afresh.
        if (static::class !== self::$indicesRecreatedFor) {
            $container->get(Resetter::class)->resetAllIndexes();
            self::$indicesRecreatedFor = static::class;
        }

        static::populateSearchIndices();

        $container->get(EntityManagerInterface::class)->clear();
    }

    /**
     * Makes every index reflect the database.
     *
     * Entities written straight through the entity manager and only later related
     * through an HTTP request lose their deferred index operation, because the test
     * client reboots the kernel in between. Repopulating is the reliable way to get
     * such a fixture fully indexed.
     *
     * Same documents as fos:elastica:populate (same pager providers and object persisters),
     * without its cost: the indices are emptied instead of being recreated, and the pages
     * are inserted without the populate events (PopulatePassListener only accepts the pages
     * of a populate it has locked and recorded).
     */
    protected static function populateSearchIndices(): void
    {
        $container = static::getContainer();
        /** @var ManagerInterface $configManager */
        $configManager = $container->get('fos_elastica.config_manager');
        $indexManager = $container->get(IndexManager::class);
        $client = $container->get(Client::class);

        $indexNames = $configManager->getIndexNames();
        $physicalNames = implode(',', array_map(
            static fn (string $indexName): string => $indexManager->getIndex($indexName)->getName(),
            $indexNames,
        ));

        // Writing to a missing index would create it with a dynamic mapping
        if (200 !== $client->indices()->exists(['index' => $physicalNames])->getStatusCode()) {
            $container->get(Resetter::class)->resetAllIndexes();
        }

        // A delete by query only sees the documents made searchable by a refresh
        $client->indices()->refresh(['index' => $physicalNames]);
        $client->deleteByQuery([
            'index' => $physicalNames,
            'conflicts' => 'proceed',
            'body' => ['query' => ['match_all' => new \stdClass()]],
        ]);

        /** @var PagerProviderRegistry $providers */
        $providers = $container->get('fos_elastica.pager_provider_registry');
        /** @var PersisterRegistry $persisters */
        $persisters = $container->get('fos_elastica.persister_registry');
        $pagerPersister = new InPlacePagerPersister($persisters, new EventDispatcher());
        foreach ($indexNames as $indexName) {
            $pager = $providers->getProvider($indexName)->provide([
                'clear_object_manager' => false,
                'debug_logging' => true,
            ]);
            $pagerPersister->insert($pager, [
                'indexName' => $indexName,
                'delete' => false,
                'reset' => false,
                'ignore_errors' => false,
                'sleep' => 0,
                'first_page' => 1,
                'max_per_page' => 100,
                'pager_persister' => InPlacePagerPersister::NAME,
            ]);
        }
        $container->get(EntityManagerInterface::class)->clear();

        self::forceNewEntitiesToBeIndexed();

        $client->indices()->refresh(['index' => $physicalNames]);
    }

    protected static function forceNewEntitiesToBeIndexed(): void
    {
        $kernel = static::$kernel;
        if ($kernel instanceof TerminableInterface) {
            // Force kernel terminate in order to sync ES indices
            $kernel->terminate(new Request(), new Response());
        }
    }

    protected static function waitForESIndex(string $indexName): void
    {
        self::$documentIndices[$indexName]->refresh();
    }
}
