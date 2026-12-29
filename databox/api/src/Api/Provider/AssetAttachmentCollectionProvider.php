<?php

declare(strict_types=1);

namespace App\Api\Provider;

use ApiPlatform\Metadata\Operation;
use App\Entity\Core\AssetAttachment;
use App\Security\Voter\AbstractVoter;

/**
 * Attachments of one asset (`?assetId=`), which must be readable.
 */
final class AssetAttachmentCollectionProvider extends AbstractAssetFilteredCollectionProvider
{
    /**
     * @return list<AssetAttachment>
     */
    protected function provideCollection(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $asset = $this->getAsset($operation);

        $attachments = $this->em->getRepository(AssetAttachment::class)
            ->createQueryBuilder('t')
            ->andWhere('t.asset = :a')
            ->setParameter('a', $asset->getId())
            ->addOrderBy('t.priority', 'DESC')
            ->addOrderBy('t.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        // The attached assets in the trash or in quarantine are left out (see AssetAttachmentVoter)
        return array_values(array_filter(
            $attachments,
            fn (AssetAttachment $attachment): bool => $this->security->isGranted(AbstractVoter::READ, $attachment),
        ));
    }
}
