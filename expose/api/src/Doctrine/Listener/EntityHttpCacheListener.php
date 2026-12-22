<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use App\Entity\Asset;
use App\Entity\EnvVar;
use App\Entity\Publication;
use App\Entity\PublicationProfile;
use App\Http\Cache\ProxyCachePurger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\Event\LifecycleEventArgs;

#[AsDoctrineListener(Events::postUpdate)]
#[AsDoctrineListener(Events::postPersist)]
#[AsDoctrineListener(Events::preRemove)]
final readonly class EntityHttpCacheListener
{
    public function __construct(private ProxyCachePurger $proxyCachePurger)
    {
    }

    /**
     * @param LifecycleEventArgs<EntityManagerInterface> $args
     */
    private function handle(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();

        if ($entity instanceof EnvVar) {
            $this->proxyCachePurger->purgeRoute('global_config');
        } elseif ($entity instanceof Publication) {
            $this->invalidatePublicationTreeCache($entity);
        } elseif ($entity instanceof Asset) {
            $this->invalidateAssetCache($entity);
            $this->invalidatePublicationCache($entity->getPublication());
        } elseif ($entity instanceof PublicationProfile) {
            foreach ($entity->getPublications() as $publication) {
                $this->invalidatePublicationTreeCache($publication);
            }
        }
    }

    /**
     * Children inherit the security method of their ancestors and embed their parent,
     * which embeds its children in turn: the siblings show the publication too.
     */
    private function invalidatePublicationTreeCache(Publication $publication): void
    {
        if (null !== $parent = $publication->getParent()) {
            $this->invalidateParentCache($parent, $publication);
        }

        $this->invalidateDescendantsCache($publication);
    }

    /**
     * Purges the parent and its children, except the given one, left to the caller.
     */
    private function invalidateParentCache(Publication $parent, Publication $child): void
    {
        $this->invalidatePublicationCache($parent);

        foreach ($parent->getChildren() as $sibling) {
            if ($sibling !== $child) {
                $this->invalidatePublicationCache($sibling);
            }
        }
    }

    private function invalidateDescendantsCache(Publication $publication): void
    {
        $this->invalidatePublicationAndAssetsCache($publication);

        foreach ($publication->getChildren() as $child) {
            $this->invalidateDescendantsCache($child);
        }
    }

    private function invalidatePublicationAndAssetsCache(Publication $publication): void
    {
        $this->invalidatePublicationCache($publication);

        foreach ($publication->getAssets() as $asset) {
            $this->invalidateAssetCache($asset);
        }
    }

    private function invalidatePublicationCache(Publication $publication): void
    {
        $this->proxyCachePurger->purgeRoute(Publication::GET_PUBLICATION_ROUTE_NAME, [
            'id' => $publication->getId(),
        ]);
        if ($publication->getSlug()) {
            $this->proxyCachePurger->purgeRoute(Publication::GET_PUBLICATION_ROUTE_NAME, [
                'id' => $publication->getSlug(),
            ]);
        }
    }

    /**
     * @param array<array-key, array{id: string}>|null $webVTT the subtitles to purge, the current ones by default
     */
    private function invalidateAssetCache(Asset $asset, ?array $webVTT = null): void
    {
        $this->proxyCachePurger->purgeRoute(Asset::GET_ASSET_ROUTE_NAME, [
            'id' => $asset->getId(),
        ]);

        foreach ($webVTT ?? $asset->getWebVTT() ?? [] as $vtt) {
            $this->proxyCachePurger->purgeRoute(Asset::GET_WEBVTT_ROUTE_NAME, [
                'id' => $asset->getId(),
                'vttId' => $vtt['id'],
            ]);
        }
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->handle($args);

        $entity = $args->getObject();
        if ($entity instanceof Publication) {
            // The moved publication now exposes its new parent: the old one is only in the change set.
            $oldParent = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity)['parent'][0] ?? null;
            if ($oldParent instanceof Publication) {
                $this->invalidateParentCache($oldParent, $entity);
            }
        } elseif ($entity instanceof Asset) {
            // The subtitles removed from the asset are only in the change set.
            $oldWebVTT = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity)['webVTT'][0] ?? null;
            if (is_array($oldWebVTT)) {
                $this->invalidateAssetCache($entity, $oldWebVTT);
            }
        }
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->handle($args);
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $this->handle($args);
    }
}
