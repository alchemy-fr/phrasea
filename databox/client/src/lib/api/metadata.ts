import {api} from './http';
import {toPage} from './hydra';
import {UUID_RE} from '@/lib/uuid';
import {
    AssetDataTemplate,
    AssetTypeFilter,
    Attribute,
    AttributeDefinition,
    AttributeEntity,
    AttributeEntityStatus,
    AttributeOrigin,
    AttributePolicy,
    BuiltInAttribute,
    EntityList,
    EntityListAudit,
    EntityName,
    FieldType,
    HydraCollection,
    Locale,
    MetadataTag,
    OperationTaskStatus,
    Page,
} from '@/types/api';
import {toIris} from '@/lib/utils/iri';
import {multipartUpload} from './upload';
import {createBatchLoader} from '@/lib/utils/batchLoader';

// Attribute definitions ---------------------------------------------------

export type AttributeDefinitionListOptions = {
    workspaceId?: string;
    ids?: string[];
    slugs?: string[];
    /** Contains match on the name, the slug or any translation of the name */
    query?: string;
    type?: string | null;
    searchable?: boolean;
    sortable?: boolean;
    enabled?: boolean;
    multiple?: boolean;
    entityListId?: string;
    target?: AssetTypeFilter;
    limit?: number;
    url?: string;
};

export async function getAttributeDefinitionsPage(
    {url, ...params}: AttributeDefinitionListOptions,
    signal?: AbortSignal
): Promise<Page<AttributeDefinition>> {
    return toPage(
        await api.get<HydraCollection<AttributeDefinition>>(
            url ?? `/${EntityName.AttributeDefinition}`,
            {params: url ? undefined : params, signal}
        )
    );
}

export function getAttributeDefinition(
    id: string
): Promise<AttributeDefinition> {
    return api.get<AttributeDefinition>(
        `/${EntityName.AttributeDefinition}/${id}`
    );
}

export async function getBuiltInAttributes(): Promise<BuiltInAttribute[]> {
    return toPage(
        await api.get<HydraCollection<BuiltInAttribute>>(
            `/${EntityName.BuiltInAttribute}`
        )
    ).items;
}

export function putAttributeDefinition(
    id: string,
    data: Partial<AttributeDefinition> & {
        /** On a type change, reindex the assets holding values of the definition (default true) */
        reindexAssets?: boolean;
    }
): Promise<AttributeDefinition> {
    const {workspace: _w, ...rest} = data;

    return api.patch<AttributeDefinition>(
        `/${EntityName.AttributeDefinition}/${id}`,
        toIris(rest)
    );
}

export function postAttributeDefinition(
    data: Partial<AttributeDefinition>
): Promise<AttributeDefinition> {
    return api.post<AttributeDefinition>(
        `/${EntityName.AttributeDefinition}`,
        toIris(data)
    );
}

export function deleteAttributeDefinition(id: string): Promise<void> {
    return api.delete(`/${EntityName.AttributeDefinition}/${id}`);
}

/**
 * @param copyValues also copy the values of the assets, in the background:
 * the returned definition then holds `valuesCopyTaskId`
 */
export function duplicateAttributeDefinition(
    id: string,
    {copyValues}: {copyValues: boolean}
): Promise<AttributeDefinition> {
    return api.post<AttributeDefinition>(
        `/${EntityName.AttributeDefinition}/${id}/duplicate`,
        {copyValues}
    );
}

/**
 * Checks the existing values against the limits of the definition, in the
 * background: the returned definition holds `valuesRevalidationTaskId`.
 */
export function revalidateAttributeValues(
    id: string
): Promise<AttributeDefinition> {
    return api.post<AttributeDefinition>(
        `/${EntityName.AttributeDefinition}/${id}/revalidate-values`,
        {}
    );
}

export function sortAttributeDefinitions(ids: string[]): Promise<void> {
    return api.post(`/${EntityName.AttributeDefinition}/sort`, ids);
}

export async function getAttributeFieldTypes(): Promise<FieldType[]> {
    return toPage(await api.get<HydraCollection<FieldType>>('/field-types'))
        .items;
}

