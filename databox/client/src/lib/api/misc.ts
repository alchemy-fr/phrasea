import {api, isApiError} from './http';
import {toPage} from './hydra';
import type {AudioWaveformData} from '@alchemy/ui/utils/audioWaveform';
import {
    Ace,
    ApiFile,
    AssetAttachment,
    AssetExport,
    AssetRendition,
    AssetType,
    Basket,
    BasketAsset,
    DisplayProfile,
    DuplicateAsset,
    EntityName,
    Group,
    HydraCollection,
    InstanceCapabilities,
    MediaClip,
    OperationTask,
    Page,
    ProfileItem,
    RenditionDefinition,
    RenditionPolicy,
    SavedSearch,
    Share,
    ThreadMessage,
    User,
    UserType,
    Workflow,
    WorkflowDetail,
} from '@/types/api';
import type {MultipartUpload} from './upload';
import type {SourceFileInput} from './assets';
import {toIris} from '@/lib/utils/iri';
import type {WorkflowApiFilters} from '@/features/workflows/workflowFilters';

// Baskets -------------------------------------------------------------------

export type BasketListOptions = {
    query?: string;
    includeArchived?: boolean;
    /** `createdAt`: the most recently created baskets first */
    order?: 'createdAt';
    url?: string;
};

export async function getBaskets({
    url,
    ...params
}: BasketListOptions = {}): Promise<Page<Basket>> {
    return toPage(
        await api.get<HydraCollection<Basket>>(url ?? `/${EntityName.Basket}`, {
            params: url ? undefined : params,
        })
    );
}

export function getBasket(id: string): Promise<Basket> {
    return api.get<Basket>(`/${EntityName.Basket}/${id}`);
}

export async function getBasketAssets(
    id: string,
    url?: string
): Promise<Page<BasketAsset>> {
    return toPage(
        await api.get<HydraCollection<BasketAsset>>(
            url ?? `/${EntityName.Basket}/${id}/assets`
        )
    );
}

export function postBasket(data: Partial<Basket>): Promise<Basket> {
    return api.post<Basket>(`/${EntityName.Basket}`, data);
}

export function putBasket(id: string, data: Partial<Basket>): Promise<Basket> {
    return api.patch<Basket>(`/${EntityName.Basket}/${id}`, toIris(data));
}

export function deleteBasket(id: string): Promise<void> {
    return api.delete(`/${EntityName.Basket}/${id}`);
}

export function archiveBasket(id: string): Promise<Basket> {
    return api.post<Basket>(`/${EntityName.Basket}/${id}/archive`, {});
}

export function unarchiveBasket(id: string): Promise<Basket> {
    return api.post<Basket>(`/${EntityName.Basket}/${id}/unarchive`, {});
}

export function addToBasket(
    basketId: string | undefined,
    assetIds: string[]
): Promise<Basket> {
    return api.post<Basket>(
        `/${EntityName.Basket}/${basketId ?? 'default'}/assets`,
        {
            assets: assetIds.map(id => ({id})),
        }
    );
}

/** Sets the clip of a basket item, or removes it with `null` */
export function patchBasketAssetClip(
    itemId: string,
    clip: MediaClip | null
): Promise<BasketAsset> {
    return api.patch<BasketAsset>(`/basket-assets/${itemId}`, {clip});
}

export function removeFromBasket(
    basketId: string,
    itemIds: string[]
): Promise<Basket> {
    return api.post<Basket>(`/${EntityName.Basket}/${basketId}/remove`, {
        items: itemIds,
    });
}

// Saved searches -----------------------------------------------------------

export async function getSavedSearches(
    options: {query?: string; url?: string} = {}
): Promise<Page<SavedSearch>> {
    return toPage(
        await api.get<HydraCollection<SavedSearch>>(
            options.url ?? `/${EntityName.SavedSearch}`,
            {
                params: options.url ? undefined : {query: options.query},
            }
        )
    );
}

export function getSavedSearch(id: string): Promise<SavedSearch> {
    return api.get<SavedSearch>(`/${EntityName.SavedSearch}/${id}`);
}

