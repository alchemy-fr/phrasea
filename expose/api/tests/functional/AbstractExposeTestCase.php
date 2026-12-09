<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\StorageBundle\Storage\PathGeneratorInterface;
use Alchemy\TestBundle\ApiTestCase;
use App\Entity\Asset;
use App\Entity\Publication;
use App\Entity\PublicationProfile;
use App\Entity\PublicationShare;
use App\Entity\SubDefinition;
use App\Tests\Unit\PublicationConfiguratorTrait;
use Hautelook\AliceBundle\PhpUnit\ReloadDatabaseTrait;

abstract class AbstractExposeTestCase extends ApiTestCase
{
    use ReloadDatabaseTrait;
    use PublicationConfiguratorTrait {
        configurePublication as private configurePublicationEntity;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createPublication(array $options = []): Publication
    {
        $em = self::getEntityManager();

        $publication = new Publication();
        $this->configurePublication($publication, $options);

        $em->persist($publication);
        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $publication;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function configurePublication(Publication $publication, array $options): void
    {
        if (isset($options['profile_id']) && !isset($options['profile'])) {
            $options['profile'] = $this->findProfile($options['profile_id']);
        }
        if (isset($options['parent_id'])) {
            $this->findPublication($options['parent_id'])->addChild($publication);
        }

        $this->configurePublicationEntity($publication, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createProfile(array $options = []): string
    {
        $em = self::getEntityManager();

        $profile = new PublicationProfile();
        $this->configureProfile($profile, $options);

        $em->persist($profile);
        $em->flush();

        return $profile->getId();
    }

    private function findProfile(string $id): ?PublicationProfile
    {
        return self::getEntityManager()->find(PublicationProfile::class, $id);
    }

    private function findPublication(string $id): ?Publication
    {
        return self::getEntityManager()->find(Publication::class, $id);
    }

    private function findAsset(string $id): ?Asset
    {
        return self::getEntityManager()->find(Asset::class, $id);
    }

    protected function addPublicationChild(string $parentId, string $childId): void
    {
        $em = self::getEntityManager();
        /** @var Publication $parent */
        $parent = $em->find(Publication::class, $parentId);
        /** @var Publication $child */
        $child = $em->find(Publication::class, $childId);

        $parent->addChild($child);
        $em->persist($parent);
        $em->flush();
    }

    protected function assertPublicationExists(string $id): void
    {
        $this->assertTrue($this->findPublication($id) instanceof Publication, 'Publication does not exist.');
    }

    protected function assertPublicationDoesNotExist(string $id): void
    {
        $this->assertTrue(null === $this->findPublication($id), 'Publication exists.');
    }

    protected function assertAssetExists(string $id): void
    {
        $this->assertTrue(null !== $this->findAsset($id), 'Asset does not exist.');
    }

    protected function assertAssetFileExists(string $path): void
    {
        $this->assertTrue(self::getStorageManager()->has($path), 'Asset file does not exist.');
    }

    protected function assertAssetFileDoesNotExist(string $path): void
    {
        $this->assertFalse(self::getStorageManager()->has($path), 'Asset file does exist.');
    }

    protected function assertAssetExist(string $id, bool $testStorage = false): Asset
    {
        /** @var Asset $obj */
        $obj = self::getEntityManager()->find(Asset::class, $id);
        $this->assertInstanceOf(Asset::class, $obj);

        if ($testStorage) {
            $this->assertAssetFileExists($obj->getPath());
        }

        return $obj;
    }

    protected function assertNotAssetExist(string $id): void
    {
        $obj = self::getEntityManager()->find(Asset::class, $id);
        $this->assertTrue(null === $obj, 'Asset exists.');
    }

    protected static function getStorageManager(): FileStorageManager
    {
        return self::getService(FileStorageManager::class);
    }

    protected static function getPathGenerator(): PathGeneratorInterface
    {
        return self::getService(PathGeneratorInterface::class);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createAsset(Publication $publication, array $options = []): string
    {
        $em = self::getEntityManager();

        $asset = new Asset();
        $asset->setPublication($publication);
        if (isset($options['description'])) {
            $asset->setDescription($options['description']);
        }
        $asset->setOriginalName($options['originalName'] ?? 'Foo.jpeg');
        $asset->setSize(42);
        $asset->setMimeType('image/jpeg');

        if (isset($options['asset_id'])) {
            $asset->setAssetId($options['asset_id']);
        }
        if (isset($options['ownerId'])) {
            $asset->setOwnerId($options['ownerId']);
        }

        $storageManager = self::getStorageManager();
        $path = self::getPathGenerator()->generatePath('jpg');
        $storageManager->store($path, 'Dummy content');
        $asset->setPath($path);

        $em->persist($asset);

        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $asset->getId();
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createSubDefinition(string $assetId, array $options = []): string
    {
        $em = self::getEntityManager();

        $subDefinition = new SubDefinition();
        $subDefinition->setName($options['name'] ?? 'thumb');
        $subDefinition->setSize(42);
        $subDefinition->setPath('non-existing-file.jpeg');
        $subDefinition->setMimeType('image/jpeg');
        $subDefinition->setAsset($em->find(Asset::class, $assetId));

        $em->persist($subDefinition);
        $em->flush();

        return $subDefinition->getId();
    }

    /**
     * @param array{name?: string, expiresAt?: \DateTimeImmutable, revoked?: bool, createdBy?: string} $options
     */
    protected function createShare(string $publicationId, array $options = []): PublicationShare
    {
        $em = self::getEntityManager();

        $share = new PublicationShare();
        $share->setPublication($this->findPublication($publicationId));
        $share->setName($options['name'] ?? null);
        $share->setExpiresAt($options['expiresAt'] ?? null);
        $share->setCreatedBy($options['createdBy'] ?? null);
        if ($options['revoked'] ?? false) {
            $share->revoke(KeycloakClientTestMock::ADMIN_UID);
        }

        $em->persist($share);
        $em->flush();

        return $share;
    }

    protected function clearEmBeforeApiCall(): void
    {
        self::getEntityManager()->clear();
    }
}
