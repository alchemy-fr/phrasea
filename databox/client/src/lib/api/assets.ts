import {api} from './http';
import {toPage} from './hydra';
import {
    Asset,
    AssetFileVersion,
    AssetTypeFilter,
    Attribute,
    AttributeBatchAction,
    AttributeBatchActionEnum,
    AttributeDefinition,
    Collection,
    DuplicateAsset,
    EntityName,
    ESDebug,
    ESDebugRequest,
    ESDocumentState,
    ESTimings,
    FacetBucket,
    Facets,
    HydraCollection,
    MatomoMediaMetrics,
    MediaClip,
    Page,
    QuarantineBatchInput,
    QuarantineBatchPrepareItem,
    QuarantineBatchResult,
    SearchSuggestion,
} from '@/types/api';
import {multipartUpload, MultipartUpload, type UploadProgress} from './upload';

export type SortWay = 'asc' | 'desc';

export type SearchAssetsOptions = {
    url?: string;
    query?: string;
    conditions?: string[];
    order?: Record<string, SortWay>;
    group?: string[];
    savedSearch?: string;
    context?: {position?: string};
    ids?: string[];
    parents?: string[];
    story?: string;
    workspaces?: string[];
    limit?: number;
    allLocales?: boolean;
    /**
     * True to get the facets. They are the expensive half of a search: only
     * the first page of a search whose facets are displayed asks for them.
     * Always sent to the API, which computes them when the parameter is left
     * out
     */
    facets?: boolean;
};

export type SearchAssetsResult = Page<Asset> & {
    /** Empty when the search was run without the facets */
    facets: Facets;
    debug?: ESDebug;
    /**
     * Similarity score of each asset of the page to the reference asset, by
     * asset ID, when the search ranks by similarity (`@similar`)
     */
    scores?: Record<string, number>;
};

type ApiESDebug = {query: object; timings: ESTimings; profile?: object};

function toESDebug(
    debug: ApiESDebug | undefined,
    request: ESDebugRequest,
    started: number
): ESDebug | undefined {
    return debug
        ? {
              query: debug.query,
              timings: debug.timings,
              profile: debug.profile,
              totalResponseTime: performance.now() - started,
              request,
          }
        : undefined;
}

/**
 * The URL of a page of results keeps the parameters of the first one, the
 * request for the facets included.
 */
function withFacets(url: string, facets: boolean): string {
    const queryStart = url.indexOf('?');
    const path = queryStart < 0 ? url : url.slice(0, queryStart);
    const kept =
        queryStart < 0
            ? []
            : url
                  .slice(queryStart + 1)
                  .split('&')
                  .filter(p => p && !/^facets(=|$)/.test(p));

    return `${path}?${[...kept, `facets=${facets}`].join('&')}`;
}

export async function searchAssets(
    {url, facets, ...params}: SearchAssetsOptions,
    signal?: AbortSignal
): Promise<SearchAssetsResult> {
    const started = performance.now();
    const request: ESDebugRequest = url
        ? {url: withFacets(url, !!facets)}
        : {params: {...params, facets: !!facets}};
    const res = await api.get<
        HydraCollection<
            Asset,
            {
                'facets': Facets;
                'debug:es'?: ApiESDebug;
                'scores'?: Record<string, number>;
            }
        >
    >(request.url ?? `/${EntityName.Asset}`, {
        params: request.params,
        signal,
    });

    const page = toPage(res);

    return {
        ...page,
        facets: res.facets ?? {},
        // An empty PHP array is serialized as a JSON list
        scores: Array.isArray(res.scores) ? {} : res.scores,
        debug: toESDebug(res['debug:es'], request, started),
    };
}

/**
 * Replays the asset search that returned `request` with the Elasticsearch
 * profile (technical users only).
 */
export async function profileSearchAssets(
    request: ESDebugRequest,
    signal?: AbortSignal
): Promise<ESDebug> {
    const started = performance.now();
    const res = await api.get<{'debug:es'?: ApiESDebug}>(
        request.url ?? `/${EntityName.Asset}`,
        {
            params: {...request.params, profile: true},
            signal,
        }
    );

    const debug = toESDebug(res['debug:es'], request, started);
    if (!debug?.profile) {
        throw new Error('The search returned no profile');
    }

    return debug;
}