export function postSavedSearch(
    data: Partial<SavedSearch>
): Promise<SavedSearch> {
    return api.post<SavedSearch>(`/${EntityName.SavedSearch}`, data);
}

export function putSavedSearch(
    id: string,
    data: Partial<SavedSearch>
): Promise<SavedSearch> {
    return api.patch<SavedSearch>(
        `/${EntityName.SavedSearch}/${id}`,
        toIris(data)
    );
}

export function deleteSavedSearch(id: string): Promise<void> {
    return api.delete(`/${EntityName.SavedSearch}/${id}`);
}

// Display profiles ---------------------------------------------------------

export async function getProfiles(
    options: {query?: string; url?: string} = {}
): Promise<Page<DisplayProfile>> {
    return toPage(
        await api.get<HydraCollection<DisplayProfile>>(
            options.url ?? `/${EntityName.Profile}`,
            {
                params: options.url ? undefined : {query: options.query},
            }
        )
    );
}

export function getProfile(id: string): Promise<DisplayProfile> {
    return api.get<DisplayProfile>(`/${EntityName.Profile}/${id}`);
}

export function postProfile(
    data: Partial<DisplayProfile>
): Promise<DisplayProfile> {
    return api.post<DisplayProfile>(`/${EntityName.Profile}`, data);
}

export function putProfile(
    id: string,
    data: Partial<DisplayProfile>
): Promise<DisplayProfile> {
    return api.patch<DisplayProfile>(
        `/${EntityName.Profile}/${id}`,
        toIris(data)
    );
}

export function deleteProfile(id: string): Promise<void> {
    return api.delete(`/${EntityName.Profile}/${id}`);
}

/**
 * Without profile, the items go to the oldest profile of the user, created
 * with `name` if they own none.
 */
export function addToProfile(
    profileId: string | undefined,
    items: ProfileItem[],
    name?: string
): Promise<DisplayProfile> {
    return api.post<DisplayProfile>(
        `/${EntityName.Profile}/${profileId ?? 'default'}/items`,
        profileId || !name ? {items} : {items, name}
    );
}

export function removeFromProfile(
    profileId: string,
    itemIds: string[]
): Promise<DisplayProfile> {
    return api.post<DisplayProfile>(
        `/${EntityName.Profile}/${profileId}/remove`,
        {items: itemIds}
    );
}

export function putProfileItem(
    profileId: string,
    itemId: string,
    data: Partial<ProfileItem>
): Promise<ProfileItem> {
    // The item is identified by the URL. On PUT, API Platform resolves an "id"
    // or "@id" of the body as the object to replace, and fails on this route.
    const {
        'id': _id,
        '@id': _iri,
        '@type': _type,
        '@context': _context,
        ...body
    } = data as Partial<ProfileItem> & Record<string, unknown>;

    return api.put<ProfileItem>(
        `/${EntityName.Profile}/${profileId}/items/${itemId}`,
        body
    );
}

export function sortProfileItems(
    profileId: string,
    ids: string[]
): Promise<void> {
    return api.post(`/${EntityName.Profile}/${profileId}/sort`, ids);
}

/**
 * The default profile of the current user, among the ones they read, applied
 * while no profile is selected. None: `undefined` (404, not an error).
 */
export async function getUserDefaultProfile(): Promise<
    DisplayProfile | undefined
> {
    try {
        return await api.get<DisplayProfile>(
            `/${EntityName.Profile}/user-default`
        );
    } catch (e) {
        if (isApiError(e, 404)) {
            return undefined;
        }
        throw e;
    }
}

// Renditions ---------------------------------------------------------------

export async function getAssetRenditions(
    assetId: string
): Promise<AssetRendition[]> {
    return toPage(
        await api.get<HydraCollection<AssetRendition>>(
            `/${EntityName.Rendition}`,
            {params: {assetId}}
        )
    ).items;
}

