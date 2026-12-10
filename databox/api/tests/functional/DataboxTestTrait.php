<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AclBundle\Security\PermissionManager;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use App\Attribute\AttributeTypeRegistry;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Entity\Basket\Basket;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAccess;
use App\Entity\Core\CollectionAsset;
use App\Entity\Core\EntityList;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Model\AssetTypeEnum;
use App\Security\AttributeFilterManager;
use App\Service\Workspace\WorkspaceCreator;
use MartinGeorgiev\Doctrine\DBAL\Types\ValueObject\Ltree;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

trait DataboxTestTrait
{
    protected ?Workspace $defaultWorkspace = null;
    protected ?AttributePolicy $defaultAttributePolicy = null;

    /**
     * @param array<string, mixed> $options
     */
    protected function createAsset(array $options = []): Asset
    {
        $em = self::getEntityManager();

        $asset = new Asset();
        $asset->name = $options['name'] ?? null;
        $workspace = $options['workspace'] ?? $this->getOrCreateDefaultWorkspace();
        $asset->setWorkspace($workspace);
        $asset->setOwnerId($options['ownerId'] ?? 'custom_owner');

        if ($options['public'] ?? false) {
            $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC);
        }

        // Resolved before the asset is attached to anything: their creation flushes
        $tags = array_map(fn (string $tagName): AttributeEntity => Uuid::isValid($tagName)
            ? $em->find(AttributeEntity::class, $tagName)
            : $this->findOrCreateTagEntity($tagName, $workspace), array_values($options['tags'] ?? []));
        foreach ($tags as $position => $tag) {
            $a = new Attribute();
            $a->setAsset($asset);
            $a->setDefinition($this->getOrCreateTagsDefinition($workspace));
            $a->setPosition($position);
            $a->setOrigin(Attribute::ORIGIN_HUMAN);
            $a->setValue($tag->getId());
            $em->persist($a);
        }

        if (isset($options['collectionId'])) {
            $collection = $em->find(Collection::class, $options['collectionId']);
            if (!$collection instanceof Collection) {
                throw new \InvalidArgumentException('Collection not found');
            }
            $asset->setReferenceCollection($collection);
            $collectionAsset = $asset->addToCollection($collection);
            $em->persist($collectionAsset);
        }

        if (isset($options['attributes'])) {
            /** @var AttributeTypeRegistry $typeRegistry */
            $typeRegistry = self::getContainer()->get(AttributeTypeRegistry::class);

            foreach ($options['attributes'] as $attr) {
                $a = new Attribute();
                $a->setAsset($asset);
                $a->setDefinition($attr['definition']);
                $a->setLocale($attr['locale'] ?? null);
                $a->setPosition($attr['position'] ?? 0);
                $a->setOrigin($attr['origin'] ?? Attribute::ORIGIN_MACHINE);
                $a->setOriginVendor($attr['originVendor'] ?? null);
                $a->setStatus($attr['status'] ?? Attribute::STATUS_VALID);
                $a->setValue($typeRegistry->getStrictType($attr['definition']->getType())->convertToDbValue($attr['value']));

                $em->persist($a);
            }
        }

        $em->persist($asset);

        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $asset;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createCollection(array $options = []): Collection
    {
        $em = self::getEntityManager();

        $collection = new Collection();
        if (isset($options['id'])) {
            self::forceEntityId($collection, $options['id']);
        }
        $collection->setWorkspace($options['workspace'] ?? $this->getOrCreateDefaultWorkspace());
        $collection->setName($options['name'] ?? null);
        $collection->setOwnerId($options['ownerId'] ?? 'custom_owner');
        $collection->setTranslations($options['translations'] ?? null);

        if ($options['public'] ?? false) {
            $collection->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC);
        }
        if ($options['parent'] ?? false) {
            $collection->setParent($options['parent']);
        }