/**
 * Ids per request: each one adds ~47 characters to the query string, and
 * proxies reject long URLs (nginx answers 414 past 8 KB by default).
 */
export const ASSET_IDS_CHUNK = 50;

/**
 * The assets of `ids` the user can see (the others are left out), fetched
 * by chunks in parallel. `options` narrows the search the same way for
 * every chunk.
 */
export async function getAssetsByIds(
    ids: string[],
    options: Omit<SearchAssetsOptions, 'url' | 'ids' | 'limit'> = {},
    signal?: AbortSignal
): Promise<Asset[]> {
    const chunks: string[][] = [];
    for (let i = 0; i < ids.length; i += ASSET_IDS_CHUNK) {
        chunks.push(ids.slice(i, i + ASSET_IDS_CHUNK));
    }

    const pages = await Promise.all(
        chunks.map(chunk =>
            searchAssets({...options, ids: chunk, limit: chunk.length}, signal)
        )
    );

    return pages.flatMap(p => p.items);
}

/** Latitudes and longitudes of a box */
export type GeoBounds = {
    top: number;
    left: number;
    bottom: number;
    right: number;
};

export type GeoCluster = {
    /** The tile: `zoom/x/y` */
    key: string;
    count: number;
    /** Centroid of the clustered positions */
    lat: number;
    lng: number;
    bounds: GeoBounds;
    /** The asset, when the cluster holds a single one */
    assetId: string | null;
};

export type GeoClusterResult = {
    /** The assets matching the search */
    total: number;
    /** The assets matching the search that have a position */
    geolocated: number;
    /** Box of all the positions, whatever the clustered area */
    bounds: GeoBounds | null;
    clusters: GeoCluster[];
};

/** The options of a search that select its assets: sorting and paging aside */
export type SearchScope = Pick<
    SearchAssetsOptions,
    'query' | 'conditions' | 'savedSearch' | 'workspaces' | 'parents' | 'story'
>;

export function searchScope({
    query,
    conditions,
    savedSearch,
    workspaces,
    parents,
    story,
}: SearchAssetsOptions): SearchScope {
    return {query, conditions, savedSearch, workspaces, parents, story};
}

/**
 * Clusters on a tile grid the positions of the assets matching a search.
 */
export async function getGeoClusters(
    search: SearchScope,
    {
        field,
        precision,
        bounds,
    }: {
        /** The geo point attribute key (`location_geo-point_s`) */
        field: string;
        /** Tile zoom level (0-29) of the clusters */
        precision: number;
        /** Area to cluster, the whole world when omitted */
        bounds?: GeoBounds;
    },
    signal?: AbortSignal
): Promise<GeoClusterResult> {
    return api.get<GeoClusterResult>(`/${EntityName.Asset}/geo-clusters`, {
        params: {
            ...search,
            field,
            precision,
            bounds: bounds
                ? [bounds.top, bounds.left, bounds.bottom, bounds.right].join(
                      ','
                  )
                : undefined,
        },
        signal,
    });
}

export type FacetValuesResult = {
    /** The most frequent values first, in the format of the facets */
    buckets: FacetBucket[];
    /** Other values may match */
    hasMore: boolean;
};

/**
 * Searches a text among all the values of a facet, not only the ones listed by
 * the facet, for the assets matching a search.
 */
export async function getFacetValues(
    scope: SearchScope,
    {
        facet,
        search,
    }: {
        /** The facet key (`@collection`, `title_text_s`) */
        facet: string;
        search: string;
    },
    signal?: AbortSignal
): Promise<FacetValuesResult> {
    return api.get<FacetValuesResult>(`/${EntityName.Asset}/facet-values`, {
        params: {...scope, facet, search},
        signal,
    });
}

