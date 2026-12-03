import {api} from './http';
import {toPage} from './hydra';
import {
    Collection,
    CollectionPrivacyInfo,
    EntityName,
    HydraCollection,
    Page,
    Workspace,
} from '@/types/api';
import {toIris} from '@/lib/utils/iri';
import {multipartUpload} from './upload';

export const collectionChildrenLimit = 20;
export const collectionPageLimit = 30;

export type CollectionListOptions = {
    url?: string;
    limit?: number;
    childrenLimit?: number;
    page?: number;
    query?: string;
    parent?: string;
    workspaces?: string[];
};

export async function getCollections({
    url,
    ...params
}: CollectionListOptions): Promise<Page<Collection>> {
    return toPage(
        await api.get<HydraCollection<Collection>>(
            url ?? `/${EntityName.Collection}`,
            {
                params: url ? undefined : params,
            }
        )
    );
}

export function getCollection(id: string): Promise<Collection> {
    return api.get<Collection>(`/${EntityName.Collection}/${id}`);
}

export function getCollectionAscendants(id: string): Promise<Collection> {
    return api.get<Collection>(`/${EntityName.Collection}/${id}/ascendants`);
}

export function getCollectionPrivacyInfo(
    id: string
): Promise<CollectionPrivacyInfo> {
    return api.get<CollectionPrivacyInfo>(
        `/${EntityName.Collection}/${id}/privacy`
    );
}

export type CollectionInput = {
    name?: string;
    parent?: string;
    workspace?: string;
    privacy?: number;
    translations?: Record<string, Record<string, string>>;
};

export function putCollection(
    id: string,
    data: CollectionInput
): Promise<Collection> {
    return api.patch<Collection>(
        `/${EntityName.Collection}/${id}`,
        toIris(data)
    );
}

export function postCollection(data: CollectionInput): Promise<Collection> {
    return api.post<Collection>(`/${EntityName.Collection}`, data);
}

export function moveCollection(
    id: string,
    parentId: string | undefined
): Promise<void> {
    return api.put(
        `/${EntityName.Collection}/${id}/move/${parentId ?? 'root'}`,
        {}
    );
}

export function deleteCollections(
    ids: string[],
    {hardDelete = false}: {hardDelete?: boolean} = {}
): Promise<void> {
    return api.post(`/${EntityName.Collection}/delete-multiple`, {
        ids,
        hardDelete,
    });
}

export function restoreCollections(ids: string[]): Promise<void> {
    return api.post(`/${EntityName.Collection}/restore-multiple`, {ids});
}

export function addAssetToCollection(
    collectionIri: string,
    assetIri: string
): Promise<void> {
    return api.post('/collection-assets', {
        collection: collectionIri,
        asset: assetIri,
    });
}

// Workspaces --------------------------------------------------------------

export async function getWorkspaces(
    {
        url,
        ...params
    }: {
        /** Contains match on the name or any of its translations */
        query?: string;
        ids?: string[];
        limit?: number;
        url?: string;
    } = {},
    signal?: AbortSignal
): Promise<Page<Workspace>> {
    return toPage(
        await api.get<HydraCollection<Workspace>>(
            url ?? `/${EntityName.Workspace}`,
            {params: url ? undefined : params, signal}
        )
    );
}

export function getWorkspace(id: string): Promise<Workspace> {
    return api.get<Workspace>(`/${EntityName.Workspace}/${id}`);
}

export function putWorkspace(
    id: string,
    data: Partial<Workspace>
): Promise<Workspace> {
    return api.patch<Workspace>(`/${EntityName.Workspace}/${id}`, toIris(data));
}

/** Signs the current version of the workspace Terms & Conditions */
export function signWorkspaceTerms(id: string): Promise<Workspace> {
    return api.post<Workspace>(`/${EntityName.Workspace}/${id}/terms/sign`);
}

/** A new PDF makes a new version of the terms, to sign again */
export async function uploadWorkspaceTermsPdf(
    id: string,
    file: File
): Promise<Workspace> {
    const multipart = await multipartUpload(file);

    return api.post<Workspace>(`/${EntityName.Workspace}/${id}/terms`, {
        multipart,
    });
}

export function deleteWorkspaceTermsPdf(id: string): Promise<void> {
    return api.delete(`/${EntityName.Workspace}/${id}/terms`);
}

export async function uploadWorkspaceLogo(
    id: string,
    file: File
): Promise<Workspace> {
    const multipart = await multipartUpload(file);

    return api.post<Workspace>(`/${EntityName.Workspace}/${id}/logo`, {
        multipart,
    });
}

export function deleteWorkspaceLogo(id: string): Promise<void> {
    return api.delete(`/${EntityName.Workspace}/${id}/logo`);
}