// Attribute policies -------------------------------------------------------

export async function getAttributePolicies(
    workspaceId: string
): Promise<Page<AttributePolicy>> {
    return toPage(
        await api.get<HydraCollection<AttributePolicy>>(
            `/${EntityName.AttributePolicy}`,
            {
                params: {workspaceId},
            }
        )
    );
}

export function putAttributePolicy(
    id: string,
    data: Partial<AttributePolicy>
): Promise<AttributePolicy> {
    const {workspace: _w, ...rest} = data;

    return api.patch<AttributePolicy>(
        `/${EntityName.AttributePolicy}/${id}`,
        rest
    );
}

export function postAttributePolicy(
    data: Partial<AttributePolicy>
): Promise<AttributePolicy> {
    return api.post<AttributePolicy>(
        `/${EntityName.AttributePolicy}`,
        toIris(data)
    );
}

export function deleteAttributePolicy(id: string): Promise<void> {
    return api.delete(`/${EntityName.AttributePolicy}/${id}`);
}

// Entity lists & attribute entities ---------------------------------------

export async function getEntityLists(
    options: {
        workspaceId: string;
        /** Contains match on the name */
        query?: string;
        limit?: number;
        url?: string;
    },
    signal?: AbortSignal
): Promise<Page<EntityList>> {
    return toPage(
        await api.get<HydraCollection<EntityList>>(
            options.url ?? `/${EntityName.EntityList}`,
            {
                params: options.url
                    ? undefined
                    : {
                          'workspace': options.workspaceId,
                          'name': options.query,
                          'order[name]': 'asc',
                          'limit': options.limit,
                      },
                signal,
            }
        )
    );
}

export function getEntityList(id: string): Promise<EntityList> {
    return api.get<EntityList>(`/${EntityName.EntityList}/${id}`);
}

export function postEntityList(
    workspaceId: string,
    data: Partial<EntityList>
): Promise<EntityList> {
    return api.post<EntityList>(`/${EntityName.EntityList}`, {
        ...data,
        workspace: `/${EntityName.Workspace}/${workspaceId}`,
    });
}

export function putEntityList(
    id: string,
    data: Partial<EntityList>
): Promise<EntityList> {
    return api.patch<EntityList>(
        `/${EntityName.EntityList}/${id}`,
        toIris(data)
    );
}

export function deleteEntityList(id: string): Promise<void> {
    return api.delete(`/${EntityName.EntityList}/${id}`);
}

export async function exportEntityList(
    listId: string,
    options: {format: string; locale?: string}
): Promise<{blob: Blob; filename: string}> {
    const res = await api.raw(`/${EntityName.EntityList}/${listId}/export`, {
        method: 'post',
        json: options,
    });
    const disposition = res.headers.get('content-disposition');
    const filename =
        disposition?.match(/filename="?([^"]+)"?/)?.[1] ?? 'export';

    return {blob: await res.blob(), filename};
}

type EntityListImportTask = {
    status: OperationTaskStatus;
    output: string | null;
    progress: number | null;
    itemTotal: number | null;
};

export function getEntityListImportTask(
    listId: string,
    taskId: string
): Promise<EntityListImportTask> {
    return api.get<EntityListImportTask>(
        `/${EntityName.EntityList}/${listId}/import-tasks/${taskId}`
    );
}

const IMPORT_POLL_INTERVAL = 1000;

/**
 * Queues the import, then waits for its task: a large import outlasts an
 * HTTP request. Rejects with the syntax errors (at once) or with the error of
 * the failed task.
 */