export async function getSearchSuggestions(
    query: string,
    options: {
        /**
         * Only the values of these attribute definitions (an empty query
         * lists them): the same attribute across workspaces
         */
        definitions?: string[];
    } = {},
    signal?: AbortSignal
): Promise<Page<SearchSuggestion> & {debug?: object}> {
    const res = await api.get<
        HydraCollection<SearchSuggestion, {'debug:es'?: {query: object}}>
    >(`/${EntityName.Asset}/suggest`, {
        params: {
            query,
            definition: options.definitions?.length
                ? options.definitions.join(',')
                : undefined,
        },
        signal,
    });

    return {...toPage(res), debug: res['debug:es']?.query};
}

/**
 * The most frequent attribute values (of the definitions with suggestions
 * enabled) among the assets the user can see
 */
export async function getPopularTerms(
    signal?: AbortSignal
): Promise<SearchSuggestion[]> {
    const res = await api.get<HydraCollection<SearchSuggestion>>(
        `/${EntityName.Asset}/popular-terms`,
        {signal}
    );

    return res.member;
}

/** A resolved entity, or `{notAllowed: true}` when the user may not read users */
export type ResolvedEntityValue = Record<string, unknown> & {
    notAllowed?: boolean;
};

export async function resolveEntities(
    iris: string[],
    signal?: AbortSignal
): Promise<Record<string, ResolvedEntityValue | null>> {
    const res = await api.post<{
        entities: Record<string, ResolvedEntityValue | null>;
    }>(`/${EntityName.Asset}/entities`, {entities: iris}, {signal});

    return res.entities ?? {};
}

export function getAsset(id: string, signal?: AbortSignal): Promise<Asset> {
    return api.get<Asset>(`/${EntityName.Asset}/${id}`, {signal});
}

export async function getStoryThumbnails(assetId: string): Promise<string[]> {
    const res = await api.get<{thumbnails: string[]}>(
        `/${EntityName.Asset}/${assetId}/story-thumbnails`
    );

    return res.thumbnails;
}

export type SimilarAssets = {
    items: Asset[];
    /** Similarity score of each asset, by asset ID */
    scores: Record<string, number>;
};

/** The assets visually closest to the given one, the closest first */
export async function getSimilarAssets(
    assetId: string,
    limit: number,
    signal?: AbortSignal
): Promise<SimilarAssets> {
    const res = await api.get<
        HydraCollection<Asset, {scores?: Record<string, number>}>
    >(`/${EntityName.Asset}/${assetId}/similar`, {
        params: {limit},
        signal,
    });

    return {
        items: res.member,
        // An empty PHP array is serialized as a JSON list
        scores: Array.isArray(res.scores) ? {} : (res.scores ?? {}),
    };
}

export async function getAssetAttributes(
    assetId: string
): Promise<Attribute[]> {
    const res = await api.get<HydraCollection<Attribute>>('/attributes', {
        params: {assetId},
    });

    return toPage(res).items;
}

export async function getAssetFileVersions(
    assetId: string
): Promise<Page<AssetFileVersion>> {
    return toPage(
        await api.get<HydraCollection<AssetFileVersion>>(
            '/asset-file-versions',
            {
                params: {assetId},
            }
        )
    );
}

export function deleteAssetFileVersion(id: string): Promise<void> {
    return api.delete(`/asset-file-versions/${id}`);
}

/** The suggestions of an asset waiting for a review (for the editors of its attributes) */
export async function getAttributeSuggestions(
    assetId: string
): Promise<Attribute[]> {
    const res = await api.get<HydraCollection<Attribute>>('/attributes', {
        params: {assetId, status: 'review_pending'},
    });

    return toPage(res).items;
}

export type AttributeReviewDecision = 'accept' | 'decline';

/**
 * Accepts a suggestion (it becomes a value of the asset) or declines it (it
 * is not suggested again)
 */
export function reviewAttribute(
    id: string,
    decision: AttributeReviewDecision
): Promise<Attribute | null> {
    return api.post<Attribute | null>(`/attributes/${id}/review`, {decision});
}

