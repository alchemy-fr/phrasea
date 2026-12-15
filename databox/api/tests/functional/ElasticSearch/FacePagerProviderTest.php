<?php

declare(strict_types=1);

namespace App\Tests\Functional\ElasticSearch;

use App\Elasticsearch\Provider\FacePagerProvider;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Tests\Functional\AbstractDataboxTestCase;
use FOS\ElasticaBundle\Provider\PagerProviderRegistry;

final class FacePagerProviderTest extends AbstractDataboxTestCase
{
    public function testPagesEveryFaceOnceInIdOrder(): void
    {
        $em = self::getEntityManager();
        $definition = $this->createAttributeDefinition(['name' => 'Faces', 'multiple' => true]);

        $faceIds = [];
        for ($i = 0; $i < 3; ++$i) {
            $asset = $this->createAsset();
            for ($j = 0; $j < 2; ++$j) {
                $face = $this->createAttribute($asset, $definition, $j, ['m' => 'test', 'v' => [(float) $i, (float) $j]]);
                $faceIds[] = $face->getId();
            }
            $this->createAttribute($asset, $definition, 2, null);
        }
        $em->flush();
        $em->clear();
        sort($faceIds);

        /** @var PagerProviderRegistry $providers */
        $providers = self::getContainer()->get('fos_elastica.pager_provider_registry');
        $provider = $providers->getProvider('face');
        $this->assertInstanceOf(FacePagerProvider::class, $provider);

        $pager = $provider->provide([
            'clear_object_manager' => false,
            'sleep' => 0,
            'debug_logging' => true,
        ]);
        $pager->setMaxPerPage(2);
        $this->assertSame(6, $pager->getNbResults(), 'Only the attributes carrying an embedding');
        $this->assertSame(3, $pager->getNbPages());

        $pagedIds = [];
        for ($page = 1; $page <= $pager->getNbPages(); ++$page) {
            $pager->setCurrentPage($page);
            $results = [...$pager->getCurrentPageResults()];
            $this->assertCount(2, $results);
            foreach ($results as $attribute) {
                $this->assertInstanceOf(Attribute::class, $attribute);
                $this->assertNotNull($attribute->getEmbedding());
                $pagedIds[] = $attribute->getId();
            }
        }

        $this->assertSame($faceIds, $pagedIds);
    }

    /**
     * @param array{m: string, v: float[]}|null $embedding
     */
    private function createAttribute(Asset $asset, AttributeDefinition $definition, int $position, ?array $embedding): Attribute
    {
        $attribute = new Attribute();
        $attribute->setAsset($asset);
        $attribute->setDefinition($definition);
        $attribute->setPosition($position);
        $attribute->setOrigin(Attribute::ORIGIN_MACHINE);
        $attribute->setValue('value '.$position);
        $attribute->setEmbedding($embedding);
        self::getEntityManager()->persist($attribute);

        return $attribute;
    }
}