export async function importEntityList(
    listId: string,
    format: string,
    data: string,
    options: {
        /** Locale of the labels given without one (tabulated hierarchy) */
        defaultLocale?: string;
        /** Told of the progress of the task, for the formats reporting it */
        onProgress?: (done: number, total: number) => void;
    } = {}
): Promise<void> {
    const {onProgress, ...body} = options;
    const res = await api.post<{taskId?: string}>(
        `/${EntityName.EntityList}/${listId}/import`,
        {
            format,
            data,
            ...body,
        }
    );
    if (!res?.taskId) {
        // Nothing to import
        return;
    }

    while (true) {
        await new Promise(resolve => setTimeout(resolve, IMPORT_POLL_INTERVAL));
        const task = await getEntityListImportTask(listId, res.taskId);
        if (task.itemTotal && task.progress !== null) {
            onProgress?.(task.progress, task.itemTotal);
        }
        if (task.status === OperationTaskStatus.Completed) {
            return;
        }
        if (
            task.status === OperationTaskStatus.Failed ||
            task.status === OperationTaskStatus.Cancelled
        ) {
            throw new Error(task.output?.trim() || 'Import failed');
        }
    }
}

type EntityListTask = EntityListImportTask;

export function getEntityListAuditTask(
    listId: string,
    taskId: string
): Promise<EntityListTask> {
    return api.get<EntityListTask>(
        `/${EntityName.EntityList}/${listId}/audit-tasks/${taskId}`
    );
}

/**
 * The last audit of the list by the current user, null without one.
 */
export async function getEntityListAudit(
    listId: string
): Promise<EntityListAudit | null> {
    return (
        (await api.get<EntityListAudit | undefined>(
            `/${EntityName.EntityList}/${listId}/audit`
        )) ?? null
    );
}

/**
 * Queues an audit of the list (or joins the one of the user still running),
 * then waits for its task. Rejects with the error of the failed task.
 */
export async function auditEntityList(
    listId: string,
    options: {
        onProgress?: (done: number, total: number) => void;
        /** Between two polls of the task, in ms */
        pollInterval?: number;
    } = {}
): Promise<void> {
    const {taskId} = await api.post<{taskId: string}>(
        `/${EntityName.EntityList}/${listId}/audit`,
        {}
    );

    while (true) {
        await new Promise(resolve =>
            setTimeout(resolve, options.pollInterval ?? IMPORT_POLL_INTERVAL)
        );
        const task = await getEntityListAuditTask(listId, taskId);
        if (task.itemTotal && task.progress !== null) {
            options.onProgress?.(task.progress, task.itemTotal);
        }
        if (task.status === OperationTaskStatus.Completed) {
            return;
        }
        if (
            task.status === OperationTaskStatus.Failed ||
            task.status === OperationTaskStatus.Cancelled
        ) {
            throw new Error(task.output?.trim() || 'Audit failed');
        }
    }
}

export function clearEntityList(listId: string): Promise<void> {
    return api.post(`/${EntityName.EntityList}/${listId}/clear`, {});
}

export type AttributeEntitySortField =
    | 'value'
    | 'status'
    | 'note'
    | 'position'
    | 'createdAt'
    | 'updatedAt'
    /** With `query` only: each entity before its children, the siblings in their order */
    | 'hierarchy';

export async function getAttributeEntities(options: {
    list?: string;
    workspace?: string;
    ids?: string[];
    /** Search-as-you-type on Elasticsearch: ignores the ORM-only filters and sorts */
    query?: string;
    /** Contains match on the value (keeps the sorts and the other filters) */
    value?: string;
    /** Contains match on the note */
    note?: string;
    status?: AttributeEntityStatus | AttributeEntityStatus[];
    /** Also count the attribute values referencing each entity (`usage`) */
    usage?: boolean;
    /** Direct children of this entity */
    parent?: string;
    /** Entities at this depth of the hierarchy (0: the top level) */
    depth?: number;
    /** Descendants of this entity */
    branch?: string;
    placeholder?: boolean;
    /** Entities accepted by this attribute definition (its depth and branch) */
    definition?: string;
    limit?: number;
    /** Defaults to `{value: 'asc'}` */
    order?: Partial<Record<AttributeEntitySortField, 'asc' | 'desc'>>;
    url?: string;
}): Promise<Page<AttributeEntity>> {
    return toPage(
        await api.get<HydraCollection<AttributeEntity>>(
            options.url ?? `/${EntityName.AttributeEntity}`,
            {
                params: options.url
                    ? undefined
                    : {
                          list: options.list,
                          workspace: options.workspace,
                          ids: options.ids,
                          query: options.query,
                          value: options.value,
                          note: options.note,
                          status: options.status,
                          usage: options.usage ? 1 : undefined,
                          parent: options.parent,
                          depth: options.depth,
                          branch: options.branch,
                          placeholder: options.placeholder,
                          definition: options.definition,
                          limit: options.limit,
                          ...Object.fromEntries(
                              Object.entries(
                                  options.order ?? {value: 'asc'}
                              ).map(([k, v]) => [`order[${k}]`, v])
                          ),
                      },
            }
        )
    );
}

