<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Consumer\Handler\DeleteAsset;
use App\Entity\Asset;
use App\Entity\Publication;
use App\Entity\SubDefinition;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ObjectManager;

#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::prePersist)]
class AssetListener
{
    /**
     * @var array<string, int> the last position given, by publication ID
     */
    private array $positionCache = [];

    public function __construct(private readonly PostFlushStack $postFlushStack)
    {
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof Asset) {
            if (0 === $entity->getPosition()) {
                $em = $args->getObjectManager();

                $pos = $this->getNextAssetPosition(
                    $em,
                    $entity->getPublication()->getId()
                );
                $entity->setPosition($pos);
            }
        }
    }

    /**
     * @param EntityManagerInterface $em
     */
    private function getNextAssetPosition(ObjectManager $em, string $publicationId): int
    {
        if (isset($this->positionCache[$publicationId])) {
            return ++$this->positionCache[$publicationId];
        }

        $position = $em->createQueryBuilder()
            ->select('MAX(a.position)')
            ->from(Asset::class, 'a')
            ->andWhere('a.publication = :p')
            ->setParameter('p', $publicationId)
            ->getQuery()
            ->getSingleScalarResult();

        $this->positionCache[$publicationId] = $position ?? 0;

        return ++$this->positionCache[$publicationId];
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Asset || $entity instanceof SubDefinition) {
                $this->postFlushStack->addBusMessage(new DeleteAsset($entity->getPath()));
            } elseif ($entity instanceof Publication && null !== $entity->getArchivePath()) {
                $this->postFlushStack->addBusMessage(new DeleteAsset($entity->getArchivePath()));
            }
        }
    }
}
