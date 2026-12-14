<?php

declare(strict_types=1);

namespace App\Service\Storage;

use Alchemy\CoreBundle\Pusher\PusherManager;
use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Realtime\RealtimeChannel;
use App\Service\Asset\RenditionBuild\Exception\RenditionBuildException;
use App\Service\Asset\StoryContactSheetScheduler;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Ramsey\Uuid\Uuid;

final class RenditionManager
{
    /** @var array<string, true> the IDs of the renditions to delete */
    private array $renditionsToDelete = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FileManager $fileManager,
        private readonly PusherManager $pusherManager,
        private readonly PostFlushStack $postFlushStack,
        private readonly StoryContactSheetScheduler $contactSheetScheduler,
    ) {
    }

    /**
     * @param list<list<string>>|null $moduleHashes
     */
    public function createOrReplaceRenditionByPath(
        Asset $asset,
        RenditionDefinition $definition,
        string $storage,
        string $path,
        ?string $type,
        ?int $size,
        ?string $originalName,
        ?string $buildHash,
        ?array $moduleHashes,
    ): AssetRendition {
        $file = $this->fileManager->createFile(
            $storage,
            $path,
            $type,
            $size,
            $originalName,
            $asset->getWorkspace(),
        );

        return $this->createOrReplaceRenditionFile(
            $asset,
            $definition,
            $file,
            $buildHash,
            $moduleHashes,
        );
    }

    /**
     * @param list<list<string>>|null $moduleHashes
     * @param bool                    $force        Force replace a substitution
     */
    public function createOrReplaceRenditionFile(
        Asset $asset,
        RenditionDefinition $definition,
        File $file,
        ?string $buildHash,
        ?array $moduleHashes,
        bool $substituted = false,
        bool $locked = false,
        bool $force = false,
        ?bool $projection = null,
    ): AssetRendition {
        // A definition picking the asset file itself holds the source: a file stored on it is that source
        if (
            null === $asset->getSource()
            && RenditionDefinition::BUILD_MODE_PICK_SOURCE === $definition->getBuildMode()
            && null === $definition->getParent()
        ) {
            $asset->setSource($file);
            $this->em->persist($asset);
        }

        $this->validateSubstitution($asset, $definition, $substituted, $force);

        $rendition = $this->getOrCreateRendition($asset, $definition);
        $rendition->setFile($file);
        $rendition->setBuildHash($buildHash);
        $rendition->setModuleHashes($moduleHashes);
        $rendition->setSubstituted($substituted);
        $rendition->setLocked($locked);
        $rendition->setProjection($projection);
        $this->em->persist($rendition);

        $this->pushRenditionUpdate($rendition);

        // The contact sheets of the stories containing the asset are made of these renditions
        if ($definition->isUseAsThumbnail() || $definition->isUseAsPreview()) {
            $this->contactSheetScheduler->scheduleForStoriesContaining($asset->getId());
        }

        return $rendition;
    }

    public function removeRendition(AssetRendition $rendition): void
    {
        $this->em->remove($rendition);
        $this->pushRenditionUpdate($rendition);
    }

    /**
     * Attach a built file to an existing (dynamic) rendition and notify clients.
     *
     * @param list<list<string>>|null $moduleHashes
     */
    public function attachRenditionFile(
        AssetRendition $rendition,
        File $file,
        ?string $buildHash,
        ?array $moduleHashes,
        ?bool $projection = null,
    ): void {
        $rendition->setFile($file);
        $rendition->setBuildHash($buildHash);
        $rendition->setModuleHashes($moduleHashes);
        $rendition->setProjection($projection);
        $this->em->persist($rendition);

        $this->pushRenditionUpdate($rendition);
    }

    /**
     * The workspace channel only tells which asset changed: its readers may not be allowed to read that asset.
     */
    public function pushRenditionUpdate(AssetRendition $rendition): void
    {
        $asset = $rendition->getAsset();

        $this->postFlushStack->addBusMessage($this->pusherManager->createBusMessage(
            RealtimeChannel::asset($asset->getId()),
            'rendition-update',
            [
                'assetId' => $asset->getId(),
                'definition' => $rendition->getDefinition()?->getId(),
                'name' => $rendition->getName(),
            ]
        ));
        $this->postFlushStack->addBusMessage($this->pusherManager->createBusMessage(
            RealtimeChannel::workspace($asset->getWorkspaceId()),
            'rendition-update',
            [
                'assetId' => $asset->getId(),
            ]
        ));
    }

    public function validateSubstitution(
        Asset $asset,
        RenditionDefinition $definition,
        bool $isSubstitution,
        bool $force,
    ): void {
        $rendition = $this->getAssetRenditionByDefinition($asset, $definition);
        if ($rendition?->isLocked()) {
            throw new \InvalidArgumentException(sprintf('Rendition "%s" is locked', $definition->getName()));
        }

        if ($isSubstitution) {
            if (!$definition->isSubstitutable()) {
                throw new \InvalidArgumentException(sprintf('Rendition "%s" is not substitutable', $definition->getName()));
            }
        } elseif ($rendition?->isSubstituted() && !$force) {
            throw new RenditionBuildException(true, sprintf('Rendition "%s" is a substitution and cannot be replaced without the "force" option', $definition->getName()));
        }
    }

    public function getOrCreateRendition(
        Asset $asset,
        RenditionDefinition $definition,
    ): AssetRendition {
        if (null !== $assetRendition = $this->getAssetRenditionByDefinition($asset, $definition)) {
            return $assetRendition;
        }

        $rendition = new AssetRendition();
        $rendition->setAsset($asset);
        $rendition->setDefinition($definition);

        return $rendition;
    }

    public function getAssetRenditionByDefinition(Asset $asset, RenditionDefinition $definition): ?AssetRendition
    {
        $renditions = $asset->getRenditions();
        $collectionReady = !$renditions instanceof PersistentCollection || $renditions->isInitialized();
        if ($collectionReady) {
            foreach ($renditions as $rendition) {
                if ($rendition->getDefinition() === $definition) {
                    unset($this->renditionsToDelete[$rendition->getId()]);

                    return $rendition;
                }
            }
        }

        $rendition = $this->em->getRepository(AssetRendition::class)
            ->findOneBy([
                'asset' => $asset->getId(),
                'definition' => $definition->getId(),
            ]);

        if ($rendition instanceof AssetRendition) {
            unset($this->renditionsToDelete[$rendition->getId()]);

            return $rendition;
        }

        return null;
    }

    /**
     * @param string $renditionName the rendition definition name, or its ID (integration configurations store IDs)
     */
    public function getAssetRenditionByName(string $assetId, string $renditionName): ?AssetRendition
    {
        $byId = Uuid::isValid($renditionName);

        return $this->em
            ->createQueryBuilder()
            ->select('r')
            ->from(AssetRendition::class, 'r')
            ->innerJoin('r.definition', 'd')
            ->andWhere('r.asset = :asset')
            ->andWhere($byId ? 'd.id = :name' : 'd.name = :name')
            ->setParameter('asset', $assetId)
            ->setParameter('name', $renditionName)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function getAssetRenditionUsedAs(string $as, string $assetId): ?AssetRendition
    {
        return $this->em
            ->createQueryBuilder()
            ->select('r')
            ->from(AssetRendition::class, 'r')
            ->innerJoin('r.definition', 'd')
            ->innerJoin('d.policy', 'p')
            ->andWhere('r.asset = :asset')
            ->andWhere('p.public = true')
            ->andWhere(sprintf('d.useAs%s = :as', ucfirst($as)))
            ->setParameter('asset', $assetId)
            ->setParameter('as', true)
            ->addOrderBy('d.priority', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return AssetRendition[]
     */
    public function getAssetRenditionsUsedAs(string $as, string $assetId): array
    {
        return $this->em
            ->createQueryBuilder()
            ->select('r')
            ->from(AssetRendition::class, 'r')
            ->innerJoin('r.definition', 'd')
            ->innerJoin('d.policy', 'p')
            ->andWhere('r.asset = :asset')
            ->andWhere('p.public = true')
            ->andWhere(sprintf('d.useAs%s = :as', ucfirst($as)))
            ->setParameter('asset', $assetId)
            ->setParameter('as', true)
            ->addOrderBy('d.priority', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param string $name the rendition definition name, or its ID (integration configurations store IDs)
     */
    public function getRenditionDefinitionByName(string $workspaceId, string $name): RenditionDefinition
    {
        if (Uuid::isValid($name)) {
            return $this->getRenditionDefinitionById($workspaceId, $name);
        }

        $definition = $this
            ->em
            ->getRepository(RenditionDefinition::class)
            ->findOneBy([
                'workspace' => $workspaceId,
                'name' => $name,
            ]);

        if (!$definition instanceof RenditionDefinition) {
            throw new \InvalidArgumentException(sprintf('Rendition definition "%s" not found', $name));
        }

        return $definition;
    }

    /**
     * @return RenditionDefinition[]
     */
    public function getRenditionDefinitions(string $workspaceId): array
    {
        return $this
            ->em
            ->getRepository(RenditionDefinition::class)
            ->findBy([
                'workspace' => $workspaceId,
            ]);
    }

    /**
     * @param string $as source, main, preview, thumbnail, animatedThumbnail
     *
     * @return RenditionDefinition[] the highest priority first
     */
    public function getRenditionDefinitionsUsedAs(string $as, string $workspaceId): array
    {
        return $this
            ->em
            ->getRepository(RenditionDefinition::class)
            ->findBy([
                'workspace' => $workspaceId,
                'useAs'.ucfirst($as) => true,
            ], [
                'priority' => 'DESC',
            ]);
    }

    public function getRenditionDefinitionById(string $workspaceId, string $id): RenditionDefinition
    {
        $definition = $this
            ->em
            ->getRepository(RenditionDefinition::class)
            ->findOneBy([
                'id' => $id,
                'workspace' => $workspaceId,
            ]);

        if (!$definition instanceof RenditionDefinition) {
            throw new \InvalidArgumentException(sprintf('Rendition definition "%s" not found', $id));
        }

        return $definition;
    }

    /**
     * @param string[] $ids
     *
     * @return RenditionDefinition[]
     */
    public function getRenditionDefinitionByIds(string $workspaceId, array $ids): array
    {
        return $this
            ->em
            ->getRepository(RenditionDefinition::class)
            ->findBy([
                'id' => $ids,
                'workspace' => $workspaceId,
            ]);
    }

    public function resetAssetRenditions(Asset $asset): void
    {
        $renditions = $asset->getRenditions();

        foreach ($renditions as $rendition) {
            $this->renditionsToDelete[$rendition->getId()] = true;
        }
    }

    public function deleteScheduledRenditions(): void
    {
        $keys = array_keys($this->renditionsToDelete);
        $this->renditionsToDelete = [];

        foreach ($keys as $key) {
            $rendition = $this->em->find(AssetRendition::class, $key);
            if ($rendition instanceof AssetRendition) {
                $this->em->remove($rendition);
            }
        }
    }
}