export function getAttributeEntity(id: string): Promise<AttributeEntity> {
    return api.get<AttributeEntity>(`/${EntityName.AttributeEntity}/${id}`);
}

const attributeEntityBatch = createBatchLoader<AttributeEntity>({
    load: async ids => {
        const page = await getAttributeEntities({ids, limit: ids.length});

        return new Map(page.items.map(e => [e.id, e]));
    },
});

/**
 * Same as `getAttributeEntity`, but the ids requested together are fetched in
 * a few `?ids[]=` calls. The values the listing leaves out (rejected ones,
 * shown to the list editors only) are fetched one by one.
 */
export async function loadAttributeEntity(
    id: string
): Promise<AttributeEntity> {
    const entity = UUID_RE.test(id)
        ? await attributeEntityBatch(id)
        : undefined;

    return entity ?? getAttributeEntity(id);
}

/**
 * Adds a value to a list. With `reuse` (a value typed into an attribute
 * field), the value already at that level of the list (same value, parent and
 * note) is answered instead, and a rejected one refused.
 */
export function postAttributeEntity(
    listId: string,
    data: Partial<AttributeEntity>,
    {reuse = false}: {reuse?: boolean} = {}
): Promise<AttributeEntity> {
    return api.post<AttributeEntity>(
        `/${EntityName.AttributeEntity}`,
        {
            ...data,
            list: `/${EntityName.EntityList}/${listId}`,
        },
        reuse ? {params: {reuse: true}} : undefined
    );
}

/**
 * Moves an entity in the hierarchy of its list (null: the top level), at a
 * position among its new siblings.
 */
export function moveAttributeEntity(
    id: string,
    parentId: string | null,
    position: number
): Promise<AttributeEntity> {
    return api.patch<AttributeEntity>(`/${EntityName.AttributeEntity}/${id}`, {
        parent: parentId ? `/${EntityName.AttributeEntity}/${parentId}` : null,
        position,
    });
}

export type EntityHierarchyImpact = {
    id: string;
    /** The entity and its descendants */
    entityCount: number;
    attributeCount: number;
    humanAttributeCount: number;
};

export function getEntityHierarchyImpact(
    id: string
): Promise<EntityHierarchyImpact> {
    return api.get<EntityHierarchyImpact>(
        `/${EntityName.AttributeEntity}/${id}/hierarchy-impact`
    );
}

export type EntityHierarchyImportReport = {
    applied: number;
    /** Among them, the unknown entities created */
    created: number;
    rejected: {line: number; entity: string | null; reason: string}[];
};

/**
 * CSV: entity_external_id, parent_external_id (empty: the top level), position.
 */
export function importEntityHierarchy(
    listId: string,
    data: string,
    dryRun: boolean
): Promise<EntityHierarchyImportReport> {
    return api.post<EntityHierarchyImportReport>(
        `/${EntityName.EntityList}/${listId}/hierarchy-import`,
        {data, dryRun}
    );
}

export async function exportEntityHierarchy(
    listId: string
): Promise<{blob: Blob; filename: string}> {
    const res = await api.raw(
        `/${EntityName.EntityList}/${listId}/hierarchy-export`,
        {method: 'post', json: {}}
    );
    const disposition = res.headers.get('content-disposition');
    const filename =
        disposition?.match(/filename="?([^"]+)"?/)?.[1] ?? 'hierarchy.csv';

    return {blob: await res.blob(), filename};
}