/** Reviews every suggestion of the asset, or the given ones */
export async function reviewAssetSuggestions(
    assetId: string,
    decision: AttributeReviewDecision,
    ids?: string[]
): Promise<void> {
    await api.post('/attributes/review', {decision, assetId, ids});
}

function normalizeActions(
    actions: AttributeBatchAction[]
): AttributeBatchAction[] {
    return actions.map(a =>
        a.action === AttributeBatchActionEnum.Delete
            ? {...a, value: undefined}
            : {...a, origin: 'human' as const, status: 'valid' as const}
    );
}

export async function attributeBatchUpdate(
    assetId: string | string[],
    actions: AttributeBatchAction[],
    workspaceId?: string
): Promise<Asset> {
    const normalized = normalizeActions(actions);
    if (typeof assetId === 'string') {
        return api.post<Asset>(`/${EntityName.Asset}/${assetId}/attributes`, {
            actions: normalized,
        });
    }

    return api.post<Asset>('/attributes/batch-update', {
        assets: assetId,
        workspaceId,
        actions: normalized,
    });
}

/** Changes a single attribute value (its origin becomes human) */
export function patchAssetAttribute(
    id: string,
    data: Partial<Attribute>
): Promise<Attribute> {
    return api.patch<Attribute>(`/attributes/${id}`, data);
}

export function deleteAssetAttribute(id: string): Promise<void> {
    return api.delete(`/attributes/${id}`);
}

export function triggerAssetWorkflow(id: string): Promise<void> {
    return api.put(`/${EntityName.Asset}/${id}/trigger-workflow`, {});
}

export type DeleteAssetsOptions = {
    collections?: string[];
    hardDelete?: boolean;
};

export function deleteAssets(
    ids: string[],
    options: DeleteAssetsOptions = {}
): Promise<void> {
    return api.post(`/${EntityName.Asset}/delete-multiple`, {ids, ...options});
}

export function restoreAssets(ids: string[]): Promise<void> {
    return api.post(`/${EntityName.Asset}/restore-multiple`, {ids});
}

export type PrepareDeleteOutput = {
    canDelete: boolean;
    collections: Collection[];
    shareCount: number;
};

export function prepareDeleteAssets(
    ids: string[]
): Promise<PrepareDeleteOutput> {
    return api.post<PrepareDeleteOutput>(
        `/${EntityName.Asset}/prepare-delete`,
        {ids}
    );
}

export type SourceFileInput = {
    url?: string;
    originalName?: string;
    type?: string;
    isPrivate?: boolean;
    importFile?: boolean;
};

export type AssetInput = {
    name?: string;
    privacy?: number;
    collection?: string;
    workspace?: string;
    isStory?: boolean;
    /** Story creation: existing assets added to the story */
    storyAssets?: string[];
    /** Story creation: the one of `storyAssets` whose file is the cover */
    storyCover?: string;
    sourceFileId?: string;
    multipart?: MultipartUpload;
    sourceFile?: SourceFileInput;
    /** Region of interest of the source file: `null` removes it */
    roi?: MediaClip | null;
    attributes?: AttributeBatchAction[];
    relationship?: {
        source: string;
        type: string;
        sourceFile?: string;
        integration?: string;
    };
};

export function patchAsset(
    id: string,
    data: Partial<AssetInput>
): Promise<Asset> {
    return api.patch<Asset>(`/${EntityName.Asset}/${id}`, data);
}

/** The source file of `assetId` (an item of the story) becomes the story cover */
export function setStoryCover(
    storyId: string,
    assetId: string
): Promise<Asset> {
    return api.put<Asset>(`/${EntityName.Asset}/${storyId}/story-cover`, {
        assetId,
    });
}

export function postAsset(
    data: AssetInput,
    options: CreateOptions = {}
): Promise<Asset> {
    return api.post<Asset>(`/${EntityName.Asset}`, data, {
        headers: quietHeaders(options),
    });
}

export type CreateOptions = {
    quiet?: boolean;
    signal?: AbortSignal;
};

function quietHeaders({
    quiet,
}: CreateOptions): Record<string, string | undefined> {
    return quiet
        ? {'X-Webhook-Disabled': 'true', 'X-Notification-Disabled': 'true'}
        : {};
}

