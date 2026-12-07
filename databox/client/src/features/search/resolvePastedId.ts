import type {Asset, Collection, Workspace} from '@/types/api';
import {getAsset} from '@/lib/api/assets';
import {getCollection, getWorkspace} from '@/lib/api/collections';
import {UUID_RE} from '@/lib/uuid';

export function isUuid(text: string): boolean {
    return UUID_RE.test(text.trim());
}

export type ResolvedId =
    | {type: 'asset'; asset: Asset}
    | {type: 'collection'; collection: Collection}
    | {type: 'workspace'; workspace: Workspace};

/**
 * Finds which entity a bare UUID belongs to. The ids are unique across tables,
 * so the three lookups run together and any failure (not found, forbidden,
 * network) means "not this type".
 */
export async function resolveEntityId(id: string): Promise<ResolvedId | null> {
    const [asset, collection, workspace] = await Promise.allSettled([
        getAsset(id),
        getCollection(id),
        getWorkspace(id),
    ]);

    if (asset.status === 'fulfilled') {
        return {type: 'asset', asset: asset.value};
    }
    if (collection.status === 'fulfilled') {
        return {type: 'collection', collection: collection.value};
    }
    if (workspace.status === 'fulfilled') {
        return {type: 'workspace', workspace: workspace.value};
    }

    return null;
}