export async function getRenditionDefinitions(
    options: {
        workspaceIds?: string[];
        workspaceId?: string;
        /** Leaves out the definitions the asset policies hide on this asset */
        assetId?: string;
        /**
         * Leaves out the definitions the asset policies hide on every one of
         * these assets that belongs to their workspace (at most 100)
         */
        assetIds?: string[];
        target?: AssetType;
        /** Contains match on the name or any of its translations */
        query?: string;
        limit?: number;
        url?: string;
    },
    signal?: AbortSignal
): Promise<Page<RenditionDefinition>> {
    const {url, ...params} = options;

    return toPage(
        await api.get<HydraCollection<RenditionDefinition>>(
            url ?? `/${EntityName.RenditionDefinition}`,
            {
                params: url ? undefined : params,
                signal,
            }
        )
    );
}

export function getRenditionDefinition(
    id: string
): Promise<RenditionDefinition> {
    return api.get<RenditionDefinition>(
        `/${EntityName.RenditionDefinition}/${id}`
    );
}

export type RenditionInput = {
    name?: string;
    definitionId?: string;
    sourceFile?: SourceFileInput;
    sourceFileId?: string;
    assetId: string;
    substituted?: boolean;
    force?: boolean;
    multipart?: MultipartUpload;
    buildDefinition?: string;
    writeMetadata?: boolean;
    sourceRenditionId?: string;
};

export function postRendition(data: RenditionInput): Promise<AssetRendition> {
    return api.post<AssetRendition>(`/${EntityName.Rendition}`, data);
}

export function deleteRendition(id: string): Promise<void> {
    return api.delete(`/${EntityName.Rendition}/${id}`);
}

export function putRenditionDefinition(
    id: string,
    data: Partial<RenditionDefinition>
): Promise<RenditionDefinition> {
    const {workspace: _w, ...rest} = data;

    return api.patch<RenditionDefinition>(
        `/${EntityName.RenditionDefinition}/${id}`,
        toIris(rest)
    );
}

export function postRenditionDefinition(
    data: Partial<RenditionDefinition>
): Promise<RenditionDefinition> {
    return api.post<RenditionDefinition>(
        `/${EntityName.RenditionDefinition}`,
        toIris(data)
    );
}

export function deleteRenditionDefinition(id: string): Promise<void> {
    return api.delete(`/${EntityName.RenditionDefinition}/${id}`);
}

export function duplicateRenditionDefinition(
    id: string
): Promise<RenditionDefinition> {
    return api.post<RenditionDefinition>(
        `/${EntityName.RenditionDefinition}/${id}/duplicate`,
        {}
    );
}

export function sortRenditionDefinitions(ids: string[]): Promise<void> {
    return api.post(`/${EntityName.RenditionDefinition}/sort`, ids);
}

export async function getRenditionPolicies(
    workspaceId: string
): Promise<Page<RenditionPolicy>> {
    return toPage(
        await api.get<HydraCollection<RenditionPolicy>>(
            `/${EntityName.RenditionPolicy}`,
            {params: {workspaceId}}
        )
    );
}

export function putRenditionPolicy(
    id: string,
    data: Partial<RenditionPolicy>
): Promise<RenditionPolicy> {
    const {workspace: _w, ...rest} = data;

    return api.patch<RenditionPolicy>(
        `/${EntityName.RenditionPolicy}/${id}`,
        rest
    );
}

export function postRenditionPolicy(
    data: Partial<RenditionPolicy>
): Promise<RenditionPolicy> {
    return api.post<RenditionPolicy>(
        `/${EntityName.RenditionPolicy}`,
        toIris(data)
    );
}

export function deleteRenditionPolicy(id: string): Promise<void> {
    return api.delete(`/${EntityName.RenditionPolicy}/${id}`);
}

export function getRenditionBuildReference(): Promise<{
    id: string;
    reference: string;
    references: {
        name: string;
        description?: string | null;
        reference: string;
    }[];
}> {
    return api.get('/rendition-build-reference');
}

// Files --------------------------------------------------------------------

export function getFile(id: string): Promise<ApiFile> {
    return api.get<ApiFile>(`/${EntityName.File}/${id}`);
}

export function getFileMetadata(id: string): Promise<ApiFile> {
    return api.get<ApiFile>(`/${EntityName.File}/${id}/metadata`);
}

/**
 * The waveform computed for an audio file: `null` while it is not computed,
 * or for a file which is not an audio file.
 */
