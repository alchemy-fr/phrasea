<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Social;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Asset;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Share;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * Authenticated share management: `POST /shares`, `GET /shares?assetId=`,
 * `GET|PUT|DELETE /shares/{id}`.
 *
 * Rights (ShareVoter): creating needs READ + SHARE on every asset; the share
 * owner or anyone able to share all its assets may read/edit/delete it; a
 * valid token grants READ only.
 *
 * Setup: USER owns the workspace (so may share anything in it), OTHER_USER is
 * a workspace member who can only read the "public in workspace" asset.
 */
final class ShareApiTest extends AbstractDataboxTestCase
{
    use SocialTestTrait;

    private const string USER = KeycloakClientTestMock::USER_UID;
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    private Workspace $workspace;
    private Asset $asset;

    private function setUpWorkspace(): void
    {
        $this->workspace = $this->createNamedWorkspace(self::USER, 'share-ws');
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());

        $this->asset = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);
        $this->asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        self::getEntityManager()->flush();
    }

    public function testCreateShareRequiresAuthentication(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $client->request('POST', '/shares', [
            'json' => ['assets' => [self::assetIri($this->asset)]],
        ]);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testWorkspaceOwnerCreatesShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $response = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'name' => 'For the client',
                'startsAt' => '2020-01-01T00:00:00+00:00',
                'expiresAt' => '2100-01-01T00:00:00+00:00',
            ],
        ]));
        $this->assertResponseStatusCodeSame(201);

        $data = $response->toArray();
        $this->assertSame('For the client', $data['name']);
        $this->assertTrue($data['enabled']);
        $this->assertSame(64, strlen((string) $data['token']));
        $this->assertCount(1, $data['assets']);
        $this->assertStringStartsWith('2100-01-01', $data['expiresAt']);
        $this->assertStringStartsWith('2020-01-01', $data['startsAt']);
        $this->assertSame([], $data['alternateUrls']);
        $this->assertSame([], $data['attachments']);

        $share = self::getEntityManager()->find(Share::class, $data['id']);
        $this->assertSame(self::USER, $share->getOwnerId(), 'The share belongs to its creator');
    }

    public function testShareNarrowsDownTheDeliveredRenditions(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $file = $this->createStorageFile($this->workspace, 'shares/foo.jpg');
        $definitions = [];
        foreach (['preview', 'thumbnail', 'original'] as $name) {
            $definitions[$name] = $this->createRenditionDefinition($this->workspace, $name, 'original' !== $name);
            $this->createRendition($this->asset, $definitions[$name], $file);
        }
        $definitions['thumbnail']->setUseAsThumbnail(true);
        $definitions['preview']->setUseAsPreview(true);
        self::getEntityManager()->flush();

        // Without a selection: every rendition of a public policy
        $data = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => ['assets' => [self::assetIri($this->asset)]],
        ]))->toArray();
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame([], $data['renditionDefinitions']);
        $this->assertFalse($data['renditionsRestricted']);
        $this->assertEqualsCanonicalizing(['preview', 'thumbnail'], array_column($data['alternateUrls'], 'name'));

        $response = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'renditionDefinitions' => ['/rendition-definitions/'.$definitions['thumbnail']->getId()],
            ],
        ]));
        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertCount(1, $data['renditionDefinitions']);
        $this->assertTrue($data['renditionsRestricted']);
        $this->assertSame(['thumbnail'], array_column($data['alternateUrls'], 'name'));
        // The sharer manages the assets of the link from their thumbnails
        $this->assertNotNull($data['assets'][0]['thumbnail']['file']['url'] ?? null, 'The thumbnail of a shared asset is listed');

        $public = $client->request('GET', sprintf('/shares/%s/public?token=%s', $data['id'], $data['token']))->toArray();
        $this->assertSame(['thumbnail'], array_column($public['alternateUrls'], 'name'));
        // The renditions embedded in the shared assets follow the selection too
        $this->assertNotNull($public['assets'][0]['thumbnail']['file']['url'] ?? null);
        $this->assertNull($public['assets'][0]['preview'] ?? null, 'An unselected rendition is never embedded');

        // The rendition route follows the selection too
        $renditionUrl = fn (string $definitionId): string => sprintf('/s/%s/a/%s/r/%s?token=%s', $data['id'], $this->asset->getId(), $definitionId, $data['token']);
        $client->request('GET', $renditionUrl($definitions['thumbnail']->getId()));
        $this->assertResponseStatusCodeSame(302);
        $client->request('GET', $renditionUrl($definitions['preview']->getId()));
        $this->assertResponseStatusCodeSame(404);

        // The selection can be changed afterwards
        $response = $client->request('PATCH', '/shares/'.$data['id'], self::patchOptions(self::USER, [
            'json' => ['renditionDefinitions' => ['/rendition-definitions/'.$definitions['preview']->getId()]],
        ]));
        $this->assertResponseIsSuccessful();
        $this->assertSame(['preview'], array_column($response->toArray()['alternateUrls'], 'name'));

        // ...and cleared: every rendition of a public policy again
        $response = $client->request('PATCH', '/shares/'.$data['id'], self::patchOptions(self::USER, [
            'json' => ['renditionDefinitions' => []],
        ]));
        $this->assertResponseIsSuccessful();
        $this->assertFalse($response->toArray()['renditionsRestricted']);
        $this->assertEqualsCanonicalizing(['preview', 'thumbnail'], array_column($response->toArray()['alternateUrls'], 'name'));
    }

    public function testDeletedSelectedRenditionsNeverWidenTheShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $file = $this->createStorageFile($this->workspace, 'shares/foo.jpg');
        $definitions = [];
        foreach (['preview', 'thumbnail'] as $name) {
            $definitions[$name] = $this->createRenditionDefinition($this->workspace, $name, true);
            $this->createRendition($this->asset, $definitions[$name], $file);
        }

        $data = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'renditionDefinitions' => ['/rendition-definitions/'.$definitions['thumbnail']->getId()],
            ],
        ]))->toArray();
        $this->assertResponseStatusCodeSame(201);

        // What the ON DELETE CASCADE of a deleted rendition definition leaves
        $em = self::getEntityManager();
        $em->getConnection()->executeStatement('DELETE FROM share_rendition_definition WHERE share_id = ?', [$data['id']]);
        $em->clear();

        $public = $client->request('GET', sprintf('/shares/%s/public?token=%s', $data['id'], $data['token']))->toArray();
        $this->assertSame([], $public['alternateUrls'], 'The link delivers nothing rather than every rendition');
        $client->request('GET', sprintf('/s/%s/a/%s/r/%s?token=%s', $data['id'], $this->asset->getId(), $definitions['preview']->getId(), $data['token']));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testSelectedRenditionsMustBeShareable(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $restricted = $this->createRenditionDefinition($this->workspace, 'original', false);

        $response = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'renditionDefinitions' => ['/rendition-definitions/'.$restricted->getId()],
            ],
        ]));
        // Even for the owner of the workspace: only the share permission on the policy counts
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('You are not allowed to share rendition', $response->getContent(false));

        $otherWorkspace = $this->createNamedWorkspace(self::USER, 'share-ws2');
        $foreign = $this->createRenditionDefinition($otherWorkspace, 'preview', true);

        $response = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'renditionDefinitions' => ['/rendition-definitions/'.$foreign->getId()],
            ],
        ]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('workspace', $response->getContent(false));
        $this->assertSame(0, self::getEntityManager()->getRepository(Share::class)->count([]));
    }

    public function testSelectedPrivateRenditionsRequireTheSharePermissionOnTheirPolicy(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $public = $this->createRenditionDefinition($this->workspace, 'preview', true);
        $private = $this->createRenditionDefinition($this->workspace, 'original', false);
        $json = [
            'assets' => [self::assetIri($this->asset)],
            'renditionDefinitions' => [
                '/rendition-definitions/'.$public->getId(),
                '/rendition-definitions/'.$private->getId(),
            ],
        ];

        $client->request('POST', '/shares', self::auth(self::USER, ['json' => $json]));
        $this->assertResponseStatusCodeSame(403);

        $this->grantUserOnObject(self::USER, $private->getPolicy(), PermissionInterface::VIEW | PermissionInterface::CHILD_SHARE);
        $data = $client->request('POST', '/shares', self::auth(self::USER, ['json' => $json]))->toArray();
        $this->assertResponseStatusCodeSame(201);

        $share = self::getEntityManager()->find(Share::class, $data['id']);
        $this->assertSame([$private->getId()], array_map(
            fn (RenditionDefinition $definition): string => $definition->getId(),
            $share->getGrantedRenditionDefinitions()->getValues(),
        ), 'Only the private definition is granted');

        // Unselecting it revokes it
        $client->request('PATCH', '/shares/'.$data['id'], self::patchOptions(self::USER, [
            'json' => ['renditionDefinitions' => ['/rendition-definitions/'.$public->getId()]],
        ]));
        $this->assertResponseIsSuccessful();
        $em = self::getEntityManager();
        $em->clear();
        $this->assertCount(0, $em->find(Share::class, $data['id'])->getGrantedRenditionDefinitions());
    }

    public function testShareStaysEditableOnceASelectedPolicyTurnsPrivate(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $definition = $this->createRenditionDefinition($this->workspace, 'preview', true);

        $data = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'renditionDefinitions' => ['/rendition-definitions/'.$definition->getId()],
            ],
        ]))->toArray();
        $this->assertResponseStatusCodeSame(201);

        $em = self::getEntityManager();
        $em->find(RenditionDefinition::class, $definition->getId())->getPolicy()->setPublic(false);
        $em->flush();

        $client->request('PATCH', '/shares/'.$data['id'], self::patchOptions(self::USER, [
            'json' => ['name' => 'renamed'],
        ]));
        $this->assertResponseIsSuccessful();
    }

    public function testTokensAreUniquePerShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $tokens = [];
        for ($i = 0; $i < 2; ++$i) {
            $tokens[] = $client->request('POST', '/shares', self::auth(self::USER, [
                'json' => ['assets' => [self::assetIri($this->asset)]],
            ]))->toArray()['token'];
        }

        $this->assertNotSame($tokens[0], $tokens[1]);
    }

    public function testReaderWithoutSharePermissionCannotShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        // OTHER can see the asset...
        $client->request('GET', '/assets/'.$this->asset->getId(), self::auth(self::OTHER));
        $this->assertResponseIsSuccessful();

        // ...but has no SHARE permission on it
        $client->request('POST', '/shares', self::auth(self::OTHER, [
            'json' => ['assets' => [self::assetIri($this->asset)]],
        ]));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testCannotShareAnInvisibleAsset(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $secret = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);

        $client->request('POST', '/shares', self::auth(self::OTHER, [
            'json' => ['assets' => [self::assetIri($secret)]],
        ]));
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, self::getEntityManager()->getRepository(Share::class)->count([]));
    }

    public function testShareAclGrantsSharing(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->grantUserOnObject(self::OTHER, $this->asset, PermissionInterface::VIEW | PermissionInterface::SHARE);

        $client->request('POST', '/shares', self::auth(self::OTHER, [
            'json' => ['assets' => [self::assetIri($this->asset)]],
        ]));
        $this->assertResponseStatusCodeSame(201);
    }

    public function testAssetOwnerMayShareItsAsset(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        // Owned by OTHER in USER's workspace: ownership grants every ACL bit
        $own = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OTHER,
        ]);

        $client->request('POST', '/shares', self::auth(self::OTHER, [
            'json' => ['assets' => [self::assetIri($own)]],
        ]));
        $this->assertResponseStatusCodeSame(201);
    }

    public function testOneForbiddenAssetDeniesTheWholeShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $own = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OTHER,
        ]);

        $client->request('POST', '/shares', self::auth(self::OTHER, [
            'json' => ['assets' => [self::assetIri($own), self::assetIri($this->asset)]],
        ]));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testCannotShareAssetsOfDifferentWorkspaces(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $otherWorkspace = $this->createNamedWorkspace(self::USER, 'share-ws2');
        $foreign = $this->createAsset([
            'workspace' => $otherWorkspace,
            'ownerId' => self::USER,
        ]);

        $response = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => ['assets' => [self::assetIri($this->asset), self::assetIri($foreign)]],
        ]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('same workspace', $response->getContent(false));
    }

    public function testGetShareRights(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $share = $this->createShare(self::USER, [$this->asset], ['name' => 'mine']);
        $uri = '/shares/'.$share->getId();

        $response = $client->request('GET', $uri, self::auth(self::USER));
        $this->assertResponseIsSuccessful();
        $this->assertSame('mine', $response->toArray()['name']);
        $this->assertSame($share->getToken(), $response->toArray()['token']);

        // A reader of the asset who cannot share it does not see the share
        $client->request('GET', $uri, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', $uri);
        $this->assertResponseStatusCodeSame(401);

        $client->request('GET', '/shares/'.$share->getId().'?token=wrong');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testValidTokenGrantsReadWithoutBearer(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $share = $this->createShare(self::USER, [$this->asset]);

        $client->request('GET', '/shares/'.$share->getId().'?token='.$share->getToken());
        $this->assertResponseIsSuccessful();

        // ...but never write access
        $client->request('PATCH', '/shares/'.$share->getId().'?token='.$share->getToken(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['name' => 'hijacked'],
        ]);
        $this->assertResponseStatusCodeSame(401);
        $client->request('DELETE', '/shares/'.$share->getId().'?token='.$share->getToken());
        $this->assertResponseStatusCodeSame(401);
    }

    /**
     * The source of an asset is the rendition used as source: delivered by a share link as any
     * shared rendition, never part of the share management view.
     */
    public function testShareDeliversTheSourceAsItsRendition(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $file = $this->createUrlFile($this->workspace, 'https://example.org/original.jpg');
        $this->asset->setSource($file);
        $sourceDefinition = self::getEntityManager()->getRepository(RenditionDefinition::class)->findOneBy([
            'workspace' => $this->workspace,
            'key' => 'source',
        ]);
        $this->createRendition($this->asset, $sourceDefinition, $file);
        $share = $this->createShare(self::USER, [$this->asset]);

        $response = $client->request('GET', '/shares/'.$share->getId().'/public?token='.$share->getToken());
        $this->assertResponseIsSuccessful();
        $source = $response->toArray()['assets'][0]['source'];
        $this->assertSame($file->getId(), $source['file']['id']);
        $this->assertSame('image/jpeg', $source['file']['type']);

        foreach ([
            ['/shares/'.$share->getId().'?token='.$share->getToken(), []],
            ['/shares/'.$share->getId(), self::auth(self::USER)],
        ] as [$url, $options]) {
            $response = $client->request('GET', $url, $options);
            $this->assertResponseIsSuccessful();
            $this->assertArrayNotHasKey('source', $response->toArray()['assets'][0]);
        }
    }

    public function testGetUnknownShare(): void
    {
        $client = static::createClient();

        $client->request('GET', '/shares/1a2b3c4d-0000-4000-8000-000000000000', self::auth(self::USER));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testOwnerUpdatesShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $share = $this->createShare(self::USER, [$this->asset]);
        $token = $share->getToken();

        $response = $client->request('PATCH', '/shares/'.$share->getId(), self::patchOptions(self::USER, [
            'json' => [
                'name' => 'Renamed',
                'enabled' => false,
                'expiresAt' => '2099-12-31T00:00:00+00:00',
            ],
        ]));
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertSame('Renamed', $data['name']);
        $this->assertFalse($data['enabled']);
        $this->assertStringStartsWith('2099-12-31', $data['expiresAt']);
        $this->assertSame($token, $data['token'], 'Updating a share keeps its token');
        $this->assertCount(1, $data['assets']);

        // Disabled: the public link no longer works
        $client->request('GET', sprintf('/shares/%s/public?token=%s', $share->getId(), $token));
        $this->assertResponseStatusCodeSame(401);
    }

    public function testStrangerCannotUpdateOrDeleteShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $share = $this->createShare(self::USER, [$this->asset], ['name' => 'original']);

        $client->request('PATCH', '/shares/'.$share->getId(), self::patchOptions(self::OTHER, [
            'json' => ['name' => 'hijacked'],
        ]));
        $this->assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/shares/'.$share->getId(), self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        self::getEntityManager()->clear();
        $reloaded = self::getEntityManager()->find(Share::class, $share->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame('original', $reloaded->getName());
    }

    public function testSharerOfAllAssetsManagesSharesOfOthers(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $own = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OTHER,
        ]);
        // Created by OTHER, but USER owns the workspace: USER can share the asset
        $share = $this->createShare(self::OTHER, [$own]);

        $client->request('GET', '/shares/'.$share->getId(), self::auth(self::USER));
        $this->assertResponseIsSuccessful();

        $client->request('PATCH', '/shares/'.$share->getId(), self::patchOptions(self::USER, [
            'json' => ['name' => 'moderated'],
        ]));
        $this->assertResponseIsSuccessful();

        $client->request('DELETE', '/shares/'.$share->getId(), self::auth(self::USER));
        $this->assertResponseStatusCodeSame(204);
    }

    public function testOwnerCannotAddAnUnshareableAssetOnUpdate(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $own = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::OTHER,
        ]);
        // SECRET asset of USER: OTHER can neither read nor share it
        $secret = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);
        $share = $this->createShare(self::OTHER, [$own]);

        $client->request('PATCH', '/shares/'.$share->getId(), self::patchOptions(self::OTHER, [
            'json' => ['assets' => [self::assetIri($own), self::assetIri($secret)]],
        ]));
        $this->assertResponseStatusCodeSame(403);

        self::getEntityManager()->clear();
        $this->assertCount(1, self::getEntityManager()->find(Share::class, $share->getId())->getAssets());

        // Adding an asset he may share is allowed
        $ownToo = $this->createAsset([
            'workspace' => self::managed($this->workspace),
            'ownerId' => self::OTHER,
        ]);
        $response = $client->request('PATCH', '/shares/'.$share->getId(), self::patchOptions(self::OTHER, [
            'json' => ['assets' => [self::assetIri($own), self::assetIri($ownToo)]],
        ]));
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $response->toArray()['assets']);
    }

    public function testOwnerAndTokenAreNotWritable(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $forgedToken = str_repeat('a', 64);

        $data = $client->request('POST', '/shares', self::auth(self::USER, [
            'json' => [
                'assets' => [self::assetIri($this->asset)],
                'ownerId' => self::OTHER,
                'token' => $forgedToken,
            ],
        ]))->toArray();
        $this->assertResponseStatusCodeSame(201);
        $this->assertNotSame($forgedToken, $data['token'], 'The token is generated by the server');

        $share = self::getEntityManager()->find(Share::class, $data['id']);
        $this->assertSame(self::USER, $share->getOwnerId(), 'The share belongs to its creator');
        $token = $share->getToken();

        $client->request('PATCH', '/shares/'.$share->getId(), self::patchOptions(self::USER, [
            'json' => [
                'ownerId' => self::OTHER,
                'token' => $forgedToken,
            ],
        ]));
        $this->assertResponseIsSuccessful();

        self::getEntityManager()->clear();
        $reloaded = self::getEntityManager()->find(Share::class, $share->getId());
        $this->assertSame(self::USER, $reloaded->getOwnerId(), 'The owner cannot be transferred');
        $this->assertSame($token, $reloaded->getToken(), 'The token cannot be forged');
    }

    public function testDeleteShare(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $share = $this->createShare(self::USER, [$this->asset]);
        $id = $share->getId();

        $client->request('DELETE', '/shares/'.$id, self::auth(self::USER));
        $this->assertResponseStatusCodeSame(204);

        $client->request('GET', '/shares/'.$id, self::auth(self::USER));
        $this->assertResponseStatusCodeSame(404);

        // The shared asset itself is untouched
        $this->assertNotNull(self::getEntityManager()->find(Asset::class, $this->asset->getId()));
    }

    public function testListRequiresAnAssetFilter(): void
    {
        $client = static::createClient();

        $client->request('GET', '/shares', self::auth(self::USER));
        $this->assertResponseStatusCodeSame(400);
    }

    public function testListOfUnknownAsset(): void
    {
        $client = static::createClient();

        $client->request('GET', '/shares?assetId=1a2b3c4d-0000-4000-8000-000000000000', self::auth(self::USER));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testListOfUnreadableAsset(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $secret = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);
        $this->createShare(self::USER, [$secret]);

        $client->request('GET', '/shares?assetId='.$secret->getId(), self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', '/shares?assetId='.$secret->getId());
        $this->assertResponseStatusCodeSame(403);
    }

    public function testListSharesOfAsset(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $unrelated = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);
        $first = $this->createShare(self::USER, [$this->asset], ['name' => 'first']);
        $second = $this->createShare(self::USER, [$this->asset, $unrelated], ['name' => 'second']);
        $this->createShare(self::USER, [$unrelated], ['name' => 'unrelated']);

        $response = $client->request('GET', '/shares?assetId='.$this->asset->getId(), self::auth(self::USER));
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        $this->assertSame(2, $data['totalItems']);
        $names = array_column($data['member'], 'name');
        sort($names);
        $this->assertSame(['first', 'second'], $names);
        $ids = array_column($data['member'], 'id');
        $this->assertContains($first->getId(), $ids);
        $this->assertContains($second->getId(), $ids);
    }

    public function testListDoesNotLeakSharesTheUserCannotRead(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $secret = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);
        // OTHER reads $this->asset (public in workspace) but neither $secret nor this share
        $share = $this->createShare(self::USER, [$this->asset, $secret]);

        $client->request('GET', '/shares/'.$share->getId(), self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        $response = $client->request('GET', '/shares?assetId='.$this->asset->getId(), self::auth(self::OTHER));
        $this->assertResponseIsSuccessful();
        $tokens = array_column($response->toArray()['member'], 'token');
        $this->assertSame([], $tokens);
    }
}
