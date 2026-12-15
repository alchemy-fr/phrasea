<?php

declare(strict_types=1);

namespace App\Elasticsearch\Provider;

use App\Repository\Core\AttributeRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use FOS\ElasticaBundle\Doctrine\RegisterListenersService;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Pages the faces (attributes carrying an embedding) by id, served by the partial index
 * attribute_embedding_id_idx: the default ORM pager would wrap every page in a
 * SELECT DISTINCT over all the faces.
 */
#[AutoconfigureTag('fos_elastica.pager_provider', attributes: ['index' => 'face'])]
final readonly class FacePagerProvider extends AbstractPagerProvider
{
    public function __construct(
        private AttributeRepository $repository,
        ManagerRegistry $doctrine,
        #[Autowire(service: 'fos_elastica.doctrine.register_listeners')]
        RegisterListenersService $registerListenersService,
    ) {
        parent::__construct(
            $doctrine,
            $registerListenersService,
        );
    }

    protected function getQueryBuilder(): QueryBuilder
    {
        return $this->repository->getESQueryBuilder();
    }
}