export async function getFileWaveform(
    id: string,
    signal?: AbortSignal
): Promise<AudioWaveformData | null> {
    try {
        return await api.get<AudioWaveformData>(
            `/${EntityName.File}/${id}/waveform`,
            {signal}
        );
    } catch (e) {
        if (isApiError(e, 404)) {
            return null;
        }
        throw e;
    }
}

export async function getFileDuplicates(id: string): Promise<DuplicateAsset[]> {
    const res = await api.get<{duplicates?: DuplicateAsset[]}>(
        `/${EntityName.File}/${id}/duplicates`
    );

    return res.duplicates ?? [];
}

// Shares -------------------------------------------------------------------

export async function getAssetShares(assetId: string): Promise<Share[]> {
    return toPage(
        await api.get<HydraCollection<Share>>(`/${EntityName.Share}`, {
            params: {assetId},
        })
    ).items;
}

/**
 * The share page. A share protected by a password answers 403
 * `share_password_required` until `access` is given (see `unlockShare`).
 */
export function getPublicShare(
    id: string,
    token: string,
    access?: string
): Promise<Share> {
    return api.get<Share>(`/${EntityName.Share}/${id}/public`, {
        params: {token, access},
        anonymous: true,
    });
}

/**
 * Asks a download link of a share (`downloadUrl` of its renditions) for the
 * URL of the file, served as an attachment; the API logs the download. The
 * link answers a redirection to a browser following it, which a `fetch`
 * cannot follow up to the storage: two origins away, it is refused there.
 */
export async function getShareDownloadFileUrl(
    downloadUrl: string
): Promise<string> {
    const {url} = await api.get<{url: string}>(downloadUrl, {
        anonymous: true,
        headers: {Accept: 'application/json'},
    });

    return url;
}

export type ShareAccess = {
    /** To pass to `getPublicShare` */
    access: string;
    expiresAt: string;
};

/**
 * Exchanges the password of a protected share for an access token. A wrong
 * password answers 403 `invalid_password`, too many of them 429
 * `too_many_attempts`.
 */
export function unlockShare(
    id: string,
    token: string,
    password: string
): Promise<ShareAccess> {
    return api.post<ShareAccess>(
        `/s/${id}/unlock`,
        {password},
        {params: {token}, anonymous: true}
    );
}

/**
 * Share one or several assets (of the same workspace) under a single link.
 * Without `renditionDefinitionIds`, the link delivers every rendition of a
 * public policy. A rendition of a private policy is only delivered when
 * selected, by a user allowed to share it (`capabilities.share` of its
 * definition).
 */
export function createShare(
    assetIds: string[],
    {
        renditionDefinitionIds,
        ...data
    }: Omit<Partial<Share>, 'assets' | 'renditionDefinitions'> & {
        renditionDefinitionIds?: string[];
        password?: string;
    } = {}
): Promise<Share> {
    return api.post<Share>(`/${EntityName.Share}`, {
        ...data,
        assets: assetIds.map(id => `/${EntityName.Asset}/${id}`),
        renditionDefinitions: renditionDefinitionIds?.map(
            id => `/${EntityName.RenditionDefinition}/${id}`
        ),
    });
}

/**
 * Name, validity dates, password (JSON merge patch: null clears) or assets
 * (IRIs) of a share link
 */
export function updateShare(
    id: string,
    data: {
        name?: string | null;
        startsAt?: string | null;
        expiresAt?: string | null;
        password?: string | null;
        assets?: string[];
    }
): Promise<Share> {
    return api.patch<Share>(`/${EntityName.Share}/${id}`, data);
}

export function deleteShare(id: string): Promise<void> {
    return api.delete(`/${EntityName.Share}/${id}`);
}

// Exports ------------------------------------------------------------------

/**
 * Exports assets, or basket items (`basketAssets`). The region of interest of
 * the assets, or the clip of the basket items in its place, is applied to the
 * exported files, unless `ignoreRoi`.
 */
export function exportAssets(data: {
    assets?: string[];
    basketAssets?: string[];
    renditions: string[];
    ignoreRoi?: boolean;
    /** Path of the files in the archive, in place of the one of each workspace */
    fileNameTemplate?: string;
}): Promise<AssetExport> {
    return api.post<AssetExport>('/asset-exports', data);
}