/** Destination IRI (`/workspaces/{id}` or `/collections/{id}`) to asset props */
export function destinationToAssetProps(
    destination: string
): Pick<AssetInput, 'workspace' | 'collection'> {
    return destination.startsWith(`/${EntityName.Workspace}/`)
        ? {workspace: destination}
        : {collection: destination};
}

export async function uploadAsset(
    file: File,
    asset: AssetInput,
    {
        onProgress,
        quiet,
        signal,
    }: CreateOptions & {onProgress?: (p: UploadProgress) => void} = {}
): Promise<Asset> {
    const multipart = await multipartUpload(file, {onProgress, signal});

    return api.post<Asset>(
        `/${EntityName.Asset}`,
        {...asset, multipart},
        {headers: quietHeaders({quiet}), signal}
    );
}

export async function importAssetsFromUrls(
    items: {url: string; importFile?: boolean; asset: AssetInput}[],
    options: CreateOptions & {
        story?: {
            name?: string;
            attributes?: AttributeBatchAction[];
        };
    } = {}
): Promise<Asset[]> {
    const res = await api.post<{assets: Asset[]}>(
        `/${EntityName.Asset}/multiple`,
        {
            isStory: !!options.story,
            story: options.story,
            assets: items.map(i => ({
                ...i.asset,
                sourceFile: {url: i.url, importFile: i.importFile},
            })),
        },
        {headers: quietHeaders(options), signal: options.signal}
    );

    return res.assets;
}

export function deleteAssetShortcut(
    assetId: string,
    collectionId: string
): Promise<void> {
    return api.delete(
        `/${EntityName.Asset}/${assetId}/collections/${collectionId}`
    );
}

export function copyAssets(
    ids: string[],
    destination: string,
    byReference: boolean,
    options: {withAttributes?: boolean} = {}
): Promise<void> {
    return api.post(`/${EntityName.Asset}/copy`, {
        ids,
        destination,
        byReference,
        ...options,
    });
}

export function moveAssets(ids: string[], destination: string): Promise<void> {
    return api.post(`/${EntityName.Asset}/move`, {ids, destination});
}

/**
 * Links assets to a collection (or to a story, given the story asset's IRI)
 * without touching their other collections. Idempotent: assets already in
 * the destination are skipped. The assets must belong to the destination's
 * workspace.
 */
export function addAssetsToCollection(
    ids: string[],
    destination: string
): Promise<void> {
    return api.post(`/${EntityName.Asset}/add-to-collection`, {
        ids,
        destination,
    });
}

/**
 * Moves an asset to a zero-based rank inside a collection (or a story, given
 * the story asset's IRI).
 */
export function setAssetPosition(
    id: string,
    destination: string,
    position: number
): Promise<void> {
    return api.put(`/${EntityName.Asset}/${id}/position`, {
        destination,
        position,
    });
}

/** Unlinks an asset from a collection (or from a story's collection) */
export function removeAssetFromCollection(
    id: string,
    collectionId: string
): Promise<void> {
    return api.delete(`/${EntityName.Asset}/${id}/collections/${collectionId}`);
}

export function bypassQuarantine(id: string): Promise<Asset> {
    return api.post<Asset>(`/${EntityName.Asset}/${id}/quarantine-bypass`, {});
}

/** Checks and analyzes the source file again: the asset stays quarantined until accepted */
export function rerunQuarantineAnalysis(id: string): Promise<Asset> {
    return api.post<Asset>(
        `/${EntityName.Asset}/${id}/quarantine-rerun-analysis`,
        {}
    );
}

/** Gives the refused source file its detected type (and extension), then checks it again */
export function acceptDetectedType(id: string): Promise<Asset> {
    return api.post<Asset>(
        `/${EntityName.Asset}/${id}/quarantine-accept-detected-type`,
        {}
    );
}

export async function getAssetDuplicates(
    id: string
): Promise<DuplicateAsset[]> {
    const res = await api.get<{duplicates?: DuplicateAsset[]}>(
        `/${EntityName.Asset}/${id}/duplicates`
    );

    return res.duplicates ?? [];
}

