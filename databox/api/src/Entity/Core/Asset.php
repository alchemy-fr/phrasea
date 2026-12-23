<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\ESBundle\Indexer\ESIndexableDependencyInterface;
use Alchemy\ESBundle\Indexer\ESIndexableInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Api\Filter\Group\GroupValue;
use App\Api\Model\Input\AddAssetsToCollectionInput;
use App\Api\Model\Input\AssetAddAsVersionInput;
use App\Api\Model\Input\AssetInput;
use App\Api\Model\Input\AssetPositionInput;
use App\Api\Model\Input\AssetsDeleteInput;
use App\Api\Model\Input\AssetsRestoreInput;
use App\Api\Model\Input\Attribute\AssetAttributeBatchUpdateInput;
use App\Api\Model\Input\CopyAssetInput;
use App\Api\Model\Input\FollowInput;
use App\Api\Model\Input\MoveAssetInput;
use App\Api\Model\Input\MultipleAssetInput;
use App\Api\Model\Input\PrepareDeleteAssetsInput;
use App\Api\Model\Input\QuarantineBatchInput;
use App\Api\Model\Input\QuarantineBatchPrepareInput;
use App\Api\Model\Input\ResolveEntitiesInput;
use App\Api\Model\Input\StoryCoverInput;
use App\Api\Model\Output\AssetDuplicateOutput;
use App\Api\Model\Output\AssetOutput;
use App\Api\Model\Output\Audit\AssetAuditOutput;
use App\Api\Model\Output\Audit\AssetUserAccessOutput;
use App\Api\Model\Output\ESDocumentStateOutput;
use App\Api\Model\Output\MultipleAssetOutput;
use App\Api\Model\Output\PrepareDeleteAssetsOutput;
use App\Api\Model\Output\QuarantineBatchOutput;
use App\Api\Model\Output\QuarantineBatchPrepareOutput;
use App\Api\Model\Output\ResolveEntitiesOutput;
use App\Api\Model\Output\StoryThumbnailsOutput;
use App\Api\Processor\AcceptDetectedTypeProcessor;
use App\Api\Processor\AddAsAssetVersionProcessor;
use App\Api\Processor\AddAssetsToCollectionProcessor;
use App\Api\Processor\AssetAttributeBatchUpdateProcessor;
use App\Api\Processor\AssetsDeleteProcessor;
use App\Api\Processor\AssetsRestoreProcessor;
use App\Api\Processor\BypassQuarantineProcessor;
use App\Api\Processor\CopyAssetProcessor;
use App\Api\Processor\CreateAssetProcessor;
use App\Api\Processor\DeleteAssetProcessor;
use App\Api\Processor\DeleteAssetsByKeysProcessor;
use App\Api\Processor\FollowProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\ItemElasticsearchDocumentSyncProcessor;
use App\Api\Processor\MoveAssetProcessor;
use App\Api\Processor\MultipleAssetCreateProcessor;
use App\Api\Processor\PrepareDeleteAssetProcessor;
use App\Api\Processor\QuarantineBatchPrepareProcessor;
use App\Api\Processor\QuarantineBatchProcessor;
use App\Api\Processor\RemoveAssetFromCollectionProcessor;
use App\Api\Processor\RerunQuarantineAnalysisProcessor;
use App\Api\Processor\ResolveEntitiesProcessor;
use App\Api\Processor\SetAssetPositionProcessor;
use App\Api\Processor\SetStoryCoverProcessor;
use App\Api\Processor\TriggerAssetWorkflowProcessor;
use App\Api\Processor\UnfollowProcessor;
use App\Api\Provider\AssetAuditProvider;
use App\Api\Provider\AssetCollectionProvider;
use App\Api\Provider\AssetDuplicatesProvider;
use App\Api\Provider\AssetFacetValuesProvider;
use App\Api\Provider\AssetGeoClusterProvider;
use App\Api\Provider\AssetMetricsProvider;
use App\Api\Provider\AssetUserAccessProvider;
use App\Api\Provider\ItemElasticsearchDocumentProvider;
use App\Api\Provider\PopularTermsCollectionProvider;
use App\Api\Provider\SearchSuggestionCollectionProvider;
use App\Api\Provider\SimilarAssetCollectionProvider;
use App\Api\Provider\StoryThumbnailsProvider;
use App\Audit\AuditableInterface;
use App\Audit\AuditIgnore;
use App\Entity\FollowableInterface;
use App\Entity\Traits\DeletedAtTrait;
use App\Entity\Traits\ExtraMetadataTrait;
use App\Entity\Traits\LocaleTrait;
use App\Entity\Traits\NotificationSettingsTrait;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\Traits\WorkspacePrivacyTrait;
use App\Entity\Traits\WorkspaceTrait;
use App\Entity\TranslatableInterface;
use App\Entity\WithOwnerIdInterface;
use App\Model\MediaClip;
use App\Repository\Core\AssetRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Attribute\AssetNameFiller;
use App\Service\Asset\Attribute\Index\AttributeIndex;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use FOS\ElasticaBundle\Transformer\HighlightableModelInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'asset',
    operations: [
        new GetCollection(
            uriTemplate: '/assets/suggest',
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            name: 'suggestions',
            provider: SearchSuggestionCollectionProvider::class,
            parameters: [
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Text to complete',
                    castToArray: false,
                ),
                'definition' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Attribute definition ID(s), comma-separated: suggest the values of these attributes only',
                    castToArray: false,
                ),
                'workspaces' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Workspaces ID',
                ),
            ],
        ),
        new GetCollection(
            uriTemplate: '/assets/popular-terms',
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            description: 'The most frequent attribute values (of the definitions with suggestions enabled) among the assets the user can see',
            name: 'popular_terms',
            provider: PopularTermsCollectionProvider::class,
            parameters: [
                'workspaces' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Workspaces ID',
                ),
            ],
        ),
        new GetCollection(
            uriTemplate: '/assets/geo-clusters',
            description: 'Clusters the geolocated assets matching the search on a tile grid',
            name: 'geo_clusters',
            provider: AssetGeoClusterProvider::class,
            parameters: [
                'field' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Geo point attribute key (e.g. "location_geo-point_s")',
                    required: true,
                    castToArray: false,
                ),
                'precision' => new QueryParameter(
                    schema: ['type' => 'integer', 'minimum' => 0, 'maximum' => 29],
                    description: 'Tile zoom level of the clusters',
                    castToArray: false,
                ),
                'bounds' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Area to cluster: "top,left,bottom,right" (latitudes and longitudes)',
                    castToArray: false,
                ),
                'collection' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Collection the assets directly belong to',
                ),
                'conditions' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Use AQL condition to filter assets',
                ),
                'workspaces' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Workspaces ID',
                ),
                'parents' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Parent collections ID (recursive)',
                ),
                'story' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Story asset ID',
                ),
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Search query',
                ),
                'savedSearch' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Saved search ID: its query (unless one is given) and conditions (combined with the given ones) apply',
                    castToArray: false,
                ),
            ],
        ),
        new GetCollection(
            uriTemplate: '/assets/facet-values',
            description: 'Searches a text in the values of a facet, among all those of the assets matching the search',
            name: 'facet_values',
            provider: AssetFacetValuesProvider::class,
            parameters: [
                'facet' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Facet key (e.g. "@collection" or "title_text_s")',
                    required: true,
                    castToArray: false,
                ),
                'search' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Text to find in the labels of the values (1 to 50 characters)',
                    required: true,
                    castToArray: false,
                ),
                'collection' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Collection the assets directly belong to',
                ),
                'conditions' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Use AQL condition to filter assets',
                ),
                'workspaces' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Workspaces ID',
                ),
                'parents' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Parent collections ID (recursive)',
                ),
                'story' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Story asset ID',
                ),
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Search query',
                ),
                'savedSearch' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Saved search ID: its query (unless one is given) and conditions (combined with the given ones) apply',
                    castToArray: false,
                ),
            ],
        ),
        new Get(
            normalizationContext: [
                AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
                'groups' => [
                    self::GROUP_LIST,
                    self::GROUP_READ,
                    Collection::GROUP_ABSOLUTE_NAME,
                ],
            ],
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
        ),
        new Get(
            uriTemplate: '/assets/{id}/story-thumbnails',
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            output: StoryThumbnailsOutput::class,
            name: 'story-thumbnails',
            provider: StoryThumbnailsProvider::class,
        ),
        new GetCollection(
            uriTemplate: '/assets/{id}/similar',
            uriVariables: [
                'id' => new Link(fromClass: Asset::class, identifiers: ['id']),
            ],
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            name: 'similar_assets',
            provider: SimilarAssetCollectionProvider::class,
        ),
        new Get(
            uriTemplate: '/assets/{id}/metrics',
            normalizationContext: [
                'groups' => [],
            ],
            name: 'asset-metrics',
            provider: AssetMetricsProvider::class,
        ),
        new Post(
            uriTemplate: '/assets/entities',
            normalizationContext: [
                'groups' => [
                    ResolveEntitiesOutput::GROUP_READ,
                ],
            ],
            input: ResolveEntitiesInput::class,
            output: ResolveEntitiesOutput::class,
            name: 'resolve_entities',
            processor: ResolveEntitiesProcessor::class
        ),
        new Delete(
            uriTemplate: '/assets/{id}/collections/{collectionId}',
            uriVariables: [
                'collectionId' => new Link(fromClass: Collection::class, identifiers: ['id'], expandedValue: '{collectionId}'),
                'id' => new Link(fromClass: Asset::class, identifiers: ['id']),
            ],
            name: 'remove_from_collection',
            provider: AssetCollectionProvider::class,
            processor: RemoveAssetFromCollectionProcessor::class,
        ),
        new Delete(
            security: 'is_granted("'.AbstractVoter::DELETE.'", object)',
            processor: DeleteAssetProcessor::class,
        ),
        new Patch(
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: InputMapperProcessor::class,
        ),
        new Put(
            uriTemplate: '/assets/{id}/trigger-workflow',
            input: false,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: TriggerAssetWorkflowProcessor::class,
        ),
        new Put(
            uriTemplate: '/assets/{id}/position',
            description: 'Move the asset to a given rank inside a collection or a story',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: AssetPositionInput::class,
            name: 'asset_set_position',
            processor: SetAssetPositionProcessor::class,
        ),
        new Put(
            uriTemplate: '/assets/{id}/story-cover',
            description: 'Make one of the story items the cover of the story',
            input: StoryCoverInput::class,
            name: 'story_cover',
            processor: SetStoryCoverProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/{id}/quarantine-bypass',
            input: false,
            name: 'quarantine_bypass',
            processor: BypassQuarantineProcessor::class,
            throwOnNotFound: true,
        ),
        new Post(
            uriTemplate: '/assets/{id}/quarantine-rerun-analysis',
            description: 'Check and analyze again the source file of a quarantined asset, which stays quarantined until the analysis accepts it',
            input: false,
            name: 'quarantine_rerun_analysis',
            processor: RerunQuarantineAnalysisProcessor::class,
            throwOnNotFound: true,
        ),
        new Post(
            uriTemplate: '/assets/{id}/quarantine-accept-detected-type',
            description: 'Give the source file refused by the content check the MIME type detected from its content (and the extension of this type to its name), then check it again',
            input: false,
            name: 'quarantine_accept_detected_type',
            processor: AcceptDetectedTypeProcessor::class,
            throwOnNotFound: true,
        ),
        new Post(
            uriTemplate: '/assets/{id}/add-as-version',
            input: AssetAddAsVersionInput::class,
            name: 'add_as_version',
            processor: AddAsAssetVersionProcessor::class,
        ),
        new Get(
            uriTemplate: '/assets/{id}/duplicates',
            normalizationContext: [
                'groups' => [self::GROUP_LIST, 'dates'],
            ],
            output: AssetDuplicateOutput::class,
            name: 'duplicates',
            provider: AssetDuplicatesProvider::class,
        ),
        new Get(
            uriTemplate: '/assets/{id}/audit',
            openapi: new OpenApiOperation(
                summary: 'Where the asset is distributed and who may see it',
                description: 'Its share links, baskets, Expose publications and accesses, for the users managing its permissions.',
            ),
            normalizationContext: [
                'groups' => ['_'],
            ],
            output: AssetAuditOutput::class,
            name: 'asset_audit',
            provider: AssetAuditProvider::class,
        ),
        new Get(
            uriTemplate: '/assets/{id}/audit-access',
            openapi: new OpenApiOperation(
                summary: 'What a given user may do on the asset',
                description: 'For the users managing the permissions of the asset.',
            ),
            normalizationContext: [
                'groups' => ['_'],
            ],
            output: AssetUserAccessOutput::class,
            name: 'asset_audit_access',
            provider: AssetUserAccessProvider::class,
            parameters: [
                'userId' => new QueryParameter(
                    schema: ['type' => 'string', 'format' => 'uuid'],
                    description: 'The user to test (mandatory)',
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            uriTemplate: '/assets/{id}/attributes',
            input: AssetAttributeBatchUpdateInput::class,
            processor: AssetAttributeBatchUpdateProcessor::class,
        ),
        new GetCollection(
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            parameters: [
                'collection' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Collection the assets directly belong to (use "parent" to span the sub-tree)',
                ),
                'conditions' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Use AQL condition to filter assets',
                ),
                'include_deleted' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Include deleted assets',
                ),
                'ids' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Assets ID',
                ),
                'workspaces' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Workspaces ID',
                ),
                'parents' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Parent collections ID. Recursive: also matches assets belonging to any descendant collection',
                ),
                'parent' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Parent collection ID. Recursive: also matches assets belonging to any descendant collection',
                ),
                'directCollections' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Collections ID. Matches assets directly belonging to at least one of these collections, excluding their descendant collections. Equivalent to the "@directCollection IN (...)" AQL condition',
                ),
                'story' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Story asset ID',
                ),
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Search query',
                ),
                'savedSearch' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Saved search ID: its query (unless one is given), conditions (combined with the given ones) and order (unless one is given) apply',
                    castToArray: false,
                ),
                'order' => new QueryParameter(
                    schema: ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['asc', 'desc', 'ASC', 'DESC']]],
                    description: 'Sort: `order[<attribute slug or @built-in>]=asc|desc`',
                    openApi: new OpenApiParameter(name: 'order', in: 'query', style: 'deepObject', explode: true, schema: ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['asc', 'desc']]]),
                ),
                'group' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Attribute slug or @built-in to group the sorted results by',
                ),
                'context' => new QueryParameter(
                    schema: ['type' => 'object', 'properties' => ['position' => ['type' => 'string']]],
                    description: 'Search context: `context[position]=<collection or story ID>` for the @position sort',
                    openApi: new OpenApiParameter(name: 'context', in: 'query', style: 'deepObject', explode: true, schema: ['type' => 'object', 'properties' => ['position' => ['type' => 'string']]]),
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Page size (max 50, 500 with "ids")',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
                'facets' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Whether to compute the facets, returned in "facets". They cost a second, heavier Elasticsearch request: ask for them only when they are displayed, on the first page of a search, and pass false otherwise. Deprecated: without this parameter the facets are computed, from 6.0 they will not be',
                    castToArray: false,
                    castToNativeType: true,
                ),
                AssetCollectionProvider::PROFILE_PARAMETER => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Debug: Elasticsearch profiles the query, returned in "debug:es" (technical users only)',
                    castToArray: false,
                    castToNativeType: true,
                ),
            ]
        ),
        new Post(
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            processor: CreateAssetProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/multiple',
            normalizationContext: [
                'groups' => [
                    self::GROUP_LIST,
                    Collection::GROUP_ABSOLUTE_NAME,
                ],
            ],
            input: MultipleAssetInput::class,
            output: MultipleAssetOutput::class,
            validate: false,
            name: 'post_multiple',
            processor: MultipleAssetCreateProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/prepare-delete',
            normalizationContext: [
                'groups' => [
                    self::GROUP_LIST,
                    Collection::GROUP_ABSOLUTE_NAME,
                ],
            ],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: PrepareDeleteAssetsInput::class,
            output: PrepareDeleteAssetsOutput::class,
            name: 'prepare_delete',
            processor: PrepareDeleteAssetProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/quarantine/prepare-batch',
            description: 'Tell which batch action each quarantined asset is eligible to',
            normalizationContext: [
                'groups' => [self::GROUP_LIST, 'dates'],
            ],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: QuarantineBatchPrepareInput::class,
            output: QuarantineBatchPrepareOutput::class,
            name: 'quarantine_prepare_batch',
            processor: QuarantineBatchPrepareProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/quarantine/batch',
            description: 'Resolve a batch of quarantined assets with the same action, asset by asset',
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: QuarantineBatchInput::class,
            output: QuarantineBatchOutput::class,
            name: 'quarantine_batch',
            processor: QuarantineBatchProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/move',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: MoveAssetInput::class,
            name: 'post_move',
            processor: MoveAssetProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/copy',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: CopyAssetInput::class,
            name: 'post_copy',
            processor: CopyAssetProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/add-to-collection',
            description: 'Add multiple assets to a collection or a story. Assets already in the destination are ignored.',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: AddAssetsToCollectionInput::class,
            name: 'asset_add_to_collection',
            processor: AddAssetsToCollectionProcessor::class,
        ),
        new Delete(
            uriTemplate: '/assets-by-keys',
            processor: DeleteAssetsByKeysProcessor::class,
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            name: 'asset_delete_by_key',
        ),
        new Post(
            uriTemplate: '/assets/delete-multiple',
            description: 'Delete multiple assets by IDs',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: AssetsDeleteInput::class,
            name: 'asset_delete_multiple',
            processor: AssetsDeleteProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/restore-multiple',
            description: 'Restore multiple assets by IDs',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: AssetsRestoreInput::class,
            name: 'asset_restore_multiple',
            processor: AssetsRestoreProcessor::class,
        ),
        new Get(
            uriTemplate: '/assets/{id}/es-document',
            output: ESDocumentStateOutput::class,
            name: 'asset_es_document',
            provider: ItemElasticsearchDocumentProvider::class,
        ),
        new Post(
            uriTemplate: '/assets/{id}/es-document-sync',
            input: false,
            name: 'asset_sync_es_document',
            processor: ItemElasticsearchDocumentSyncProcessor::class,
            throwOnNotFound: true,
        ),
        new Post(
            uriTemplate: '/assets/{id}/follow',
            input: FollowInput::class,
            processor: FollowProcessor::class,
            throwOnNotFound: true,
        ),
        new Post(
            uriTemplate: '/assets/{id}/unfollow',
            input: FollowInput::class,
            processor: UnfollowProcessor::class,
            throwOnNotFound: true,
        ),
    ],
    normalizationContext: [
        'groups' => [
            self::GROUP_LIST,
            self::GROUP_READ,
            Collection::GROUP_ABSOLUTE_NAME,
        ],
    ],
    input: AssetInput::class,
    output: AssetOutput::class,
    provider: AssetCollectionProvider::class,
)]
#[ORM\Table]
#[ORM\UniqueConstraint(name: 'uniq_ws_key', columns: ['workspace_id', 'key'])]
#[ORM\Index(columns: ['created_at'], name: 'asset_created_at_idx')]
#[ORM\Index(columns: ['created_at', 'id'], name: 'asset_created_at_id_idx')]
#[ORM\Entity(repositoryClass: AssetRepository::class)]
class Asset extends AbstractUuidEntity implements AuditableInterface, FollowableInterface, HighlightableModelInterface, WithOwnerIdInterface, AclObjectInterface, TranslatableInterface, WorkspaceItemPrivacyInterface, ESIndexableInterface, ESIndexableDependencyInterface, \Stringable
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use DeletedAtTrait;
    use WorkspaceTrait;
    use LocaleTrait;
    use OwnerIdTrait;
    use WorkspacePrivacyTrait;
    use NotificationSettingsTrait;
    use ExtraMetadataTrait;

    final public const int OBJECT_INDEX = 1;
    final public const string OBJECT_TYPE = 'asset';

    final public const string GROUP_READ = 'asset:r';
    final public const string GROUP_STORY = 'asset:story';
    final public const string GROUP_LIST = 'asset:i';
    final public const string GROUP_WRITE = 'asset:w';

    final public const string EVENT_UPDATE = 'asset:update';
    final public const string EVENT_DELETE = 'asset:delete';
    final public const string EVENT_NEW_COMMENT = 'asset:new_comment';
    final public const string EVENT_QUARANTINED = 'asset:quarantined';

    #[ORM\Column(type: Types::INTEGER, nullable: false)]
    #[AuditIgnore]
    private int $microseconds = 0;

    #[ORM\Column(type: Types::INTEGER, nullable: false)]
    #[AuditIgnore]
    private int $sequence = 0;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $externalId = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $trackingId = null;

    /**
     * Unique key by workspace. Used to prevent duplicates.
     */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $key = null;

    /**
     * Not mapped.
     *
     * @see AssetNameFiller
     */
    public ?string $name = null;

    /**
     * @var DoctrineCollection<int, CollectionAsset>|null
     */
    #[ORM\OneToMany(mappedBy: 'asset', targetEntity: CollectionAsset::class, cascade: ['remove'])]
    #[ORM\JoinColumn(nullable: true)]
    private ?DoctrineCollection $collections = null;

    #[ORM\OneToOne(targetEntity: Collection::class)]
    private ?Collection $storyCollection = null;

    /**
     * Asset will inherit permissions from this collection.
     */
    #[ORM\ManyToOne(targetEntity: Collection::class, inversedBy: 'referenceAssets')]
    #[ORM\JoinColumn(nullable: true)]
    private ?Collection $referenceCollection = null;

    /**
     * @var DoctrineCollection<int, Attribute>|null
     */
    #[ORM\OneToMany(mappedBy: 'asset', targetEntity: Attribute::class, cascade: ['persist', 'remove'])]
    private ?DoctrineCollection $attributes = null;

    /**
     * @var DoctrineCollection<int, AssetAttachment>|null
     */
    #[ORM\OneToMany(mappedBy: 'asset', targetEntity: AssetAttachment::class, cascade: ['remove'])]
    private ?DoctrineCollection $attachments = null;

    #[ORM\ManyToOne(targetEntity: File::class, cascade: ['persist'])]
    #[ORM\JoinColumn(nullable: true)]
    private ?File $source = null;

    private bool $noFileVersion = false;

    /**
     * @var DoctrineCollection<int, AssetRendition>|null
     */
    #[ORM\OneToMany(mappedBy: 'asset', targetEntity: AssetRendition::class, cascade: ['remove'])]
    private ?DoctrineCollection $renditions = null;

    /**
     * @var DoctrineCollection<int, AssetFileVersion>|null
     */
    #[ORM\OneToMany(mappedBy: 'asset', targetEntity: AssetFileVersion::class, cascade: ['remove'])]
    private ?DoctrineCollection $fileVersions = null;

    /**
     * @var array<array<mixed>>|null
     */
    private ?array $highlights = null;

    /**
     * Last update time of attribute.
     */
    #[Groups(['dates'])]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    protected ?\DateTimeImmutable $attributesEditedAt = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false, enumType: AssetStatusEnum::class)]
    private ?AssetStatusEnum $status = null;

    /**
     * Region of interest: time ranges and/or crop of the source file (see MediaClip),
     * applied to the display, the exports and the publications. Removed when the source changes.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $roi = null;

    public ?GroupValue $groupValue = null;
    public ?AttributeIndex $attributesIndex = null;

    /**
     * @param float $now got from microtime(true)
     */
    public function __construct(?float $now = null, ?int $sequence = null)
    {
        parent::__construct();
        $this->collections = new ArrayCollection();
        $this->renditions = new ArrayCollection();
        $this->attributes = new ArrayCollection();
        $this->attachments = new ArrayCollection();
        $this->fileVersions = new ArrayCollection();

        /* @var $now float */
        $now ??= microtime(true);
        $createdAt = new \DateTimeImmutable();
        $this->createdAt = $createdAt->setTimestamp((int) floor($now));
        $this->updatedAt = $this->createdAt;
        $this->microseconds = ($now * 1_000_000) % 1_000_000;

        $this->attributesEditedAt = $createdAt;

        if (null !== $sequence) {
            $this->sequence = $sequence;
        }
    }

    public function setWorkspace(?Workspace $workspace): void
    {
        if ($workspace && null === $this->status) {
            $this->setStatus($workspace->getAssetDefaultStatus());
        }

        $this->workspace = $workspace;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRoi(): ?array
    {
        return $this->roi;
    }

    /**
     * @param array<string, mixed>|null $roi
     */
    public function setRoi(?array $roi): void
    {
        $this->roi = empty($roi) ? null : $roi;
    }

    public function getMediaClip(): ?MediaClip
    {
        return MediaClip::fromArray($this->roi);
    }

    public function getSource(): ?File
    {
        return $this->source;
    }

    public function setSource(?File $source): void
    {
        $this->source = $source;
    }

    public function getStoryCollection(): ?Collection
    {
        return $this->storyCollection;
    }

    public function setStoryCollection(?Collection $storyCollection): void
    {
        if (null !== $storyCollection) {
            if (null !== $this->storyCollection && $storyCollection->getId() !== $this->storyCollection->getId()) {
                throw new \LogicException('Can\'t change the story collection');
            }
            if (null !== $storyCollection->getName()) {
                throw new \LogicException('Story collection should not have a name');
            }
        }
        $this->storyCollection = $storyCollection;
        $storyCollection?->setStoryAsset($this);
    }

    /**
     * Used by ES.
     */
    public function isStory(): bool
    {
        return null !== $this->storyCollection;
    }

    /**
     * @return DoctrineCollection<int, CollectionAsset>
     */
    public function getCollections(): DoctrineCollection
    {
        return $this->collections;
    }

    /**
     * @param array<string, mixed>|null $extraMetadata
     */
    public function addToCollection(
        Collection $collection,
        bool $checkUnique = false,
        bool $assignReferenceIfNull = false,
        ?array $extraMetadata = null,
    ): CollectionAsset {
        if ($collection->getWorkspace() !== $this->getWorkspace()) {
            throw new \InvalidArgumentException('Cannot add to a collection from a different workspace');
        }

        if ($assignReferenceIfNull && null === $this->referenceCollection) {
            $this->referenceCollection = $collection;
        }

        if ($checkUnique) {
            $duplicates = $this->collections->filter(fn (CollectionAsset $ca): bool => $ca->getCollection() === $collection);

            if (!$duplicates->isEmpty()) {
                return $duplicates->first();
            }
        }

        $assetCollection = new CollectionAsset();
        $assetCollection->setExtraMetadata($extraMetadata);
        $assetCollection->setAsset($this);
        $assetCollection->setCollection($collection);

        $this->collections->add($assetCollection);
        $collection->getAssets()->add($assetCollection);

        return $assetCollection;
    }

    /**
     * Used by ES.
     */
    public function getReferenceCollectionId(): ?string
    {
        return $this->referenceCollection?->getId();

    }

    /**
     * Used by ES.
     */
    public function getReferenceCollectionPath(): ?string
    {
        return $this->referenceCollection?->getAbsolutePath();

    }

    public function getReferenceCollection(): ?Collection
    {
        return $this->referenceCollection;
    }

    public function setReferenceCollection(?Collection $referenceCollection): void
    {
        $this->referenceCollection = $referenceCollection;
    }

    public function getAclOwnerId(): string
    {
        return $this->getOwnerId() ?? '';
    }

    public function __toString(): string
    {
        return $this->getId();
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(?string $key): void
    {
        $this->key = $key;
    }

    public function addAttribute(Attribute $attribute): void
    {
        $attribute->setAsset($this);
        $this->attributes->add($attribute);
    }

    public function removeAttribute(Attribute $attribute): void
    {
        $this->attributes->removeElement($attribute);
    }

    /**
     * @return DoctrineCollection<int, Attribute>
     */
    public function getAttributes(): DoctrineCollection
    {
        return $this->attributes;
    }

    /**
     * @return DoctrineCollection<int, AssetRendition>
     */
    public function getRenditions(): DoctrineCollection
    {
        return $this->renditions;
    }

    /**
     * @return DoctrineCollection<int, AssetFileVersion>
     */
    public function getFileVersions(): DoctrineCollection
    {
        return $this->fileVersions;
    }

    /**
     * @param array<array<mixed>> $highlights
     */
    public function setElasticHighlights(array $highlights): void
    {
        $this->highlights = $highlights;
    }

    /**
     * @return array<array<mixed>>|null
     */
    public function getElasticHighlights(): ?array
    {
        return $this->highlights;
    }

    public function isObjectIndexable(): bool
    {
        return null === $this->workspace->getDeletedAt();
    }

    public function isNoFileVersion(): bool
    {
        return $this->noFileVersion;
    }

    public function setNoFileVersion(bool $noFileVersion): void
    {
        $this->noFileVersion = $noFileVersion;
    }

    /**
     * Last update time of any element of the asset.
     */
    #[Groups(['dates'])]
    public function getEditedAt(): ?\DateTimeImmutable
    {
        return max(
            $this->attributesEditedAt,
            $this->updatedAt,
        );
    }

    public function getAttributesEditedAt(): ?\DateTimeImmutable
    {
        return $this->attributesEditedAt;
    }

    public function setAttributesEditedAt(?\DateTimeImmutable $attributesEditedAt): void
    {
        $this->attributesEditedAt = $attributesEditedAt;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getMicroseconds(): int
    {
        return $this->microseconds;
    }

    public function getFollowEvents(): array
    {
        return [
            self::EVENT_UPDATE,
            self::EVENT_DELETE,
            self::EVENT_NEW_COMMENT,
        ];
    }

    public function getObjectType(): string
    {
        return self::OBJECT_TYPE;
    }

    /**
     * Used by ES.
     */
    public function hasSourceFile(): bool
    {
        return null !== $this->source;
    }

    /**
     * Used by ES.
     */
    public function getSourceFileSize(): ?int
    {
        $size = $this->source?->getSize();
        if (is_string($size)) {
            return (int) $size;
        }

        return $size;
    }

    /**
     * Used by ES.
     */
    public function getSourceFileName(): ?string
    {
        return $this->source?->getFileName();
    }

    /**
     * Used by ES.
     */
    public function getSourceFileType(): ?string
    {
        return $this->source?->getType();
    }

    /**
     * Used by ES.
     */
    public function getSourceFileExtension(): ?string
    {
        return $this->source?->getExtension();
    }

    /**
     * Used by ES.
     */
    public function getSourceFileFamily(): ?string
    {
        return $this->source?->getFamily()->value;
    }

    /**
     * Used by ES.
     */
    public function getSourceChecksum(): ?string
    {
        return $this->source?->getChecksum();
    }

    /**
     * Used by ES.
     */
    public function getSourceDocUniqueId(): ?string
    {
        return $this->source?->getDocUniqueId();
    }

    public function isDeleted(): bool
    {
        return null !== $this->deletedAt
            || $this->referenceCollection?->isDeleted()
            || $this->workspace->isDeleted();
    }

    public function isAssetDeleted(): bool
    {
        return null !== $this->deletedAt;
    }

    public function isCollectionDeleted(): bool
    {
        return $this->referenceCollection?->isDeleted()
            || $this->workspace->isDeleted();
    }

    /**
     * @return DoctrineCollection<int, AssetAttachment>|null
     */
    public function getAttachments(): ?DoctrineCollection
    {
        return $this->attachments;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function getResolvedTrackingId(): string
    {
        return $this->getTrackingId() ?: $this->getExternalId() ?: $this->getId();
    }

    public function getTrackingId(): ?string
    {
        return $this->trackingId;
    }

    public function setTrackingId(?string $trackingId): void
    {
        $this->trackingId = $trackingId;
    }

    public function getStatus(): AssetStatusEnum
    {
        return $this->status;
    }

    public function setStatus(AssetStatusEnum $status): void
    {
        $this->status = $status;
    }
}