/** Readable by the owner of the export only: once ready, it carries the signed URL of the archive */
export function getAssetExport(id: string): Promise<AssetExport> {
    return api.get<AssetExport>(`/asset-exports/${id}`);
}

// Attachments --------------------------------------------------------------

export function postAttachment(data: {
    assetId: string;
    attachmentId: string;
    name?: string;
}): Promise<AssetAttachment> {
    return api.post<AssetAttachment>(`/${EntityName.Attachment}`, data);
}

export function putAttachment(
    id: string,
    data: {name?: string}
): Promise<AssetAttachment> {
    return api.patch<AssetAttachment>(`/${EntityName.Attachment}/${id}`, data);
}

export function deleteAttachment(id: string): Promise<void> {
    return api.delete(`/${EntityName.Attachment}/${id}`);
}

// Discussion ---------------------------------------------------------------

export async function getThreadMessages(
    threadId: string,
    url?: string
): Promise<Page<ThreadMessage>> {
    return toPage(
        await api.get<HydraCollection<ThreadMessage>>(
            url ?? `/${EntityName.Thread}/${threadId}/messages`
        )
    );
}

export function getMessage(id: string): Promise<ThreadMessage> {
    return api.get<ThreadMessage>(`/${EntityName.Message}/${id}`);
}

export function postMessage(data: {
    threadKey: string;
    threadId?: string;
    content: string;
    /** `{type, content}`, or a file to create: `{type: 'file', multipart}` */
    attachments?: ({type: string} & Record<string, unknown>)[];
}): Promise<ThreadMessage> {
    return api.post<ThreadMessage>(`/${EntityName.Message}`, data);
}

export function putMessage(
    id: string,
    data: {
        /** Unchanged when omitted */
        content?: string;
        /** Attachments to remove, by the `id` of their content */
        removeAttachments?: string[];
    }
): Promise<ThreadMessage> {
    return api.patch<ThreadMessage>(`/${EntityName.Message}/${id}`, data);
}

export function deleteMessage(id: string): Promise<void> {
    return api.delete(`/${EntityName.Message}/${id}`);
}

// Permissions ---------------------------------------------------------------

/**
 * A page of the users matching `query` (`offset` / `limit`), or the users of
 * `ids` (at most 50, the unknown ones are left out).
 */
export async function getUsers(
    options: {
        query?: string;
        offset?: number;
        limit?: number;
        ids?: string[];
    } = {},
    signal?: AbortSignal
): Promise<User[]> {
    return api.get<User[]>('/permissions/users', {
        params: permissionParams(options),
        signal,
    });
}

/**
 * A page of the groups matching `query` (`offset` / `limit`), or the groups
 * of `ids` (at most 50, the unknown ones are left out).
 */
export async function getGroups(
    options: {
        query?: string;
        offset?: number;
        limit?: number;
        ids?: string[];
    } = {},
    signal?: AbortSignal
): Promise<Group[]> {
    return api.get<Group[]>('/permissions/groups', {
        params: permissionParams(options),
        signal,
    });
}

function permissionParams({
    query,
    offset,
    limit,
    ids,
}: {
    query?: string;
    offset?: number;
    limit?: number;
    ids?: string[];
}) {
    return ids
        ? {ids}
        : {query: query || undefined, offset: offset || undefined, limit};
}

export async function getAces(
    objectType: string,
    objectId: string
): Promise<Ace[]> {
    const aces = await api.get<Ace[]>('/permissions/aces', {
        params: {
            objectType,
            objectId,
            userIdWildcard: true,
            objectIdWildcard: true,
        },
    });

    return aces
        .map(ace => ({...ace, wildcard: !ace.objectId}))
        .sort((a, b) => {
            const u = (b.userId ? 0 : 1) - (a.userId ? 0 : 1);

            return u !== 0 ? u : (b.wildcard ? 1 : 0) - (a.wildcard ? 1 : 0);
        });
}