export function addAsAssetVersion(
    quarantinedAssetId: string,
    targetAssetId: string
): Promise<Asset> {
    return api.post<Asset>(
        `/${EntityName.Asset}/${quarantinedAssetId}/add-as-version`,
        {targetAssetId}
    );
}

/** Server-side limit of the quarantine batch endpoints */
const quarantineBatchSize = 100;

function chunk<T>(list: T[], size: number): T[][] {
    const chunks: T[][] = [];
    for (let i = 0; i < list.length; i += size) {
        chunks.push(list.slice(i, i + size));
    }

    return chunks;
}

export async function prepareQuarantineBatch(
    ids: string[]
): Promise<QuarantineBatchPrepareItem[]> {
    const pages = await Promise.all(
        chunk(ids, quarantineBatchSize).map(page =>
            api.post<{items?: QuarantineBatchPrepareItem[]}>(
                `/${EntityName.Asset}/quarantine/prepare-batch`,
                {ids: page}
            )
        )
    );

    return pages.flatMap(p => p.items ?? []);
}

/**
 * Runs the action slice by slice (the server takes up to 100 assets at once),
 * one slice after the other. The items of a slice that fails are reported as
 * failed (reason `error`), so that the outcome of the slices already run is
 * not lost; it rejects only when every slice failed.
 */
export async function runQuarantineBatch(
    input: QuarantineBatchInput
): Promise<QuarantineBatchResult> {
    const total: QuarantineBatchResult = {
        results: [],
        processed: 0,
        skipped: 0,
        failed: 0,
    };
    const slices = chunk(input.items, quarantineBatchSize);
    let firstError: unknown;
    let failedSlices = 0;
    for (const items of slices) {
        let res: QuarantineBatchResult;
        try {
            res = await api.post<QuarantineBatchResult>(
                `/${EntityName.Asset}/quarantine/batch`,
                {...input, items}
            );
        } catch (e) {
            firstError ??= e;
            failedSlices++;
            res = {
                results: items.map(i => ({
                    id: i.id,
                    status: 'failed',
                    reason: 'error',
                })),
                processed: 0,
                skipped: 0,
                failed: items.length,
            };
        }
        total.results.push(...res.results);
        total.processed += res.processed;
        total.skipped += res.skipped;
        total.failed += res.failed;
    }
    if (failedSlices > 0 && failedSlices === slices.length) {
        throw firstError;
    }

    return total;
}

export function getAssetMetrics(assetId: string): Promise<MatomoMediaMetrics> {
    return api.get<MatomoMediaMetrics>(
        `/${EntityName.Asset}/${assetId}/metrics`
    );
}

export function getESDocument(
    entity: string,
    id: string
): Promise<ESDocumentState> {
    return api.get<ESDocumentState>(`/${entity}/${id}/es-document`);
}

export function syncESDocument(entity: string, id: string): Promise<void> {
    return api.post(`/${entity}/${id}/es-document-sync`, {});
}

export function follow(
    entity: string,
    id: string,
    topics?: string[]
): Promise<void> {
    return api.post(`/${entity}/${id}/follow`, topics ? {topics} : {});
}

export function unfollow(
    entity: string,
    id: string,
    topics?: string[]
): Promise<void> {
    return api.post(`/${entity}/${id}/unfollow`, topics ? {topics} : {});
}

export function isAssetEligibleForDefinition(
    asset: Asset,
    definition: AttributeDefinition
): boolean {
    const type = asset.storyCollection
        ? AssetTypeFilter.Story
        : AssetTypeFilter.Asset;

    return !(definition.target && (definition.target & type) === 0);
}

export function getAssetNameFromFile(file: File): string {
    return file.name.replace(/\.[^/.]+$/, '').slice(0, 255);
}

export function extractNameFromUrl(url: string): string {
    const parts = url.split('/').filter(Boolean);
    const last = parts[parts.length - 1] ?? url;

    return last.split('?')[0].slice(0, 255);
}
