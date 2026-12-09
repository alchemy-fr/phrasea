<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Metadata\Operation;
use App\Entity\Core\AssetFileVersion;

class AssetFileVersionCollectionProvider extends AbstractAssetFilteredCollectionProvider
{
    /**
     * @return list<AssetFileVersion>
     */
    public function provideCollection(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $asset = $this->getAsset($operation);

        return $this->em->getRepository(AssetFileVersion::class)
            ->createQueryBuilder('t')
            ->andWhere('t.asset = :a')
            ->setParameter('a', $asset->getId())
            ->addOrderBy('t.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