/**
 * The ACEs set on a whole object type (without object id), which apply to
 * every object of the type. Only admins may read them.
 */
export function getTypeAces(objectType: string): Promise<Ace[]> {
    return api.get<Ace[]>('/permissions/aces', {
        params: {
            objectType,
            objectId: 'null',
        },
    });
}

/** Capabilities of the current user granted outside any workspace */
export function getInstanceCapabilities(): Promise<InstanceCapabilities> {
    return api.get<InstanceCapabilities>('/capabilities');
}

export function putAce(data: {
    userType: UserType;
    userId: string | null;
    objectType: string;
    objectId?: string;
    mask: number;
    metadata?: number[];
}): Promise<Ace> {
    return api.put<Ace>('/permissions/ace', data);
}

export function deleteAce(data: {
    userType: UserType;
    userId: string | null;
    objectType: string;
    objectId?: string;
}): Promise<void> {
    return api
        .raw('/permissions/ace', {method: 'delete', json: data})
        .then(() => undefined);
}

// Workflows ----------------------------------------------------------------

export async function getAssetWorkflows(
    assetId: string,
    url?: string
): Promise<Page<Workflow>> {
    return getWorkflows({asset: assetId, url});
}

/**
 * Workflow runs, the last started first unless `order` says otherwise.
 * Without `asset`, only admins get any. `url` is the `next` link of a
 * previous page.
 */
export async function getWorkflows({
    asset,
    status,
    type,
    workspace,
    operationTask,
    startedAfter,
    startedBefore,
    order,
    url,
}: WorkflowApiFilters & {
    asset?: string;
    url?: string;
} = {}): Promise<Page<Workflow>> {
    if (url) {
        return toPage(await api.get<HydraCollection<Workflow>>(url));
    }

    return toPage(
        await api.get<HydraCollection<Workflow>>(`/${EntityName.Workflow}`, {
            params: {
                ...(asset ? {asset: `/${EntityName.Asset}/${asset}`} : {}),
                ...(status !== undefined ? {status} : {}),
                ...(type ? {type} : {}),
                ...(workspace ? {workspace} : {}),
                ...(operationTask ? {operationTask} : {}),
                ...(startedAfter ? {'startedAt[after]': startedAfter} : {}),
                ...(startedBefore ? {'startedAt[before]': startedBefore} : {}),
                ...(order?.startedAt
                    ? {'order[startedAt]': order.startedAt}
                    : {}),
                ...(order?.endedAt ? {'order[endedAt]': order.endedAt} : {}),
            },
        })
    );
}

export function getWorkflow(id: string): Promise<WorkflowDetail> {
    return api.get<WorkflowDetail>(`/${EntityName.Workflow}/${id}`);
}

export function rerunWorkflowJob(
    workflowId: string,
    jobId: string
): Promise<WorkflowDetail> {
    return api.post<WorkflowDetail>(
        `/${EntityName.Workflow}/${workflowId}/jobs/${jobId}/rerun`,
        {}
    );
}

export function cancelWorkflow(workflowId: string): Promise<WorkflowDetail> {
    return api.post<WorkflowDetail>(
        `/${EntityName.Workflow}/${workflowId}/cancel`,
        {}
    );
}

// Operation tasks ----------------------------------------------------------

export async function getOperationTasks(
    url?: string
): Promise<Page<OperationTask>> {
    return toPage(
        await api.get<HydraCollection<OperationTask>>(
            url ?? `/${EntityName.OperationTask}`
        )
    );
}

export function getOperationTask(id: string): Promise<OperationTask> {
    return api.get<OperationTask>(`/${EntityName.OperationTask}/${id}`);
}

export function runOperationTask(data: {
    task: string;
    payload: Record<string, unknown>;
}): Promise<OperationTask> {
    return api.post<OperationTask>(`/${EntityName.OperationTask}`, data);
}

export function cancelOperationTask(id: string): Promise<OperationTask> {
    return api.post<OperationTask>(
        `/${EntityName.OperationTask}/${id}/cancel`,
        {}
    );
}

export async function deleteOperationTask(id: string): Promise<void> {
    await api.delete(`/${EntityName.OperationTask}/${id}`);
}