export function putAttributeEntity(
    id: string,
    data: Partial<AttributeEntity>
): Promise<AttributeEntity> {
    return api.patch<AttributeEntity>(
        `/${EntityName.AttributeEntity}/${id}`,
        toIris(data)
    );
}

export function deleteAttributeEntity(id: string): Promise<void> {
    return api.delete(`/${EntityName.AttributeEntity}/${id}`);
}

export async function uploadAttributeEntityImage(
    id: string,
    file: File
): Promise<AttributeEntity> {
    const multipart = await multipartUpload(file);

    return api.post<AttributeEntity>(
        `/${EntityName.AttributeEntity}/${id}/image`,
        {multipart}
    );
}

export function deleteAttributeEntityImage(id: string): Promise<void> {
    return api.delete(`/${EntityName.AttributeEntity}/${id}/image`);
}

/**
 * The values of attribute definitions across the assets the user can read,
 * newest assets first. The pages hold assets: `limit` is a number of assets,
 * each page holds every matching value of its assets (possibly more than
 * `limit` items), and `total` counts the assets.
 */
export async function getAttributesOfDefinition(
    options: {
        definition: string | string[];
        value?: string | string[];
        origin?: AttributeOrigin;
        asset?: string;
        limit?: number;
        url?: string;
    },
    signal?: AbortSignal
): Promise<Page<Attribute>> {
    return toPage(
        await api.get<HydraCollection<Attribute>>(
            options.url ?? '/attributes',
            {
                params: options.url
                    ? undefined
                    : {
                          definition: options.definition,
                          value: options.value,
                          origin: options.origin,
                          asset: options.asset,
                          limit: options.limit,
                      },
                signal,
            }
        )
    );
}

export function mergeAttributeEntities(
    keptId: string,
    ids: string[]
): Promise<AttributeEntity> {
    return api.put<AttributeEntity>(
        `/${EntityName.AttributeEntity}/${keptId}/merge`,
        {
            ids: ids.filter(id => id !== keptId),
        }
    );
}

// Templates ----------------------------------------------------------------

export async function getAssetDataTemplates(
    options: {
        workspace: string;
        collection?: string;
        query?: string;
        limit?: number;
        url?: string;
    },
    signal?: AbortSignal
): Promise<Page<AssetDataTemplate>> {
    return toPage(
        await api.get<HydraCollection<AssetDataTemplate>>(
            options.url ?? `/${EntityName.AssetDataTemplate}`,
            {
                params: options.url
                    ? undefined
                    : {
                          workspace: options.workspace,
                          collection: options.collection,
                          query: options.query,
                          limit: options.limit,
                      },
                signal,
            }
        )
    );
}

export function getAssetDataTemplate(id: string): Promise<AssetDataTemplate> {
    return api.get<AssetDataTemplate>(`/${EntityName.AssetDataTemplate}/${id}`);
}

export function postAssetDataTemplate(
    data: Partial<AssetDataTemplate>
): Promise<AssetDataTemplate> {
    return api.post<AssetDataTemplate>(
        `/${EntityName.AssetDataTemplate}`,
        data
    );
}

export function putAssetDataTemplate(
    id: string,
    data: Partial<AssetDataTemplate>
): Promise<AssetDataTemplate> {
    return api.patch<AssetDataTemplate>(
        `/${EntityName.AssetDataTemplate}/${id}`,
        data
    );
}

// Locales ------------------------------------------------------------------

export async function getLocales(): Promise<Locale[]> {
    return toPage(await api.get<HydraCollection<Locale>>('/locales')).items;
}

// Metadata tags (exiftool dictionary) -------------------------------------

/**
 * Suggests the namespaces matching the query, or the tags of a namespace
 * once the query contains a colon ("IPTC:Key").
 */
export async function getMetadataTags(
    query: string,
    signal?: AbortSignal
): Promise<MetadataTag[]> {
    return toPage(
        await api.get<HydraCollection<MetadataTag>>('/metadata-tags', {
            params: {query},
            signal,
        })
    ).items;
}
