<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Asset;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\StorageBundle\Entity\MultipartUpload;
use App\Attribute\Type\NumberAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRelationship;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAsset;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Model\AssetTypeEnum;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\MultipartUploadTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST /assets and POST /assets/multiple.
 */
final class AssetCreateTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;
    use MultipartUploadTestTrait;

    public function testCreateAssetWithoutFile(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $response = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'name' => 'No file',
            'externalId' => 'ext-1',
            'trackingId' => 'track-1',
        ]);

        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertMatchesUuid($data['id']);
        $this->assertSame('No file', $data['name']);
        $this->assertSame(WorkspaceItemPrivacyInterface::SECRET, $data['privacy']);
        $this->assertSame(self::OWNER, $data['owner']['id']);
        $this->assertSame('ext-1', $data['externalId']);
        $this->assertSame('track-1', $data['resolvedTrackingId']);
        $this->assertArrayNotHasKey('source', $data);
        $this->assertArrayNotHasKey('referenceCollection', $data);
        $this->assertSame([], $data['collections']);
        $this->assertTrue($data['capabilities']['edit']);

        $asset = $this->reloadAsset($data['id']);
        $this->assertSame(self::OWNER, $asset->getOwnerId());
        $this->assertSame($workspace->getId(), $asset->getWorkspaceId());
        $this->assertNull($asset->getKey());
    }

    public function testCreateAssetFromASourceUrl(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFile' => [
                'url' => 'https://example.com/files/photo.jpg',
                'originalName' => 'photo.jpg',
            ],
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        // The type is guessed from the extension
        $this->assertSame('image/jpeg', $data['source']['file']['type']);
        $this->assertSame('https://example.com/files/photo.jpg', $data['source']['file']['url']);

        $asset = $this->reloadAsset($data['id']);
        $this->assertSame('url', $asset->getSource()->getStorage());
        $this->assertSame($workspace->getId(), $asset->getSource()->getWorkspaceId());
    }

    #[DataProvider('sourceFileNameProvider')]
    public function testSourceFileTypeIsReadFromTheNameOrTheUrlPath(string $url, ?string $originalName, string $expectedType): void
    {
        $workspace = $this->createOwnedWorkspace();

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFile' => array_filter([
                'url' => $url,
                'originalName' => $originalName,
            ]),
        ])->toArray(false);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($expectedType, $data['source']['file']['type']);

        $source = $this->reloadAsset($data['id'])->getSource();
        $this->assertSame($originalName, $source->getOriginalName());
        $this->assertSame($url, $source->getPath());
    }

    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function sourceFileNameProvider(): array
    {
        return [
            'a "?" belongs to the file name' => ['https://example.com/permalink/v1/1/42/document/', 'Flower Ros? and fl?tes.jpg', 'image/jpeg'],
            'the query string of the URL is not its file name' => ['https://example.com/files/photo.png?token=secret.pdf', null, 'image/png'],
            'the name wins over the URL' => ['https://example.com/files/photo.png?token=secret', 'what?.pdf', 'application/pdf'],
        ];
    }

    #[DataProvider('sourceUrlProvider')]
    public function testSourceUrlScheme(string $url, int $expectedStatus): void
    {
        $workspace = $this->createOwnedWorkspace();

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFile' => [
                'url' => $url,
                'originalName' => 'photo.jpg',
            ],
        ]);
        $this->assertResponseStatusCodeSame($expectedStatus);
    }

    /**
     * @return list<array{string, int}>
     */
    public static function sourceUrlProvider(): array
    {
        return [
            ['https://example.com/files/photo.jpg', 201],
            ['HTTP://example.com/files/photo.jpg', 201],
            ['javascript:alert(1)', 422],
            ['JavaScript://example.com/%0Aalert(1)', 422],
            [' https://example.com/files/photo.jpg', 422],
            ['data:text/html,<script>alert(1)</script>', 422],
            ['indexer:///e2e/photo.jpg', 422],
            ['ftp://example.com/photo.jpg', 422],
            ['//example.com/photo.jpg', 422],
            ['https:///photo.jpg', 422],
        ];
    }

    public function testRenditionSourceUrlScheme(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFile' => [
                'url' => 'https://example.com/files/photo.jpg',
            ],
            'renditions' => [
                [
                    'name' => 'preview',
                    'sourceFile' => [
                        'url' => 'javascript:alert(1)',
                        'originalName' => 'preview.jpg',
                    ],
                ],
            ],
        ]);
        $this->assertResponseStatusCodeSame(422);
    }

    #[DataProvider('alternateUrlProvider')]
    public function testAlternateUrlScheme(string $url, int $expectedStatus): void
    {
        $workspace = $this->createOwnedWorkspace();

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFile' => [
                'url' => 'https://example.com/files/photo.jpg',
                'alternateUrls' => [
                    ['type' => 'open', 'url' => $url],
                ],
            ],
        ]);
        $this->assertResponseStatusCodeSame($expectedStatus);
    }

    /**
     * @return list<array{string, int}>
     */
    public static function alternateUrlProvider(): array
    {
        return [
            ['https://example.com/hd/photo.jpg', 201],
            ['indexer:///e2e/src/Dossier Accentué/Été 2024.txt', 201],
            ['javascript:alert(document.domain)', 422],
            ['JavaScript:alert(document.domain)', 422],
            [' javascript:alert(document.domain)', 422],
            ['vbscript:msgbox(1)', 422],
            ['data:text/html,<script>alert(1)</script>', 422],
            ['/relative/path.jpg', 422],
        ];
    }

    public function testPrivateSourceUrlIsNotExposed(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFile' => [
                'url' => 'https://example.com/private/doc.pdf',
                'isPrivate' => true,
            ],
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('application/pdf', $data['source']['file']['type']);
        $this->assertArrayNotHasKey('url', $data['source']['file']);
    }

    public function testCreateAssetFromTheSourceOfAnotherAsset(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $file = $this->createFile($workspace);
        $asset = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setSource($file);
        self::getEntityManager()->flush();
        $this->createSourceRendition($asset);

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFileId' => $file->getId(),
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($file->getId(), $data['source']['file']['id']);
    }

    public function testCreateAssetFromAFileUsedNowhereIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $file = $this->createFile($workspace);

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFileId' => $file->getId(),
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateAssetFromAFileOfAnotherWorkspaceIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $otherWorkspace = $this->createAnotherWorkspace('other-ws');
        $file = $this->createFile($otherWorkspace);

        $response = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'sourceFileId' => $file->getId(),
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('does not belong to workspace', $this->errorMessage($response));
    }

    public function testCreateAssetWithTags(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $definition = $this->getOrCreateTagsDefinition($workspace);
        $foo = $this->findOrCreateTagEntity('foo', $workspace);
        $bar = $this->findOrCreateTagEntity('bar', $workspace);

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'attributes' => [
                ['definitionId' => $definition->getId(), 'value' => $foo->getId()],
                ['definitionId' => $definition->getId(), 'value' => $bar->getId()],
            ],
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $values = array_map(
            fn (Attribute $attribute): string => $attribute->getValue(),
            self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $data['id'], 'definition' => $definition->getId()]),
        );
        $this->assertEqualsCanonicalizing([$foo->getId(), $bar->getId()], $values);
    }

    public function testCreateAssetWithATagOfAnotherWorkspaceIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $otherWorkspace = $this->createAnotherWorkspace('other-ws');
        $definition = $this->getOrCreateTagsDefinition($workspace);
        $tag = $this->findOrCreateTagEntity('foreign', $otherWorkspace);

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'attributes' => [
                ['definitionId' => $definition->getId(), 'value' => $tag->getId()],
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(0, self::getEntityManager()->getRepository(Attribute::class)->count(['value' => $tag->getId()]));
    }

    public function testCreateAssetInACollection(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $collection = $this->createCollection(['ownerId' => self::OWNER, 'name' => 'Destination']);

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'collection' => '/collections/'.$collection->getId(),
            'relationExtraMetadata' => ['foo' => 'bar'],
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('/collections/'.$collection->getId(), $data['referenceCollection']['@id']);
        $this->assertSame(['Destination'], array_column($data['collections'], 'name'));

        $asset = $this->reloadAsset($data['id']);
        $this->assertSame($collection->getId(), $asset->getReferenceCollectionId());
        $this->assertCount(1, $asset->getCollections());
    }

    public function testWorkspaceIsDeducedFromTheCollection(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $collection = $this->createCollection(['ownerId' => self::OWNER]);

        $data = $this->request('POST', '/assets', self::OWNER, [
            'collection' => '/collections/'.$collection->getId(),
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('/workspaces/'.$workspace->getId(), $data['workspace']['@id']);
        $this->assertSame($collection->getId(), $this->reloadAsset($data['id'])->getReferenceCollectionId());
    }

    public function testWorkspaceOrCollectionIsRequired(): void
    {
        $this->createOwnedWorkspace();

        // The access check (CREATE needs a workspace) runs before the validation...
        $this->request('POST', '/assets', self::OWNER, [
            'name' => 'Nowhere',
        ]);
        $this->assertResponseStatusCodeSame(403);

        // ...which an admin reaches
        $this->request('POST', '/assets', self::ADMIN, [
            'name' => 'Nowhere',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(0, self::getEntityManager()->getRepository(Asset::class)->count([]));
    }

    public function testCreateAssetInACollectionOfAnotherWorkspaceIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $otherWorkspace = $this->createAnotherWorkspace('other-ws');
        $collection = $this->createCollection(['ownerId' => self::OWNER, 'workspace' => $otherWorkspace]);

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'collection' => '/collections/'.$collection->getId(),
        ]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testNameIsLimitedTo255Characters(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'name' => str_repeat('a', 256),
        ]);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testAMultipleDefinitionFilledFromTheNameIsIgnored(): void
    {
        $workspace = $this->createOwnedWorkspace();
        // Persisted without validation, like an inconsistent definition already in the database
        $keywords = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Keywords',
            'multiple' => true,
            'no_flush' => true,
        ]);
        $keywords->setFillFromName(true);
        self::getEntityManager()->flush();

        $data = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'name' => 'Sunset',
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $em = self::getEntityManager();
        $em->clear();
        $this->assertSame([], $em->getRepository(Attribute::class)->findBy(['definition' => $keywords->getId()]));

        $nameDefinition = $em->getRepository(AttributeDefinition::class)->findOneBy([
            'workspace' => $workspace->getId(),
            'slug' => 'name',
        ]);
        $nameAttributes = $em->getRepository(Attribute::class)->findBy([
            'definition' => $nameDefinition->getId(),
            'asset' => $data['id'],
        ]);
        $this->assertCount(1, $nameAttributes);
        $this->assertSame('Sunset', $nameAttributes[0]->getValue());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function privacyProvider(): iterable
    {
        yield 'privacy' => [['privacy' => WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE], WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE];
        yield 'privacyLabel' => [['privacyLabel' => 'public'], WorkspaceItemPrivacyInterface::PUBLIC];
        yield 'privacy wins over privacyLabel' => [['privacy' => WorkspaceItemPrivacyInterface::PRIVATE, 'privacyLabel' => 'public'], WorkspaceItemPrivacyInterface::PRIVATE];
        yield 'none' => [[], WorkspaceItemPrivacyInterface::SECRET];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('privacyProvider')]
    public function testWorkspaceOwnerSetsThePrivacy(array $payload, int $expectedPrivacy): void
    {
        $workspace = $this->createOwnedWorkspace();

        $data = $this->request('POST', '/assets', self::OWNER, array_merge([
            'workspace' => '/workspaces/'.$workspace->getId(),
        ], $payload))->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($expectedPrivacy, $data['privacy']);
    }

    public function testInvalidPrivacyLabelIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $response = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'privacyLabel' => 'everybody',
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('Invalid privacyLabel', $this->errorMessage($response));
    }

    public function testOutOfRangePrivacyIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'privacy' => 42,
        ]);

        $this->assertResponseStatusCodeSame(422);
    }

    /**
     * Without EDIT_PERMISSIONS (workspace owner or explicit grant), the
     * requested privacy is silently ignored.
     */
    public function testContributorCannotChooseThePrivacy(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->grantContributor(self::OTHER, $workspace);

        $data = $this->request('POST', '/assets', self::OTHER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'privacy' => WorkspaceItemPrivacyInterface::PUBLIC,
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(WorkspaceItemPrivacyInterface::SECRET, $data['privacy']);
        $this->assertSame(self::OTHER, $data['owner']['id']);
        $this->assertTrue($data['capabilities']['edit']);
        $this->assertFalse($data['capabilities']['editPermissions']);
    }

    public function testCreationRequiresTheChildCreatePermission(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $payload = ['workspace' => '/workspaces/'.$workspace->getId()];

        // Not even member of the workspace
        $this->request('POST', '/assets', self::OTHER, $payload);
        $this->assertResponseStatusCodeSame(403);

        // Member (VIEW) only
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $this->request('POST', '/assets', self::OTHER, $payload);
        $this->assertResponseStatusCodeSame(403);

        $this->grantContributor(self::OTHER, $workspace);
        $this->request('POST', '/assets', self::OTHER, $payload);
        $this->assertResponseStatusCodeSame(201);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function getMultipartCreations(): iterable
    {
        yield 'single' => [false];
        yield 'multiple' => [true];
    }

    /**
     * Completing the upload would leave on S3 an object that no asset references.
     */
    #[DataProvider('getMultipartCreations')]
    public function testUploadIsNotCompletedWithoutTheRightToCreate(bool $multiple): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $upload = $this->createUpload("\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x01\x00H\x00H\x00\x00\xff\xdb\x00C\x00", 'photo.jpg', 'image/jpeg', self::OTHER);
        $asset = [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'multipart' => self::multipartPayload($upload),
        ];
        $uri = $multiple ? '/assets/multiple' : '/assets';
        $payload = $multiple ? ['assets' => [$asset]] : $asset;

        $this->request('POST', $uri, self::OTHER, $payload);
        $this->assertResponseStatusCodeSame(403);

        self::getEntityManager()->clear();
        $stored = self::getEntityManager()->find(MultipartUpload::class, $upload->getId());
        $this->assertFalse($stored->isComplete());
        $this->assertFalse($stored->isConsumed());
        $this->assertSame(0, self::getEntityManager()->getRepository(Asset::class)->count([]));

        // The upload can still be used where the user is allowed to
        $this->grantContributor(self::OTHER, $workspace);
        $this->request('POST', $uri, self::OTHER, $payload);
        $this->assertResponseStatusCodeSame(201);

        self::getEntityManager()->clear();
        $this->assertTrue(self::getEntityManager()->find(MultipartUpload::class, $upload->getId())->isComplete());
    }

    public function testChildCreateOnACollectionAllowsCreatingInIt(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $collection = $this->createCollection(['ownerId' => self::OWNER]);
        $this->grantUserOnObject(self::OTHER, $collection, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);

        $this->request('POST', '/assets', self::OTHER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->request('POST', '/assets', self::OTHER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'collection' => '/collections/'.$collection->getId(),
        ]);
        $this->assertResponseStatusCodeSame(201);
    }

    public function testStoryCreationRequiresTheRightToCreateInItsDestination(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $collection = $this->createCollection(['ownerId' => self::OWNER]);
        $item = $this->createAsset(['ownerId' => self::OWNER, 'collectionId' => $collection->getId()]);
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $this->grantUserOnObject(self::OTHER, $collection, PermissionInterface::VIEW);
        $story = [
            'isStory' => true,
            'name' => 'My story',
            'storyAssets' => [$item->getId()],
        ];
        $inCollection = ['collection' => '/collections/'.$collection->getId()];

        foreach ([$inCollection, ['workspace' => '/workspaces/'.$workspace->getId()]] as $destination) {
            $this->request('POST', '/assets', self::OTHER, $story + $destination);
            $this->assertResponseStatusCodeSame(403);
            $this->assertStoredAssetsAndCollections(1, 1);
            $this->assertCount(1, $this->reloadAsset($item->getId())->getCollections());
        }

        $this->grantUserOnObject(self::OTHER, $collection, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);
        $data = $this->request('POST', '/assets', self::OTHER, $story + $inCollection)->toArray();
        $this->assertResponseStatusCodeSame(201);

        $created = $this->reloadAsset($data['id']);
        $this->assertTrue($created->isStory());
        $this->assertSame($collection->getId(), $created->getReferenceCollectionId());
        $storyCollectionId = $created->getStoryCollection()->getId();
        $itemCollectionIds = $this->reloadAsset($item->getId())->getCollections()
            ->map(fn (CollectionAsset $collectionAsset): string => $collectionAsset->getCollection()->getId())
            ->toArray();
        $this->assertEqualsCanonicalizing([$collection->getId(), $storyCollectionId], $itemCollectionIds);
    }

    public function testMultipleStoryCreationRequiresTheRightToCreateInItsDestination(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $collection = $this->createCollection(['ownerId' => self::OWNER]);
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $this->grantUserOnObject(self::OTHER, $collection, PermissionInterface::VIEW);
        $payload = fn (array $destination): array => [
            'isStory' => true,
            'story' => ['name' => 'My story'],
            'assets' => [
                ['name' => 'Page 1'] + $destination,
                ['name' => 'Page 2'] + $destination,
            ],
        ];
        $inCollection = ['collection' => '/collections/'.$collection->getId()];

        foreach ([$inCollection, ['workspace' => '/workspaces/'.$workspace->getId()]] as $destination) {
            $this->request('POST', '/assets/multiple', self::OTHER, $payload($destination));
            $this->assertResponseStatusCodeSame(403);
            $this->assertStoredAssetsAndCollections(0, 1);
        }

        $this->grantUserOnObject(self::OTHER, $collection, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);
        $data = $this->request('POST', '/assets/multiple', self::OTHER, $payload($inCollection))->toArray();
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($collection->getId(), $this->reloadAsset($data['assets'][0]['id'])->getReferenceCollectionId());
    }

    public function testAnonymousCannotCreate(): void
    {
        $workspace = $this->createOwnedWorkspace(self::OWNER, ['public' => true]);

        // The owner is resolved before the access check: without user, it must be given...
        $response = $this->request('POST', '/assets', null, [
            'workspace' => '/workspaces/'.$workspace->getId(),
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('ownerId', $this->errorMessage($response));

        // ...and even then, an anonymous user cannot create in a public workspace
        $this->request('POST', '/assets', null, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'ownerId' => self::OWNER,
        ]);
        $this->assertResponseStatusCodeSame(401);
        $this->assertSame(0, self::getEntityManager()->getRepository(Asset::class)->count([]));
    }

    public function testClientCredentialsMustProvideTheOwner(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $headers = ['Authorization' => 'Bearer '.KeycloakClientTestMock::getClientCredentialJwt('asset:create asset:read')];

        $response = $this->request('POST', '/assets', null, [
            'workspace' => '/workspaces/'.$workspace->getId(),
        ], ['headers' => $headers]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('ownerId', $this->errorMessage($response));

        $data = $this->request('POST', '/assets', null, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'ownerId' => self::OTHER,
        ], ['headers' => $headers])->toArray();
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(self::OTHER, $this->reloadAsset($data['id'])->getOwnerId());
    }

    /**
     * The key identifies an asset within its workspace: posting it again
     * updates the existing asset instead of creating a new one. The name only
     * fills an empty name attribute, so it is kept.
     */
    public function testKeyMakesCreationIdempotent(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $payload = [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'key' => 'my-key',
            'name' => 'First',
            'extraMetadata' => ['v' => 1],
        ];

        $first = $this->request('POST', '/assets', self::OWNER, $payload)->toArray();
        $this->assertResponseStatusCodeSame(201);

        $second = $this->request('POST', '/assets', self::OWNER, array_merge($payload, [
            'name' => 'Second',
            'extraMetadata' => ['v' => 2],
        ]))->toArray();
        $this->assertResponseStatusCodeSame(201);

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame('First', $second['name']);
        $this->assertSame(['v' => 2], $second['extraMetadata']);
        $this->assertSame(1, self::getEntityManager()->getRepository(Asset::class)->count(['key' => 'my-key']));
    }

    public function testSameKeyInAnotherWorkspaceCreatesAnotherAsset(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $otherWorkspace = $this->createAnotherWorkspace('other-ws');

        $first = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'key' => 'shared-key',
        ])->toArray();
        $second = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$otherWorkspace->getId(),
            'key' => 'shared-key',
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $this->assertNotSame($first['id'], $second['id']);
    }

    /**
     * Reusing the key of an asset the user cannot edit must not let him
     * overwrite it.
     */
    public function testKeyOfAnAssetTheUserCannotEditIsNotOverwritable(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $existing = $this->createAsset(['ownerId' => self::OWNER, 'name' => 'Original', 'no_flush' => true]);
        $existing->setKey('secret-key');
        self::getEntityManager()->flush();
        $this->grantContributor(self::OTHER, $workspace);

        $this->request('POST', '/assets', self::OTHER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'key' => 'secret-key',
            'name' => 'Hijacked',
            'extraMetadata' => ['hijacked' => true],
        ]);

        $this->assertResponseStatusCodeSame(403);
        $asset = $this->reloadAsset($existing->getId());
        $this->assertSame([], $asset->getExtraMetadata());
    }

    public function testCreateMultipleAssets(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $collection = $this->createCollection(['ownerId' => self::OWNER]);

        $response = $this->request('POST', '/assets/multiple', self::OWNER, [
            'assets' => [
                ['workspace' => '/workspaces/'.$workspace->getId(), 'name' => 'A', 'collection' => '/collections/'.$collection->getId()],
                ['workspace' => '/workspaces/'.$workspace->getId(), 'name' => 'B'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertSame(['A', 'B'], array_column($data['assets'], 'name'));
        foreach ($data['assets'] as $asset) {
            $this->assertMatchesUuid($asset['id']);
            $this->assertSame(self::OWNER, $this->reloadAsset($asset['id'])->getOwnerId());
        }
        $this->assertSame($collection->getId(), $this->reloadAsset($data['assets'][0]['id'])->getReferenceCollectionId());
    }

    public function testCreateMultipleAssetsAsAStory(): void
    {
        $workspace = $this->createOwnedWorkspace();

        $data = $this->request('POST', '/assets/multiple', self::OWNER, [
            'isStory' => true,
            'story' => ['name' => 'My story'],
            'assets' => [
                ['workspace' => '/workspaces/'.$workspace->getId(), 'name' => 'Page 1'],
                ['workspace' => '/workspaces/'.$workspace->getId(), 'name' => 'Page 2'],
            ],
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        // The story asset comes first
        $this->assertSame(['My story', 'Page 1', 'Page 2'], array_column($data['assets'], 'name'));

        $story = $this->reloadAsset($data['assets'][0]['id']);
        $this->assertTrue($story->isStory());
        $storyCollectionId = $story->getStoryCollection()->getId();
        foreach ([1, 2] as $i) {
            $this->assertSame($storyCollectionId, $this->reloadAsset($data['assets'][$i]['id'])->getReferenceCollectionId());
        }
    }

    public function testCreateMultipleAssetsIsAllOrNothing(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $forbiddenWorkspace = $this->createAnotherWorkspace('forbidden-ws', self::ADMIN);

        $this->request('POST', '/assets/multiple', self::OWNER, [
            'assets' => [
                ['workspace' => '/workspaces/'.$workspace->getId(), 'name' => 'Allowed'],
                ['workspace' => '/workspaces/'.$forbiddenWorkspace->getId(), 'name' => 'Forbidden'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, self::getEntityManager()->getRepository(Asset::class)->count([]));
    }

    public function testOwnerIdOfAnotherUserIsReservedToAdmins(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $payload = fn (string $ownerId): array => [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'ownerId' => $ownerId,
        ];

        $this->request('POST', '/assets', self::OWNER, $payload(self::OTHER));
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, self::getEntityManager()->getRepository(Asset::class)->count([]));

        $data = $this->request('POST', '/assets', self::OWNER, $payload(self::OWNER))->toArray();
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(self::OWNER, $this->reloadAsset($data['id'])->getOwnerId());

        $data = $this->request('POST', '/assets', self::ADMIN, $payload(self::OTHER))->toArray();
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(self::OTHER, $this->reloadAsset($data['id'])->getOwnerId());
    }

    public function testNestedRenditionOfAnotherWorkspaceDefinitionIsRejected(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $otherWorkspace = $this->createAnotherWorkspace('other-ws');
        $em = self::getEntityManager();
        $foreignDefinition = $em->getRepository(RenditionDefinition::class)->findOneBy(['workspace' => $otherWorkspace->getId()]);
        $definition = $em->getRepository(RenditionDefinition::class)->findOneBy(['workspace' => $workspace->getId()]);
        $payload = fn (RenditionDefinition $definition): array => [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'renditions' => [
                [
                    'definitionId' => $definition->getId(),
                    'sourceFile' => [
                        'url' => 'https://example.com/files/rendition.jpg',
                    ],
                ],
            ],
        ];

        $response = $this->request('POST', '/assets', self::OWNER, $payload($foreignDefinition));
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('not found', $this->errorMessage($response));
        $this->assertSame(0, self::getEntityManager()->getRepository(Asset::class)->count([]));

        $this->request('POST', '/assets', self::OWNER, $payload($definition));
        $this->assertResponseStatusCodeSame(201);
    }

    public function testRelationshipRequiresAReadableItemOfTheSameWorkspace(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $source = $this->createAsset(['ownerId' => self::OWNER, 'workspace' => $workspace]);
        $unreadable = $this->createAsset(['ownerId' => self::ADMIN, 'workspace' => $this->createAnotherWorkspace('foreign-ws', self::ADMIN)]);
        $otherWorkspaceAsset = $this->createAsset(['ownerId' => self::OWNER, 'workspace' => $this->createAnotherWorkspace('other-ws')]);
        $unusedFile = $this->createFile($workspace);
        $payload = fn (array $relationship): array => [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'relationship' => array_merge(['type' => 'save_as'], $relationship),
        ];

        $response = $this->request('POST', '/assets', self::OWNER, $payload(['source' => $unreadable->getId()]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('not found', $this->errorMessage($response));

        $response = $this->request('POST', '/assets', self::OWNER, $payload(['source' => $otherWorkspaceAsset->getId()]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('does not belong to the asset workspace', $this->errorMessage($response));

        $response = $this->request('POST', '/assets', self::OWNER, $payload(['source' => $source->getId(), 'sourceFileId' => $unusedFile->getId()]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('not found', $this->errorMessage($response));

        $this->request('POST', '/assets', self::OWNER, ['workspace' => '/workspaces/'.$workspace->getId(), 'relationship' => ['type' => 'save_as']]);
        $this->assertResponseStatusCodeSame(400);

        $this->assertSame(0, self::getEntityManager()->getRepository(AssetRelationship::class)->count([]));

        $data = $this->request('POST', '/assets', self::OWNER, $payload(['source' => $source->getId()]))->toArray();
        $this->assertResponseStatusCodeSame(201);
        $relationship = self::getEntityManager()->getRepository(AssetRelationship::class)->findOneBy(['target' => $data['id']]);
        $this->assertSame($source->getId(), $relationship->getSource()->getId());
    }

    /**
     * "Keywords" accepts 2 to 3 values: a mandatory attribute.
     */
    private function createBoundedKeywords(Workspace $workspace, ?\Closure $configure = null): AttributeDefinition
    {
        $keywords = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Keywords',
            'multiple' => true,
            'no_flush' => true,
        ]);
        $keywords->setMinEntries(2);
        $keywords->setMaxEntries(3);
        if (null !== $configure) {
            $configure($keywords);
        }
        self::getEntityManager()->flush();

        return $keywords;
    }

    /**
     * @param list<mixed>          $values
     * @param array<string, mixed> $payload
     */
    private function createWithKeywords(Workspace $workspace, AttributeDefinition $keywords, array $values, array $payload = []): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        return $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'attributes' => array_map(static fn (mixed $value): array => ['definitionId' => $keywords->getId(), 'value' => $value], $values),
            ...$payload,
        ]);
    }

    public function testTheNumberOfValuesOfANewAssetIsChecked(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $keywords = $this->createBoundedKeywords($workspace);

        $response = $this->createWithKeywords($workspace, $keywords, ['a']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('attributes: Attribute "Keywords" needs at least 2 values', $this->errorMessage($response));

        $response = $this->createWithKeywords($workspace, $keywords, ['a', 'b', 'c', 'd']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" accepts 3 values at most', $this->errorMessage($response));

        // The inputs of a definition add up, whatever their shape; an empty value is none
        $response = $this->createWithKeywords($workspace, $keywords, [['a', 'b'], ['c', 'd']]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" accepts 3 values at most', $this->errorMessage($response));

        $response = $this->createWithKeywords($workspace, $keywords, ['a', ' ']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" needs at least 2 values', $this->errorMessage($response));
        $this->assertStoredAssetsAndCollections(0, 0);

        $data = $this->createWithKeywords($workspace, $keywords, [['a', 'b'], 'c'])->toArray(false);
        $this->assertResponseStatusCodeSame(201);
        $this->assertCount(3, self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $data['id'], 'definition' => $keywords->getId()]));
    }

    public function testAMandatoryAttributeIsRequiredFromANewAsset(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $keywords = $this->createBoundedKeywords($workspace);

        $response = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'name' => 'No keyword',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('attributes: Attribute "Keywords" is required: it needs at least 2 values', $this->errorMessage($response));

        $response = $this->createWithKeywords($workspace, $keywords, []);
        $this->assertResponseStatusCodeSame(422);

        $response = $this->request('POST', '/assets/multiple', self::OWNER, [
            'assets' => [
                ['workspace' => '/workspaces/'.$workspace->getId(), 'attributes' => [['definitionId' => $keywords->getId(), 'value' => ['a', 'b']]]],
                ['workspace' => '/workspaces/'.$workspace->getId(), 'name' => 'No keyword'],
            ],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" is required', $this->errorMessage($response));
        $this->assertStoredAssetsAndCollections(0, 0);
    }

    /**
     * @return iterable<string, array{\Closure(AttributeDefinition, self): void}>
     */
    public static function getMandatoryAttributeExemptions(): iterable
    {
        yield 'disabled definition' => [static fn (AttributeDefinition $d) => $d->setEnabled(false)];
        yield 'not editable' => [static fn (AttributeDefinition $d) => $d->setEditable(false)];
        yield 'not editable in the GUI' => [static fn (AttributeDefinition $d) => $d->setEditableInGui(false)];
        yield 'for the stories only' => [static fn (AttributeDefinition $d) => $d->setTarget(AssetTypeEnum::Story)];
        yield 'filled from initial values' => [static fn (AttributeDefinition $d) => $d->setInitialValues(['en' => '{{ file.type }}'])];
        yield 'read from the metadata' => [static fn (AttributeDefinition $d) => $d->setReadFromMetadata(['IPTC:Keywords'])];
        yield 'invalid values allowed' => [static fn (AttributeDefinition $d) => $d->setAllowInvalid(true)];
        yield 'policy the user cannot edit' => [static function (AttributeDefinition $d, self $test): void {
            $d->setPolicy($test->createAttributePolicy(['name' => 'Locked', 'editable' => false, 'workspace' => $d->getWorkspace(), 'no_flush' => true]));
        }];
    }

    /**
     * @param \Closure(AttributeDefinition, self): void $configure
     */
    #[DataProvider('getMandatoryAttributeExemptions')]
    public function testAMandatoryAttributeTheUserCannotFillIsNotRequired(\Closure $configure): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->createBoundedKeywords($workspace, fn (AttributeDefinition $d) => $configure($d, $this));
        // A contributor: the owner of the workspace edits every policy
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $this->grantContributor(self::OTHER, $workspace);

        $this->request('POST', '/assets', self::OTHER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'name' => 'No keyword',
        ]);

        $this->assertResponseStatusCodeSame(201);
    }

    public function testAMandatoryAttributeIsRequiredFromAContributorToo(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->createBoundedKeywords($workspace);
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());
        $this->grantContributor(self::OTHER, $workspace);

        $this->request('POST', '/assets', self::OTHER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'name' => 'No keyword',
        ]);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testAMandatoryAttributeOfTheAssetsIsNotRequiredFromAStory(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $keywords = $this->createBoundedKeywords($workspace, static fn (AttributeDefinition $d) => $d->setTarget(AssetTypeEnum::Asset));

        $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'isStory' => true,
            'name' => 'A story',
        ]);
        $this->assertResponseStatusCodeSame(201);

        $this->createWithKeywords($workspace, $keywords, []);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testEachFilledLocaleOfANewAssetReachesTheMinimum(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $keywords = $this->createBoundedKeywords($workspace, static fn (AttributeDefinition $d) => $d->setTranslatable(true));
        $create = fn (array $attributes): \Symfony\Contracts\HttpClient\ResponseInterface => $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'attributes' => array_map(static fn (array $a): array => ['definitionId' => $keywords->getId(), ...$a], $attributes),
        ]);

        // One locale is enough
        $create([['value' => ['un', 'deux'], 'locale' => 'fr']]);
        $this->assertResponseStatusCodeSame(201);

        $response = $create([['value' => ['un', 'deux'], 'locale' => 'fr'], ['value' => 'one', 'locale' => 'en']]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" (en) needs at least 2 values', $this->errorMessage($response));

        $response = $create([['value' => ['un', 'deux', 'trois', 'quatre'], 'locale' => 'fr'], ['value' => ['one', 'two'], 'locale' => 'en']]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Attribute "Keywords" (fr) accepts 3 values at most', $this->errorMessage($response));
    }

    public function testAValueOfANewAssetOutOfTheLimitsIsRefused(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $title = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Title', 'no_flush' => true]);
        $title->setMaxLength(10);
        $rating = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Rating', 'type' => NumberAttributeType::NAME, 'no_flush' => true]);
        $rating->setMinValue(1);
        $rating->setMaxValue(5);
        self::getEntityManager()->flush();
        $create = fn (AttributeDefinition $definition, mixed $value): \Symfony\Contracts\HttpClient\ResponseInterface => $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'attributes' => [['definitionId' => $definition->getId(), 'value' => $value]],
        ]);

        $response = $create($title, 'A title far too long');
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('This value is too long: 20 characters, 10 at most', $this->errorMessage($response));

        $response = $create($rating, 6);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('This value is too high: 6, 5 at most', $this->errorMessage($response));

        $create($title, 'Ten chars!');
        $this->assertResponseStatusCodeSame(201);
        $create($rating, 1);
        $this->assertResponseStatusCodeSame(201);

        $em = self::getEntityManager();
        $title = $em->find(AttributeDefinition::class, $title->getId());
        $title->setAllowInvalid(true);
        $em->persist($title);
        $em->flush();
        $data = $create($title, 'A title far too long')->toArray(false);
        $this->assertResponseStatusCodeSame(201);
        $attribute = $em->getRepository(Attribute::class)->findOneBy(['asset' => $data['id'], 'definition' => $title->getId()]);
        $this->assertTrue($attribute->isInvalid(), 'kept and flagged when invalid values are allowed');
    }

    public function testAnUpsertByKeyIsNoCreation(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $keywords = $this->createBoundedKeywords($workspace);

        $first = $this->createWithKeywords($workspace, $keywords, ['a', 'b'], ['key' => 'my-key'])->toArray(false);
        $this->assertResponseStatusCodeSame(201);

        // Nothing is asked from the asset the key already names
        $second = $this->request('POST', '/assets', self::OWNER, [
            'workspace' => '/workspaces/'.$workspace->getId(),
            'key' => 'my-key',
            'extraMetadata' => ['v' => 2],
        ])->toArray(false);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($first['id'], $second['id']);
    }

    private function assertStoredAssetsAndCollections(int $assets, int $collections): void
    {
        $em = self::getEntityManager();
        $this->assertSame($assets, $em->getRepository(Asset::class)->count([]));
        $this->assertSame($collections, $em->getRepository(Collection::class)->count([]));
    }

    private function grantContributor(string $userId, Workspace $workspace): void
    {
        $this->grantUserOnObject($userId, $workspace, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);
    }
}