        $em->persist($collection);
        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $collection;
    }

    /**
     * Forces the (assigned) UUID of a not-yet-persisted entity, to pin test cases
     * that depend on a specific ID value.
     */
    protected static function forceEntityId(AbstractUuidEntity $entity, string $id): void
    {
        $property = new \ReflectionProperty(AbstractUuidEntity::class, 'id');
        $property->setValue($entity, Uuid::fromString($id));
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createCollectionAccess(Collection $collection, ?string $userId, int $privacy, array $options = []): CollectionAccess
    {
        $em = self::getEntityManager();

        $collectionAccess = new CollectionAccess();
        $collectionAccess->setWorkspace($collection->getWorkspace());
        $collectionAccess->setCollection($collection);
        $collectionAccess->setUserId($userId);
        $collectionAccess->setPrivacy($privacy);

        $ltree = new Ltree(explode('/', substr($collection->getAbsolutePath(), 1)));
        $collectionAccess->setPath($ltree);

        $em->persist($collectionAccess);

        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $collectionAccess;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createAttributeDefinition(array $options = []): AttributeDefinition
    {
        $em = self::getEntityManager();

        $definition = new AttributeDefinition();
        $definition->setPolicy($options['policy'] ?? $this->getOrCreateDefaultAttributePolicy([
            'no_flush' => $options['no_flush'] ?? null,
            'workspace' => $options['workspace'] ?? null,
        ]));
        $definition->setWorkspace($options['workspace'] ?? $this->getOrCreateDefaultWorkspace());
        $definition->setType($options['type'] ?? TextAttributeType::NAME);
        $definition->setTranslatable($options['translatable'] ?? false);
        $definition->setMultiple($options['multiple'] ?? false);
        $definition->setSearchable($options['searchable'] ?? true);
        $definition->setSortable($options['sortable'] ?? false);
        $definition->setFacetEnabled($options['facet_enabled'] ?? false);
        $definition->setName($options['name'] ?? null);
        $definition->setSlug($options['slug'] ?? null);
        $definition->setEntityList($options['list'] ?? null);
        $definition->setFallback($options['fallback'] ?? null);
        $definition->setAllowInvalid($options['allow_invalid'] ?? false);
        $definition->setTranslations($options['translations'] ?? null);

        $em->persist($definition);
        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $definition;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createAttributePolicy(array $options = []): AttributePolicy
    {
        $em = self::getEntityManager();

        $attributeClass = new AttributePolicy();
        $attributeClass->setWorkspace($options['workspace'] ?? $this->getOrCreateDefaultWorkspace());
        $attributeClass->setEditable($options['editable'] ?? true);
        $attributeClass->setPublic($options['public'] ?? true);
        $attributeClass->setName($options['name']);

        $em->persist($attributeClass);
        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $attributeClass;
    }

    protected function grantUserOnObject(string $userId, AclObjectInterface $object, int $permission): void
    {
        self::getPermissionManager()->grantUserOnObject($userId, $object, $permission);
    }

    protected function grantGroupOnObject(string $groupId, AclObjectInterface $object, int $permission): void
    {
        self::getPermissionManager()->grantGroupOnObject($groupId, $object, $permission);
    }

    protected function getDataFromResponse(ResponseInterface $response, ?int $expectedCode): mixed
    {
        if ($response->getStatusCode() !== $expectedCode) {
            dump($response->getContent());
        }
        $this->assertEquals($expectedCode, $response->getStatusCode());

        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createBasket(array $options = []): Basket
    {
        $em = self::getEntityManager();

        $basket = new Basket($options['id'] ?? null);
        $basket->setName($options['name'] ?? null);
        $basket->setDescription($options['description'] ?? null);
        $basket->setOwnerId($options['ownerId'] ?? 'custom_owner');

        if (array_key_exists('createdAt', $options)) {
            $createdAt = $options['createdAt'];
            if (is_string($createdAt)) {
                $createdAt = new \DateTimeImmutable($createdAt);
            }

            // Gedmo Timestampable keeps manually set values
            $p = new \ReflectionProperty(Basket::class, 'createdAt');
            $p->setValue($basket, $createdAt);
        }

        $em->persist($basket);

        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $basket;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createWorkspace(array $options = []): Workspace
    {
        $em = self::getEntityManager();

        $workspace = new Workspace();
        $workspace->setName($options['name'] ?? 'My workspace');
        $ownerId = $options['ownerId'] ?? 'custom_owner';
        $workspace->setOwnerId($ownerId);
        $workspace->setEnabledLocales(['fr', 'en', 'de']);
        $workspace->setSlug($options['slug'] ?? 'my-workspace');
        if ($options['public'] ?? false) {
            $workspace->setPublic(true);
        }

        /** @var WorkspaceCreator $workspaceCreator */
        $workspaceCreator = self::getService(WorkspaceCreator::class);
        $workspaceCreator->createWorkspace($workspace);

        if (!($options['no_acl'] ?? false)) {
            $this->addUserOnWorkspace($ownerId, $workspace->getId());
        }

        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $workspace;
    }

    protected function addUserOnWorkspace(string $ownerId, string $workspaceId): void
    {
        self::getPermissionManager()->updateOrCreateAce(
            AccessControlEntryInterface::TYPE_USER_VALUE,
            $ownerId,
            'workspace',
            $workspaceId,
            PermissionInterface::VIEW
        );
    }

    protected static function getPermissionManager(): PermissionManager
    {
        return self::getService(PermissionManager::class);
    }

    protected static function getAttributeFilterManager(): AttributeFilterManager
    {
        return self::getContainer()->get(AttributeFilterManager::class);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function addAssetToCollection(string $collectionId, string $assetId, array $options = []): string
    {
        $em = self::getEntityManager();

        $collectionAsset = new CollectionAsset();
        $collectionAsset->setCollection($em->getReference(Collection::class, $collectionId));
        $collectionAsset->setAsset($em->getReference(Asset::class, $assetId));

        $em->persist($collectionAsset);
        if (!($options['no_flush'] ?? false)) {
            $em->flush();
        }

        return $collectionAsset->getId();
    }

    protected function findAsset(string $id): ?Asset
    {
        $em = self::getEntityManager();
        /** @var Asset $asset */
        $asset = $em->find(Asset::class, $id);

        return $asset;
    }

    /**
     * The "Tags" attribute of the workspace (slug "tags"): a multi-valued entity attribute, public and
     * editable, of the "Tags" entity list. Created on first use.
     */
    protected function getOrCreateTagsDefinition(?Workspace $workspace = null): AttributeDefinition
    {
        $em = self::getEntityManager();
        $workspace ??= $this->getOrCreateDefaultWorkspace();

        $definition = $em->getRepository(AttributeDefinition::class)->findOneBy([
            'workspace' => $workspace->getId(),
            'slug' => 'tags',
        ]);
        if ($definition instanceof AttributeDefinition) {
            return $definition;
        }

        $list = new EntityList();
        $list->setWorkspace($workspace);
        $list->setName('Tags');
        $list->setWithColors(true);
        $em->persist($list);

        $definition = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'policy' => $this->createAttributePolicy([
                'workspace' => $workspace,
                'name' => 'Tags',
                'no_flush' => true,
            ]),
            'name' => 'Tags',
            'slug' => 'tags',
            'type' => EntityAttributeType::NAME,
            'list' => $list,
            'multiple' => true,
            'facet_enabled' => true,
            'no_flush' => true,
        ]);
        $definition->setTarget(AssetTypeEnum::Both);
        $em->flush();

        return $definition;
    }

    /**
     * A value of the "Tags" entity list of the workspace (see getOrCreateTagsDefinition()).
     */
    protected function findOrCreateTagEntity(string $name, ?Workspace $workspace = null): AttributeEntity
    {
        $em = self::getEntityManager();
        $list = $this->getOrCreateTagsDefinition($workspace)->getEntityList();

        $tag = $em->getRepository(AttributeEntity::class)->findOneBy([
            'list' => $list->getId(),
            'value' => $name,
        ]);

        if (!$tag instanceof AttributeEntity) {
            $tag = new AttributeEntity();
            $tag->setList($list);
            $tag->setValue($name);

            $em->persist($tag);
            $em->flush();
        }

        return $tag;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function getOrCreateDefaultWorkspace(array $options = []): Workspace
    {
        if (null !== $this->defaultWorkspace) {
            return $this->defaultWorkspace;
        }

        return $this->defaultWorkspace = $this->createWorkspace($options);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function getOrCreateDefaultAttributePolicy(array $options = []): AttributePolicy
    {
        if (null !== $this->defaultAttributePolicy) {
            return $this->defaultAttributePolicy;
        }

        return $this->defaultAttributePolicy = $this->createAttributePolicy(array_merge([
            'name' => 'Default',
        ], $options));
    }
}
