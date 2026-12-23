<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Attribute;

use Alchemy\AclBundle\Security\PermissionInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Consumer\Handler\Attribute\AttributeDefinitionReindexAssets;
use App\Consumer\Handler\Attribute\AttributeMigrateToEntityList;
use App\Consumer\Handler\RunOperationTask;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Model\AssetTypeEnum;
use App\OperationTask\Task\CopyAttributeValuesTask;
use App\OperationTask\Task\RevalidateAttributeValuesTask;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Envelope;

/**
 * /attribute-definitions: the attribute schema of a workspace.
 *
 * Reading the full definition and writing it require the EDIT permission on the
 * workspace; the list is filtered by workspace membership and policy visibility.
 */
final class AttributeDefinitionTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private Workspace $workspace;

    /**
     * USER owns (hence edits) the workspace, OTHER is a mere member.
     */
    private function setUpScene(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::USER]);
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function definitionPayload(array $data = []): array
    {
        return array_merge([
            'workspace' => '/workspaces/'.$this->workspace->getId(),
            'policy' => '/attribute-policies/'.$this->getOrCreateDefaultAttributePolicy()->getId(),
            'name' => 'Title',
            'type' => TextAttributeType::NAME,
        ], $data);
    }

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private function listNames(?string $userId, array $query = [], array $headers = []): array
    {
        $response = $this->api('GET', '/attribute-definitions', $userId, options: [
            'query' => $query,
            'headers' => $headers,
        ]);
        $this->assertResponseStatusCodeSame(200);

        // Every workspace comes with a "Name" definition (see WorkspaceCreator), ignored here
        return array_values(array_filter(
            array_column($response->toArray()['member'], 'name'),
            fn (string $name): bool => 'Name' !== $name,
        ));
    }

    private function persistDefinition(AttributeDefinition $definition): void
    {
        // AttributeDefinition is tracked with DEFERRED_EXPLICIT: persist() is required
        $em = self::getEntityManager();
        $em->persist($definition);
        $em->flush();
    }

    public function testListIsFilteredByWorkspaceMembershipAndPolicyVisibility(): void
    {
        $this->setUpScene();
        $this->createAttributeDefinition(['name' => 'Title']);
        $secretPolicy = $this->createAttributePolicy(['name' => 'Secret', 'public' => false]);
        $this->createAttributeDefinition(['name' => 'Secret', 'policy' => $secretPolicy]);

        $foreignWorkspace = $this->createOtherWorkspace();
        $this->createAttributeDefinition([
            'name' => 'Foreign',
            'workspace' => $foreignWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Foreign', 'workspace' => $foreignWorkspace]),
        ]);

        // Members only list the definitions of public policies; a policy has no owner (getAclOwnerId() is empty)
        // so even the workspace owner needs a VIEW ACE on a non-public policy
        $this->assertEqualsCanonicalizing(['Title'], $this->listNames(self::OTHER));
        $this->assertEqualsCanonicalizing(['Title'], $this->listNames(self::USER));
        $this->assertEqualsCanonicalizing(['Title', 'Secret', 'Foreign'], $this->listNames(self::ADMIN));

        $this->grantUserOnObject(self::OTHER, $secretPolicy, PermissionInterface::VIEW);
        $this->assertEqualsCanonicalizing(['Title', 'Secret'], $this->listNames(self::OTHER));
    }

    public function testAnonymousListsOnlyPublicWorkspacesAndPolicies(): void
    {
        $this->setUpScene();
        $this->createAttributeDefinition(['name' => 'Private workspace']);

        $publicWorkspace = $this->createOtherWorkspace(['public' => true]);
        $this->createAttributeDefinition([
            'name' => 'Public workspace',
            'workspace' => $publicWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Open', 'workspace' => $publicWorkspace]),
        ]);
        $this->createAttributeDefinition([
            'name' => 'Public workspace, secret policy',
            'workspace' => $publicWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Secret', 'workspace' => $publicWorkspace, 'public' => false]),
        ]);

        $this->assertSame(['Public workspace'], $this->listNames(null));
    }

    public function testAWorkspaceOwnerAceAllowsItsDefinitionsInTheSearch(): void
    {
        $workspace = $this->createWorkspace(['slug' => 'owner-ace', 'no_acl' => true]);
        $definition = $this->createAttributeDefinition([
            'name' => 'Title',
            'workspace' => $workspace,
            'policy' => $this->createAttributePolicy(['name' => 'Default', 'workspace' => $workspace]),
        ]);
        // OWNER without the VIEW bit: WorkspaceVoter grants READ
        $this->grantUserOnObject(self::USER, $workspace, PermissionInterface::OWNER);

        $allowed = [];
        foreach (self::getService(AttributeDefinitionRepository::class)->getAttributesWithPermission(self::USER, []) as $row) {
            if ((string) $row['id'] === $definition->getId()) {
                $allowed[] = $row['allowed'];
            }
        }
        $this->assertContains(true, $allowed);
    }

    public function testListFilters(): void
    {
        $this->setUpScene();
        $otherWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);
        $this->createAttributeDefinition(['name' => 'Title']);
        $this->createAttributeDefinition(['name' => 'Subtitle', 'searchable' => false]);
        $count = $this->createAttributeDefinition(['name' => 'Count', 'type' => NumberAttributeType::NAME]);
        $count->setTarget(AssetTypeEnum::Story);
        $this->persistDefinition($count);
        $both = $this->createAttributeDefinition(['name' => 'Both']);
        $both->setTarget(AssetTypeEnum::Both);
        $this->persistDefinition($both);
        $this->createAttributeDefinition([
            'name' => 'Elsewhere',
            'workspace' => $otherWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Default', 'workspace' => $otherWorkspace]),
        ]);

        $this->assertEqualsCanonicalizing(['Title', 'Subtitle', 'Count', 'Both'], $this->listNames(self::USER, [
            'workspaceId' => $this->workspace->getId(),
        ]));
        $this->assertEqualsCanonicalizing(['Elsewhere'], $this->listNames(self::USER, [
            'workspaceIds' => [$otherWorkspace->getId()],
        ]));
        $this->assertEqualsCanonicalizing(['Count'], $this->listNames(self::USER, [
            'type' => NumberAttributeType::NAME,
        ]));
        $this->assertEqualsCanonicalizing(['Subtitle'], $this->listNames(self::USER, [
            'searchable' => 'false',
        ]));
        $this->assertEqualsCanonicalizing(['Title', 'Subtitle'], $this->listNames(self::USER, [
            'name' => 'title',
        ]));
        // target is a bitmask: "Both" matches assets and stories
        $this->assertEqualsCanonicalizing(['Count', 'Both'], $this->listNames(self::USER, [
            'target' => AssetTypeEnum::Story->value,
        ]));
        $this->assertEqualsCanonicalizing(['Title', 'Subtitle', 'Both', 'Elsewhere'], $this->listNames(self::USER, [
            'target' => AssetTypeEnum::Asset->value,
        ]));
    }

    /**
     * The filters the pickers use to resolve definitions by ID or slug, and to search them.
     */
    public function testListFiltersForPickers(): void
    {
        $this->setUpScene();
        $otherWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);
        $title = $this->createAttributeDefinition(['name' => 'Title']);
        $subtitle = $this->createAttributeDefinition(['name' => 'Subtitle', 'sortable' => true]);
        $list = $this->createEntityList(['name' => 'Colors']);
        $color = $this->createAttributeDefinition(['name' => 'My Color', 'type' => EntityAttributeType::NAME, 'list' => $list]);
        $elsewhere = $this->createAttributeDefinition([
            'name' => 'Title',
            'workspace' => $otherWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Default', 'workspace' => $otherWorkspace]),
        ]);
        $foreignWorkspace = $this->createOtherWorkspace();
        $foreign = $this->createAttributeDefinition([
            'name' => 'Foreign',
            'workspace' => $foreignWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Foreign', 'workspace' => $foreignWorkspace]),
        ]);

        $listIds = function (array $query): array {
            $response = $this->api('GET', '/attribute-definitions', self::USER, options: ['query' => $query]);
            $this->assertResponseStatusCodeSame(200);

            return array_column($response->toArray()['member'], 'id');
        };

        // The IDs of a workspace the user cannot read are left out
        $this->assertEqualsCanonicalizing([$title->getId(), $elsewhere->getId()], $listIds([
            'ids' => [$title->getId(), $elsewhere->getId(), $foreign->getId()],
        ]));
        $this->assertEqualsCanonicalizing([$foreign->getId()], array_column($this->api('GET', '/attribute-definitions', self::ADMIN, options: [
            'query' => ['ids' => [$foreign->getId()]],
        ])->toArray()['member'], 'id'));

        $this->assertEqualsCanonicalizing([$title->getId(), $elsewhere->getId(), $subtitle->getId()], $listIds([
            'slugs' => ['title', 'subtitle'],
        ]));
        $this->assertEqualsCanonicalizing([$subtitle->getId()], $listIds([
            'sortable' => 'true',
            'workspaceId' => $this->workspace->getId(),
        ]));
        $this->assertEqualsCanonicalizing([$color->getId()], $listIds([
            'entityListId' => $list->getId(),
        ]));

        // Contains match on the name or the slug, case-insensitive
        $this->assertEqualsCanonicalizing([$title->getId(), $subtitle->getId()], $listIds([
            'query' => 'TIT',
            'workspaceId' => $this->workspace->getId(),
        ]));
        $this->assertEqualsCanonicalizing([$color->getId()], $listIds([
            'query' => 'mycol',
        ]));
        $this->assertEqualsCanonicalizing([$color->getId()], $listIds([
            'query' => 'my col',
        ]));
        $this->assertSame([], $listIds([
            'query' => 'tit',
            'workspaceId' => $foreignWorkspace->getId(),
        ]));
    }

    /**
     * "query" also matches any translation of the name, whatever its locale, but never the locale itself.
     */
    public function testQueryMatchesTheNameTranslations(): void
    {
        $this->setUpScene();
        $caption = $this->createAttributeDefinition([
            'name' => 'Caption',
            'translations' => ['name' => ['fr' => 'Légende', 'de' => 'Bildunterschrift']],
        ]);
        // Stored as `"name": []` once the empty translation is dropped
        $emptied = $this->createAttributeDefinition([
            'name' => 'Emptied',
            'translations' => ['name' => ['fr' => '']],
        ]);
        $this->assertSame(['name' => []], $emptied->getTranslations());
        $untranslated = $this->createAttributeDefinition(['name' => 'Untranslated']);
        $foreignWorkspace = $this->createOtherWorkspace();
        $this->createAttributeDefinition([
            'name' => 'Foreign caption',
            'workspace' => $foreignWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Foreign', 'workspace' => $foreignWorkspace]),
            'translations' => ['name' => ['fr' => 'Légende étrangère']],
        ]);

        $listIds = function (array $query): array {
            $response = $this->api('GET', '/attribute-definitions', self::USER, options: ['query' => $query]);
            $this->assertResponseStatusCodeSame(200);

            return array_column($response->toArray()['member'], 'id');
        };

        foreach (['légende', 'Légende', 'gende', 'bildunter', 'CAPT'] as $query) {
            $this->assertSame([$caption->getId()], $listIds(['query' => $query]), $query);
        }
        // Locales are not searched, nor a match spanning two translations
        $this->assertSame([], $listIds(['query' => 'fr']));
        $this->assertSame([], $listIds(['query' => 'gendebild']));
        // The name and the slug are still searched
        $this->assertSame([$emptied->getId()], $listIds(['query' => 'emptie']));
        $this->assertSame([$untranslated->getId()], $listIds(['query' => 'untranslated']));
        // "name" stays a match on the name only
        $this->assertSame([], $listIds(['name' => 'légende']));
    }

    public function testListIsOrderedByWorkspaceThenPositionThenName(): void
    {
        $this->setUpScene();
        $this->createAttributeDefinition(['name' => 'Bravo']);
        $this->createAttributeDefinition(['name' => 'Alpha']);
        $charlie = $this->createAttributeDefinition(['name' => 'Charlie']);
        $charlie->setPosition(-1);
        $this->persistDefinition($charlie);

        $this->assertSame(['Charlie', 'Alpha', 'Bravo'], $this->listNames(self::USER, [
            'workspaceId' => $this->workspace->getId(),
        ]));
    }

    public function testReadingADefinitionRequiresTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $iri = '/attribute-definitions/'.$definition->getId();

        $this->api('GET', $iri);
        $this->assertResponseStatusCodeSame(401);

        $this->api('GET', $iri, self::OTHER);
        $this->assertResponseStatusCodeSame(403);

        $this->api('GET', $iri, self::USER);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains([
            '@type' => 'attribute-definition',
            'id' => $definition->getId(),
            'name' => 'Title',
            'slug' => 'title',
            'searchSlug' => 'title_text_s',
            'type' => TextAttributeType::NAME,
            'canEdit' => true,
        ]);

        $this->grantOnWorkspace(self::OTHER, $this->workspace, PermissionInterface::EDIT);
        $this->api('GET', $iri, self::OTHER);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testCreate(): void
    {
        $this->setUpScene();

        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'name' => 'Date de prise',
            'multiple' => true,
            'translatable' => true,
            'searchable' => false,
            'facetEnabled' => true,
            'sortable' => true,
            'allowInvalid' => true,
            'annotationsEnabled' => true,
            'fallback' => ['en' => '{{ file.filename }}'],
            'readFromMetadata' => [' IPTC:Credit ', ''],
            'target' => AssetTypeEnum::Both->value,
            'position' => 3,
        ]));
        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertSame('Date de prise', $data['name']);
        $this->assertSame('datedeprise', $data['slug'], 'the slug is generated from the name');
        $this->assertSame('datedeprise_text_m', $data['searchSlug']);
        $this->assertTrue($data['multiple']);
        $this->assertTrue($data['translatable']);
        $this->assertFalse($data['searchable']);
        $this->assertTrue($data['facetEnabled']);
        $this->assertTrue($data['sortable']);
        $this->assertTrue($data['allowInvalid']);
        $this->assertTrue($data['annotationsEnabled']);
        $this->assertSame(['en' => '{{ file.filename }}'], $data['fallback']);
        $this->assertSame(['IPTC:Credit'], $data['readFromMetadata'], 'the metadata list is trimmed');
        $this->assertSame(AssetTypeEnum::Both->value, $data['target']);
        $this->assertSame(3, $data['position']);
        $this->assertTrue($data['enabled']);
        $this->assertSame('/workspaces/'.$this->workspace->getId(), $data['workspace']['@id'] ?? $data['workspace']);
    }

    public function testCreateRequiresTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();

        $this->api('POST', '/attribute-definitions', null, $this->definitionPayload());
        $this->assertResponseStatusCodeSame(401);

        $this->api('POST', '/attribute-definitions', self::OTHER, $this->definitionPayload());
        $this->assertResponseStatusCodeSame(403);

        $this->grantOnWorkspace(self::OTHER, $this->workspace, PermissionInterface::EDIT);
        $this->api('POST', '/attribute-definitions', self::OTHER, $this->definitionPayload());
        $this->assertResponseStatusCodeSame(201);
    }

    public function testCreateWithoutWorkspaceIsABadRequest(): void
    {
        $this->setUpScene();

        $payload = $this->definitionPayload();
        unset($payload['workspace']);
        $this->api('POST', '/attribute-definitions', self::USER, $payload);
        $this->assertResponseStatusCodeSame(400);
        $this->assertJsonContains(['description' => 'Missing workspace']);
    }

    public function testThePolicyMustBelongToTheSameWorkspace(): void
    {
        $this->setUpScene();
        $otherWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);
        $foreignPolicy = $this->createAttributePolicy(['name' => 'Foreign', 'workspace' => $otherWorkspace]);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'policy' => '/attribute-policies/'.$foreignPolicy->getId(),
        ]));
        $this->assertResponseStatusCodeSame(422);

        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $this->api('PATCH', '/attribute-definitions/'.$definition->getId(), self::USER, [
            'policy' => '/attribute-policies/'.$foreignPolicy->getId(),
        ]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testTheNameIsRequiredAndUniqueInTheWorkspace(): void
    {
        $this->setUpScene();
        $this->createAttributeDefinition(['name' => 'Title']);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload(['name' => '']));
        $this->assertResponseStatusCodeSame(422);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload(['name' => 'Title']));
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'name']]]);

        // The same name is allowed in another workspace
        $otherWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);
        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'workspace' => '/workspaces/'.$otherWorkspace->getId(),
            'policy' => '/attribute-policies/'.$this->createAttributePolicy(['name' => 'P', 'workspace' => $otherWorkspace])->getId(),
        ]));
        $this->assertResponseStatusCodeSame(201);
    }

    public function testNamesWithTheSameSlugGetDistinctSlugs(): void
    {
        $this->setUpScene();

        $first = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload(['name' => 'Catégorie']));
        $this->assertResponseStatusCodeSame(201);
        $second = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload(['name' => 'categorie']));
        $this->assertResponseStatusCodeSame(201);

        $this->assertSame('categorie', $first->toArray()['slug']);
        $this->assertNotSame('categorie', $second->toArray()['slug']);
    }

    public function testAnEntityDefinitionRequiresAnEntityList(): void
    {
        $this->setUpScene();

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'type' => EntityAttributeType::NAME,
        ]));
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'entityList', 'message' => 'Missing entity list']]]);

        $list = $this->createEntityList(['name' => 'Colors']);
        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'type' => EntityAttributeType::NAME,
            'entityList' => '/entity-lists/'.$list->getId(),
        ]));
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('/entity-lists/'.$list->getId(), $response->toArray()['entityList']['@id'] ?? $response->toArray()['entityList']);
    }

    public function testTheEntityListMustBelongToTheWorkspace(): void
    {
        $this->setUpScene();
        $foreignWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);
        $foreignList = $this->createEntityList(['name' => 'Foreign', 'workspace' => $foreignWorkspace]);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'type' => EntityAttributeType::NAME,
            'entityList' => '/entity-lists/'.$foreignList->getId(),
        ]));
        $this->assertResponseStatusCodeSame(422);
    }

    public function testAMultipleDefinitionCannotBeFilledFromOrUsedAsTheName(): void
    {
        $this->setUpScene();

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'multiple' => true,
            'fillFromName' => true,
        ]));
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'fillFromName']]]);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'multiple' => true,
            'namePriority' => 1,
        ]));
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'namePriority']]]);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'multiple' => true,
            'useAsName' => true,
        ]));
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'namePriority']]]);

        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'multiple' => true,
            'fillFromName' => false,
        ]));
        $this->assertResponseStatusCodeSame(201);
        $this->assertTrue($response->toArray()['multiple']);
    }

    public function testUseAsNameIsIndependentFromFillFromName(): void
    {
        $this->setUpScene();

        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'useAsName' => true,
        ]));
        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertTrue($data['useAsName']);
        $this->assertSame(0, $data['namePriority']);
        $this->assertFalse($data['fillFromName']);
        $id = $data['id'];

        $response = $this->api('PATCH', '/attribute-definitions/'.$id, self::USER, [
            'useAsName' => true,
            'namePriority' => 5,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(5, $response->toArray()['namePriority']);

        $response = $this->api('PATCH', '/attribute-definitions/'.$id, self::USER, [
            'useAsName' => true,
            'namePriority' => null,
        ]);
        $this->assertSame(0, $response->toArray()['namePriority']);

        $response = $this->api('PATCH', '/attribute-definitions/'.$id, self::USER, [
            'fillFromName' => true,
            'useAsName' => false,
            'namePriority' => 3,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $data = $response->toArray();
        $this->assertFalse($data['useAsName']);
        $this->assertArrayNotHasKey('namePriority', $data);
        $this->assertTrue($data['fillFromName']);
    }

    public function testADefinitionFilledFromTheNameCannotBecomeMultiple(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $definition->setFillFromName(true);
        $this->persistDefinition($definition);

        $this->api('PATCH', '/attribute-definitions/'.$definition->getId(), self::USER, [
            'multiple' => true,
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'fillFromName']]]);

        self::getEntityManager()->clear();
        $this->assertFalse(self::getEntityManager()->find(AttributeDefinition::class, $definition->getId())->isMultiple());
    }

    public function testAnEntityDefinitionCannotBeTranslatable(): void
    {
        $this->setUpScene();
        $list = $this->createEntityList(['name' => 'Colors']);

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'type' => EntityAttributeType::NAME,
            'entityList' => '/entity-lists/'.$list->getId(),
            'translatable' => true,
        ]));
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'translatable']]]);

        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'type' => EntityAttributeType::NAME,
            'entityList' => '/entity-lists/'.$list->getId(),
        ]));
        $this->assertResponseStatusCodeSame(201);
        $this->assertFalse($response->toArray()['translatable']);
    }

    public function testAnUnknownTypeIsRejected(): void
    {
        $this->setUpScene();

        $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'type' => 'not-a-type',
        ]));
        $this->assertContains(static::getClient()->getResponse()->getStatusCode(), [400, 422]);
    }

    public function testPostingAKnownKeyUpdatesTheExistingDefinition(): void
    {
        $this->setUpScene();

        $first = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'key' => 'title-key',
            'name' => 'Title',
        ]))->toArray();
        $this->assertResponseStatusCodeSame(201);

        $second = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'key' => 'title-key',
            'name' => 'Renamed title',
        ]))->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame('Renamed title', $second['name']);
        $this->assertSame(['Renamed title'], $this->listNames(self::USER));
    }

    public function testTranslatedName(): void
    {
        $this->setUpScene();

        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'name' => 'Title',
            'translations' => [
                'name' => [
                    'fr' => 'Titre',
                    'de' => 'Titel',
                ],
            ],
        ]));
        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertSame(['name' => ['fr' => 'Titre', 'de' => 'Titel']], $data['translations']);
        $iri = $data['@id'];

        $displayName = function (array $headers) use ($iri): string {
            return $this->api('GET', $iri, self::USER, options: ['headers' => $headers])->toArray()['displayName'];
        };

        $this->assertSame('Title', $displayName([]));
        $this->assertSame('Titre', $displayName(['Accept-Language' => 'fr-FR,fr;q=0.9']));
        $this->assertSame('Titel', $displayName(['Accept-Language' => 'de']));
        $this->assertSame('Titel', $displayName(['Accept-Language' => 'fr', 'X-Data-Locale' => 'de']));
        $this->assertSame('Title', $displayName(['Accept-Language' => 'es']));
    }

    public function testUpdate(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $iri = '/attribute-definitions/'.$definition->getId();

        $this->api('PATCH', $iri, self::USER, [
            'name' => 'Main title',
            'searchable' => false,
            'multiple' => true,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains([
            'name' => 'Main title',
            'slug' => 'title',
            'searchable' => false,
            'multiple' => true,
        ]);

        $this->api('PATCH', $iri, self::USER, ['facetEnabled' => true]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains([
            'name' => 'Main title',
            'facetEnabled' => true,
        ]);
    }

    public function testTheAiPromptIsWrittenReadAndCleared(): void
    {
        $this->setUpScene();

        $response = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'aiPrompt' => '  Describe the picture in two or three sentences ',
        ]));
        $this->assertResponseStatusCodeSame(201);
        $id = $response->toArray()['id'];

        $member = array_values(array_filter(
            $this->api('GET', '/attribute-definitions', self::USER, options: [
                'query' => ['workspaceId' => $this->workspace->getId()],
            ])->toArray()['member'],
            fn (array $item): bool => $item['id'] === $id,
        ));
        $this->assertSame('Describe the picture in two or three sentences', $member[0]['aiPrompt'] ?? null);

        // Another field leaves it as it is
        $response = $this->api('PATCH', '/attribute-definitions/'.$id, self::USER, ['searchable' => false]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('Describe the picture in two or three sentences', self::getEntityManager()->find(AttributeDefinition::class, $id)?->getAiPrompt());

        $this->api('PATCH', '/attribute-definitions/'.$id, self::USER, ['aiPrompt' => '']);
        $this->assertResponseStatusCodeSame(200);
        self::getEntityManager()->clear();
        $this->assertNull(self::getEntityManager()->find(AttributeDefinition::class, $id)?->getAiPrompt());

        $this->api('PATCH', '/attribute-definitions/'.$id, self::USER, ['aiPrompt' => str_repeat('a', 4001)]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testTheWorkspaceOfADefinitionCannotBeChanged(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $otherWorkspace = $this->createOtherWorkspace(['ownerId' => self::USER]);

        $this->api('PATCH', '/attribute-definitions/'.$definition->getId(), self::USER, [
            'workspace' => '/workspaces/'.$otherWorkspace->getId(),
        ]);
        $this->assertResponseIsSuccessful();

        self::getEntityManager()->clear();
        $this->assertSame(
            $this->workspace->getId(),
            self::getEntityManager()->find(AttributeDefinition::class, $definition->getId())->getWorkspaceId(),
        );
    }

    public function testAllowInvalidCanBeDisabled(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title', 'allow_invalid' => true]);

        $this->api('PATCH', '/attribute-definitions/'.$definition->getId(), self::USER, [
            'allowInvalid' => false,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains(['allowInvalid' => false]);
    }

    public function testWritesRequireTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $iri = '/attribute-definitions/'.$definition->getId();

        $this->api('PATCH', $iri, self::OTHER, ['name' => 'Hacked']);
        $this->assertResponseStatusCodeSame(403);
        $this->api('PATCH', $iri, self::OTHER, ['name' => 'Hacked']);
        $this->assertResponseStatusCodeSame(403);
        $this->api('DELETE', $iri, self::OTHER);
        $this->assertResponseStatusCodeSame(403);
        $this->api('DELETE', $iri);
        $this->assertResponseStatusCodeSame(401);
    }

    #[DataProvider('getTypeChangeCases')]
    public function testTypeChange(string $from, string $to, int $expectedCode): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Field', 'type' => $from]);

        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->api('PATCH', '/attribute-definitions/'.$definition->getId(), self::USER, [
            'type' => $to,
        ]);
        $this->assertResponseStatusCodeSame($expectedCode);

        self::getEntityManager()->clear();
        $this->assertSame(
            200 === $expectedCode ? $to : $from,
            self::getEntityManager()->find(AttributeDefinition::class, $definition->getId())->getType(),
        );
        $this->assertSame(
            200 === $expectedCode ? [$definition->getId()] : [],
            array_map(fn (AttributeDefinitionReindexAssets $m): string => $m->id, self::sentMessages($queue, AttributeDefinitionReindexAssets::class)),
        );
    }

    public function testATypeChangeReindexesTheAssetsOnlyWhenAsked(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Field', 'type' => TextAttributeType::NAME]);
        $iri = '/attribute-definitions/'.$definition->getId();

        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->api('PATCH', $iri, self::USER, [
            'type' => KeywordAttributeType::NAME,
            'reindexAssets' => false,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(KeywordAttributeType::NAME, $this->api('GET', $iri, self::USER)->toArray()['type']);
        $this->assertSame([], self::sentMessages($queue, AttributeDefinitionReindexAssets::class));

        // Only a type change reindexes the assets
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->api('PATCH', $iri, self::USER, [
            'name' => 'Renamed',
            'type' => KeywordAttributeType::NAME,
            'reindexAssets' => true,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame([], self::sentMessages($queue, AttributeDefinitionReindexAssets::class));

        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->api('PATCH', $iri, self::USER, [
            'type' => TextAttributeType::NAME,
            'reindexAssets' => true,
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(1, self::sentMessages($queue, AttributeDefinitionReindexAssets::class));
    }

    /**
     * @return array<string, array{bool|null, bool}>
     */
    public static function getEntityTypeChangeReindexCases(): array
    {
        return [
            'omitted' => [null, true],
            'asked' => [true, true],
            'declined' => [false, false],
        ];
    }

    #[DataProvider('getEntityTypeChangeReindexCases')]
    public function testAChangeToEntityLeavesTheReindexToTheMigration(?bool $reindexAssets, bool $expectedReindex): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Field', 'type' => TextAttributeType::NAME]);
        $iri = '/attribute-definitions/'.$definition->getId();

        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->api('PATCH', $iri, self::USER, [
            'type' => EntityAttributeType::NAME,
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => 'entityList', 'message' => 'Missing entity list']]]);
        $this->assertSame([], $queue->getSent());

        $list = $this->createEntityList(['name' => 'Colors']);
        $payload = [
            'type' => EntityAttributeType::NAME,
            'entityList' => '/entity-lists/'.$list->getId(),
        ];
        if (null !== $reindexAssets) {
            $payload['reindexAssets'] = $reindexAssets;
        }
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->api('PATCH', $iri, self::USER, $payload);
        $this->assertResponseStatusCodeSame(200);

        $migrations = self::sentMessages($queue, AttributeMigrateToEntityList::class);
        $this->assertCount(1, $migrations);
        $this->assertSame($definition->getId(), $migrations[0]->id);
        $this->assertSame($expectedReindex, $migrations[0]->reindexAssets);
        $this->assertSame([], self::sentMessages($queue, AttributeDefinitionReindexAssets::class));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private static function sentMessages(InterceptedTransports $queue, string $class): array
    {
        return array_values(array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent()),
            static fn (object $message): bool => $message instanceof $class,
        ));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function getTypeChangeCases(): array
    {
        return [
            'text to keyword' => [TextAttributeType::NAME, KeywordAttributeType::NAME, 200],
            'number to text' => [NumberAttributeType::NAME, TextAttributeType::NAME, 200],
            'text to number' => [TextAttributeType::NAME, NumberAttributeType::NAME, 400],
        ];
    }

    public function testDeleteRemovesTheAttributesOfTheDefinition(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $kept = $this->createAttributeDefinition(['name' => 'Kept']);
        $asset = $this->createAsset([
            'attributes' => [
                ['definition' => $definition, 'value' => 'Deleted value'],
                ['definition' => $kept, 'value' => 'Kept value'],
            ],
        ]);
        $assetId = $asset->getId();
        // Forget the in-memory definition, whose attribute collection was initialized empty
        self::getEntityManager()->clear();

        $this->api('DELETE', '/attribute-definitions/'.$definition->getId(), self::USER);
        $this->assertResponseStatusCodeSame(204);

        $em = self::getEntityManager();
        $em->clear();
        $this->assertNull($em->find(AttributeDefinition::class, $definition->getId()));
        $values = array_map(
            fn (Attribute $attribute): string => $attribute->getValue(),
            $em->getRepository(Attribute::class)->findBy(['asset' => $assetId]),
        );
        $this->assertSame(['Kept value'], $values);
    }

    public function testSort(): void
    {
        $this->setUpScene();
        $a = $this->createAttributeDefinition(['name' => 'A']);
        $b = $this->createAttributeDefinition(['name' => 'B']);
        $c = $this->createAttributeDefinition(['name' => 'C']);

        $this->api('POST', '/attribute-definitions/sort', self::USER, [$c->getId(), $a->getId(), $b->getId()]);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['C', 'A', 'B'], $this->listNames(self::USER, [
            'workspaceId' => $this->workspace->getId(),
        ]));
    }

    public function testSortRequiresTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();
        $a = $this->createAttributeDefinition(['name' => 'A']);
        $b = $this->createAttributeDefinition(['name' => 'B']);

        $this->api('POST', '/attribute-definitions/sort', null, [$b->getId(), $a->getId()]);
        $this->assertResponseStatusCodeSame(401);

        $this->api('POST', '/attribute-definitions/sort', self::OTHER, [$b->getId(), $a->getId()]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(['A', 'B'], $this->listNames(self::USER, [
            'workspaceId' => $this->workspace->getId(),
        ]));
    }

    public function testSortOnlyMovesDefinitionsOfTheFirstItemWorkspace(): void
    {
        $this->setUpScene();
        $a = $this->createAttributeDefinition(['name' => 'A']);
        $b = $this->createAttributeDefinition(['name' => 'B']);

        $foreignWorkspace = $this->createOtherWorkspace();
        $foreign = $this->createAttributeDefinition([
            'name' => 'Foreign',
            'workspace' => $foreignWorkspace,
            'policy' => $this->createAttributePolicy(['name' => 'Foreign', 'workspace' => $foreignWorkspace]),
        ]);
        $foreign->setPosition(42);
        $this->persistDefinition($foreign);

        $this->api('POST', '/attribute-definitions/sort', self::USER, [$b->getId(), $foreign->getId(), $a->getId()]);
        $this->assertResponseIsSuccessful();

        $em = self::getEntityManager();
        $em->clear();
        $this->assertSame(0, $em->find(AttributeDefinition::class, $b->getId())->getPosition());
        $this->assertSame(2, $em->find(AttributeDefinition::class, $a->getId())->getPosition());
        $this->assertSame(42, $em->find(AttributeDefinition::class, $foreign->getId())->getPosition(), 'a definition of another workspace is left untouched');
    }

    public function testSortEdgeCases(): void
    {
        $this->setUpScene();

        $this->api('POST', '/attribute-definitions/sort', self::USER, []);
        $this->assertResponseIsSuccessful();

        $this->api('POST', '/attribute-definitions/sort', self::USER, ['9b2a7f5e-0000-4000-8000-000000000000']);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @param array<string, mixed>|null $body null: no body at all
     *
     * @return array<string, mixed>
     */
    private function duplicate(AttributeDefinition|string $definition, ?string $userId, ?array $body = []): array
    {
        $id = $definition instanceof AttributeDefinition ? $definition->getId() : $definition;

        return $this->api('POST', '/attribute-definitions/'.$id.'/duplicate', $userId, $body)->toArray(false);
    }

    public function testDuplicate(): void
    {
        $this->setUpScene();
        $em = self::getEntityManager();
        $list = $this->createEntityList(['name' => 'Colors']);
        $rendition = $em->getRepository(RenditionDefinition::class)->findOneBy(['workspace' => $this->workspace->getId()]);
        $definition = $this->createAttributeDefinition([
            'name' => 'Color',
            'type' => EntityAttributeType::NAME,
            'list' => $list,
            // A multiple definition cannot be filled from the name, set below
            'multiple' => false,
            'searchable' => false,
            'allow_invalid' => true,
            'fallback' => ['en' => '{{ file.filename }}'],
        ]);
        $definition->setKey('color-key');
        $definition->setFileType('image/jpeg');
        $definition->setFacetEnabled(true);
        $definition->setSortable(true);
        $definition->setSuggest(true);
        $definition->setEditable(false);
        $definition->setFillFromName(true);
        $definition->setNamePriority(2);
        $definition->setAiPrompt('Guess the main color');
        $definition->setSearchBoost(5);
        $definition->setInitialValues(['en' => '{{ file.type }}']);
        $definition->setReadFromMetadata(['IPTC:Credit']);
        $definition->setWriteMetadata(['XMP-dc:Subject']);
        $definition->addWriteMetadataRendition($rendition);
        $definition->setLabels(['foo' => 'bar']);
        $definition->setRequired(true);
        $definition->setEditableInGui(false);
        $definition->setTarget(AssetTypeEnum::Both);
        $definition->setPosition(3);
        $definition->setTranslations([
            'name' => ['fr' => 'Couleur'],
            'description' => ['fr' => 'La couleur'],
        ]);
        $definition->appendError(['message' => 'Failure']);
        $this->persistDefinition($definition);
        $this->createAsset([
            'attributes' => [
                ['definition' => $definition, 'value' => $this->createEntity($list, 'Red')],
            ],
        ]);
        $em->clear();

        $data = $this->duplicate($definition, self::USER);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('attribute-definition', $data['@type']);
        $this->assertNotSame($definition->getId(), $data['id']);
        $this->assertSame('Color (copy)', $data['name']);
        $this->assertSame('colorcopy', $data['slug']);
        $this->assertNull($data['key'] ?? null, 'the key is not copied');
        $this->assertSame(['description' => ['fr' => 'La couleur']], $data['translations'], 'the name translations are not copied');
        $this->assertSame('/entity-lists/'.$list->getId(), $data['entityList']['@id'] ?? $data['entityList']);
        $this->assertSame(['/rendition-definitions/'.$rendition->getId()], $data['writeMetadataRenditions']);
        $this->assertSame([], $data['lastErrors'] ?? [], 'the errors are not copied');

        $em->clear();
        /** @var AttributeDefinition $source */
        $source = $em->find(AttributeDefinition::class, $definition->getId());
        /** @var AttributeDefinition $copy */
        $copy = $em->find(AttributeDefinition::class, $data['id']);
        $this->assertSame($source->getWorkspaceId(), $copy->getWorkspaceId());
        $this->assertSame($source->getPolicy()->getId(), $copy->getPolicy()->getId());
        $this->assertNull($copy->getKey());
        $this->assertSame([], $copy->getLastErrors());
        foreach ([
            'getFileType', 'getType', 'isSearchable', 'isFacetEnabled', 'isSortable', 'isTranslatable',
            'isMultiple', 'isAllowInvalid', 'isSuggest', 'isEditable', 'isEnabled', 'isFillFromName',
            'getNamePriority', 'getSearchBoost', 'getInitialValues', 'getReadFromMetadata', 'getWriteMetadata',
            'getFallback', 'getLabels', 'getOptions', 'getTarget', 'getPosition', 'getAiPrompt',
        ] as $getter) {
            $this->assertSame($source->$getter(), $copy->$getter(), $getter);
        }
        $this->assertSame([$rendition->getId()], $copy->getWriteMetadataRenditions()->map(fn (RenditionDefinition $rd): string => $rd->getId())->getValues());

        // The original is unchanged
        $this->assertSame('Color', $source->getName());
        $this->assertSame('color', $source->getSlug());
        $this->assertSame('color-key', $source->getKey());
        $this->assertSame(['name' => ['fr' => 'Couleur'], 'description' => ['fr' => 'La couleur']], $source->getTranslations());
        $this->assertCount(1, $source->getLastErrors());

        // The attribute values are not copied
        $this->assertCount(1, $em->getRepository(Attribute::class)->findBy(['definition' => $source->getId()]));
        $this->assertCount(0, $em->getRepository(Attribute::class)->findBy(['definition' => $copy->getId()]));
    }

    public function testDuplicateNamesTheCopiesAfterTheOriginal(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);

        $first = $this->duplicate($definition, self::USER);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Title (copy)', $first['name']);

        $second = $this->duplicate($first['id'], self::USER);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Title (copy 2)', $second['name'], 'the copy of a copy is named after the original');
        $this->assertSame('titlecopy2', $second['slug']);

        $third = $this->duplicate($definition, self::USER);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Title (copy 3)', $third['name']);

        // The copies are listed right after their original (same position); their relative order
        // depends on the database collation.
        $names = $this->listNames(self::USER, [
            'workspaceId' => $this->workspace->getId(),
        ]);
        $this->assertSame('Title', array_shift($names));
        $this->assertEqualsCanonicalizing(['Title (copy)', 'Title (copy 2)', 'Title (copy 3)'], $names);
    }

    public function testDuplicateSkipsANameWhoseSlugIsTaken(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        // Another name, but the slug the copy would get
        $this->createAttributeDefinition(['name' => 'Title copy', 'slug' => 'titlecopy']);

        $data = $this->duplicate($definition, self::USER);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Title (copy 2)', $data['name']);
        $this->assertSame('titlecopy2', $data['slug']);
    }

    public function testDuplicateRequiresTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);

        $this->duplicate($definition, null);
        $this->assertResponseStatusCodeSame(401);

        $this->duplicate($definition, self::OTHER);
        $this->assertResponseStatusCodeSame(403);

        $this->duplicate('9b2a7f5e-0000-4000-8000-000000000000', self::USER);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame(['Title'], $this->listNames(self::USER));

        $this->grantOnWorkspace(self::OTHER, $this->workspace, PermissionInterface::EDIT);
        $this->duplicate($definition, self::OTHER);
        $this->assertResponseStatusCodeSame(201);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function getBodiesWithoutValuesCopy(): iterable
    {
        yield 'no body' => [null];
        yield 'empty body' => [[]];
        yield 'declined copy' => [['copyValues' => false]];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('getBodiesWithoutValuesCopy')]
    public function testDuplicateDoesNotCopyTheValuesByDefault(?array $body): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'task');

        $data = $this->duplicate($definition, self::USER, $body);
        $this->assertResponseStatusCodeSame(201);
        $this->assertNull($data['valuesCopyTaskId'] ?? null);
        $this->assertSame([], $queue->getSent());
        $this->assertSame(0, $this->countTasks());
    }

    public function testDuplicateWithTheValuesQueuesTheirCopy(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'task');

        $data = $this->duplicate($definition, self::USER, ['copyValues' => true]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Title (copy)', $data['name']);

        $em = self::getEntityManager();
        $em->clear();
        $task = $em->find(OperationTask::class, $data['valuesCopyTaskId']);
        $this->assertInstanceOf(OperationTask::class, $task);
        $this->assertSame(CopyAttributeValuesTask::NAME, $task->getTask());
        $this->assertSame(OperationTask::STATUS_PENDING, $task->getStatus());
        $this->assertSame(self::USER, $task->getOwnerId());
        $this->assertSame([
            'sourceDefinitionId' => $definition->getId(),
            'targetDefinitionId' => $data['id'],
        ], $task->getPayload());
        $this->assertSame(
            [$task->getId()],
            array_map(static fn (RunOperationTask $m): string => $m->id, self::sentMessages($queue, RunOperationTask::class)),
        );

        // Only the response of the duplication tells it
        $this->assertArrayNotHasKey('valuesCopyTaskId', $this->api('GET', '/attribute-definitions/'.$data['id'], self::USER)->toArray());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function getInvalidCopyValues(): iterable
    {
        yield 'string' => ['true'];
        yield 'integer' => [1];
        yield 'array' => [[true]];
        yield 'null' => [null];
    }

    #[DataProvider('getInvalidCopyValues')]
    public function testDuplicateRefusesAnInvalidCopyValues(mixed $copyValues): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);

        $this->duplicate($definition, self::USER, ['copyValues' => $copyValues]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(['Title'], $this->listNames(self::USER));
        $this->assertSame(0, $this->countTasks());
    }

    public function testDuplicateRefusesAMalformedBody(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);

        $this->api('POST', '/attribute-definitions/'.$definition->getId().'/duplicate', self::USER, null, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"copyValues": tru',
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(['Title'], $this->listNames(self::USER));
    }

    public function testDuplicateWithTheValuesRequiresTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);

        $this->duplicate($definition, null, ['copyValues' => true]);
        $this->assertResponseStatusCodeSame(401);

        $this->duplicate($definition, self::OTHER, ['copyValues' => true]);
        $this->assertResponseStatusCodeSame(403);

        $this->duplicate('9b2a7f5e-0000-4000-8000-000000000000', self::USER, ['copyValues' => true]);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame(['Title'], $this->listNames(self::USER));
        $this->assertSame(0, $this->countTasks());
    }

    public function testLimitsAreWrittenReadAndCleared(): void
    {
        $this->setUpScene();

        $data = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'name' => 'Keywords',
            'type' => KeywordAttributeType::NAME,
            'multiple' => true,
            'minLength' => 2,
            'maxLength' => 50,
            'minEntries' => 1,
            'maxEntries' => 10,
        ]))->toArray(false);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame([2, 50, 1, 10], [$data['minLength'], $data['maxLength'], $data['minEntries'], $data['maxEntries']]);
        $this->assertNull($data['minValue'] ?? null);
        $iri = '/attribute-definitions/'.$data['id'];

        // A bound that is not sent is kept, null removes it
        $data = $this->api('PATCH', $iri, self::USER, ['maxLength' => null, 'maxEntries' => 5, 'searchable' => false])->toArray(false);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(2, $data['minLength']);
        $this->assertNull($data['maxLength'] ?? null);
        $this->assertSame(1, $data['minEntries']);
        $this->assertSame(5, $data['maxEntries']);

        $definition = self::getEntityManager()->find(AttributeDefinition::class, $data['id']);
        self::getEntityManager()->refresh($definition);
        $this->assertSame(2, $definition->getMinLength());
        $this->assertNull($definition->getMaxLength());

        $data = $this->api('GET', $iri, self::USER)->toArray();
        $this->assertSame(2, $data['minLength']);
        $this->assertSame(5, $data['maxEntries']);
    }

    public function testValueLimitsOfANumber(): void
    {
        $this->setUpScene();

        $data = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload([
            'name' => 'Rating',
            'type' => NumberAttributeType::NAME,
            'minValue' => 0,
            'maxValue' => 4.5,
        ]))->toArray(false);
        $this->assertResponseStatusCodeSame(201);
        $this->assertEquals(0, $data['minValue']);
        $this->assertEquals(4.5, $data['maxValue']);

        $data = $this->api('PATCH', '/attribute-definitions/'.$data['id'], self::USER, ['minValue' => -1.5, 'maxValue' => null])->toArray(false);
        $this->assertResponseStatusCodeSame(200);
        $this->assertEquals(-1.5, $data['minValue']);
        $this->assertNull($data['maxValue'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidLimits(): iterable
    {
        yield 'minimum length over the maximum' => [['minLength' => 5, 'maxLength' => 4], 'minLength: The minimum must not exceed the maximum.'];
        yield 'negative length' => [['minLength' => -1], 'minLength: This value should be either positive or zero.'];
        yield 'zero maximum length' => [['maxLength' => 0], 'maxLength: This value should be 1 or more.'];
        yield 'value limit on a text' => [['maxValue' => 10], 'maxValue: A "text" attribute has no value limit.'];
        yield 'length limit on a number' => [['type' => NumberAttributeType::NAME, 'maxLength' => 10], 'maxLength: A "number" attribute has no length limit.'];
        yield 'length limit on a code' => [['type' => 'code', 'minLength' => 1], 'minLength: A "code" attribute has no length limit.'];
        yield 'minimum value over the maximum' => [['type' => NumberAttributeType::NAME, 'minValue' => 2, 'maxValue' => 1.5], 'minValue: The minimum must not exceed the maximum.'];
        yield 'entries of a single value' => [['minEntries' => 1], 'minEntries: Only a multiple values attribute can limit its number of values.'];
        yield 'minimum entries over the maximum' => [['multiple' => true, 'minEntries' => 3, 'maxEntries' => 2], 'minEntries: The minimum must not exceed the maximum.'];
        yield 'zero maximum entries' => [['multiple' => true, 'maxEntries' => 0], 'maxEntries: This value should be 1 or more.'];
    }

    /**
     * @param array<string, mixed> $limits
     */
    #[DataProvider('getInvalidLimits')]
    public function testInconsistentLimitsAreRefused(array $limits, string $expected): void
    {
        $this->setUpScene();

        $data = $this->api('POST', '/attribute-definitions', self::USER, $this->definitionPayload($limits))->toArray(false);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString($expected, $data['detail']);
    }

    public function testLimitsAreDroppedWhenTheyNoLongerApply(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Size', 'type' => NumberAttributeType::NAME, 'multiple' => true]);
        $definition->setMinValue(1);
        $definition->setMaxValue(10);
        $definition->setMinEntries(1);
        $definition->setMaxEntries(3);
        $this->persistDefinition($definition);
        $iri = '/attribute-definitions/'.$definition->getId();

        InterceptedTransports::intercept(self::getContainer(), 'p1');
        $data = $this->api('PATCH', $iri, self::USER, ['type' => TextAttributeType::NAME])->toArray(false);
        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($data['minValue'] ?? null);
        $this->assertNull($data['maxValue'] ?? null);
        $this->assertSame([1, 3], [$data['minEntries'], $data['maxEntries']], 'still a multiple attribute');

        $data = $this->api('PATCH', $iri, self::USER, ['multiple' => false])->toArray(false);
        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($data['minEntries'] ?? null);
        $this->assertNull($data['maxEntries'] ?? null);

        // Sent along with the change that makes it meaningless, a bound is refused
        $this->api('PATCH', $iri, self::USER, ['multiple' => false, 'maxEntries' => 2]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testDuplicateCopiesTheLimits(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Keywords', 'multiple' => true]);
        $definition->setMinLength(2);
        $definition->setMaxLength(42);
        $definition->setMaxEntries(5);
        $this->persistDefinition($definition);

        $data = $this->duplicate($definition, self::USER);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame([2, 42, 5], [$data['minLength'], $data['maxLength'], $data['maxEntries']]);
        $this->assertNull($data['minEntries'] ?? null);
    }

    public function testRevalidateValuesQueuesATask(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'task');

        $data = $this->api('POST', '/attribute-definitions/'.$definition->getId().'/revalidate-values', self::USER, [])->toArray(false);
        $this->assertResponseStatusCodeSame(202);
        $this->assertSame($definition->getId(), $data['id']);

        $em = self::getEntityManager();
        $em->clear();
        $task = $em->find(OperationTask::class, $data['valuesRevalidationTaskId']);
        $this->assertInstanceOf(OperationTask::class, $task);
        $this->assertSame(RevalidateAttributeValuesTask::NAME, $task->getTask());
        $this->assertSame(OperationTask::STATUS_PENDING, $task->getStatus());
        $this->assertSame(self::USER, $task->getOwnerId());
        $this->assertSame(['definitionId' => $definition->getId()], $task->getPayload());
        $this->assertSame(
            [$task->getId()],
            array_map(static fn (RunOperationTask $m): string => $m->id, self::sentMessages($queue, RunOperationTask::class)),
        );

        // Only the response of the request tells it
        $this->assertArrayNotHasKey('valuesRevalidationTaskId', $this->api('GET', '/attribute-definitions/'.$definition->getId(), self::USER)->toArray());
    }

    public function testRevalidateValuesRequiresTheWorkspaceEditPermission(): void
    {
        $this->setUpScene();
        $definition = $this->createAttributeDefinition(['name' => 'Title']);
        $uri = '/attribute-definitions/'.$definition->getId().'/revalidate-values';

        $this->api('POST', $uri, null, []);
        $this->assertResponseStatusCodeSame(401);

        $this->api('POST', $uri, self::OTHER, []);
        $this->assertResponseStatusCodeSame(403);

        $this->api('POST', '/attribute-definitions/9b2a7f5e-0000-4000-8000-000000000000/revalidate-values', self::USER, []);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame(0, $this->countTasks());

        $this->grantOnWorkspace(self::OTHER, $this->workspace, PermissionInterface::EDIT);
        $this->api('POST', $uri, self::OTHER, []);
        $this->assertResponseStatusCodeSame(202);
    }

    private function countTasks(): int
    {
        return self::getEntityManager()->getRepository(OperationTask::class)->count([]);
    }
}
