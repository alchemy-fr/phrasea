import {api} from './http';
import {toPage} from './hydra';
import {
    type AttributeRestoreInput,
    type AttributeRestoreResult,
    type AttributeVersion,
    EntityName,
    type HydraCollection,
    type Page,
} from '@/types/api';

/** Assets sent per restore call in the date mode (the API limit is 10 000) */
export const RESTORE_CHUNK_SIZE = 1000;

/**
 * The attribute versions of an asset, the last one first. `next` is the
 * `next` link of a previous page.
 */
export async function getAttributeVersions(
    assetId: string,
    next?: string
): Promise<Page<AttributeVersion>> {
    if (next) {
        return toPage(await api.get<HydraCollection<AttributeVersion>>(next));
    }

    return toPage(
        await api.get<HydraCollection<AttributeVersion>>(
            `/${EntityName.AttributeVersion}`,
            {params: {assetId}}
        )
    );
}

export function restoreAttributes(
    input: AttributeRestoreInput
): Promise<AttributeRestoreResult> {
    return api.post<AttributeRestoreResult>(
        `/${EntityName.AttributeVersion}/restore`,
        input
    );
}

function addResults(
    total: AttributeRestoreResult,
    result: AttributeRestoreResult
): AttributeRestoreResult {
    return {
        assets: total.assets + result.assets,
        changes: total.changes + result.changes,
        conflicts: total.conflicts + result.conflicts,
        notEditable: total.notEditable + result.notEditable,
        unchanged: total.unchanged + result.unchanged,
        unavailable: total.unavailable + result.unavailable,
        next: null,
        truncated: total.truncated || result.truncated,
    };
}

export const emptyRestoreResult: AttributeRestoreResult = {
    assets: 0,
    changes: 0,
    conflicts: 0,
    notEditable: 0,
    unchanged: 0,
    unavailable: 0,
    next: null,
    truncated: false,
};

/**
 * Restores in as many calls as needed: the assets of the date mode are sent
 * by chunks, the assets of an operation are followed through `next`. The
 * counts of every call are added up.
 */
export async function restoreAttributesAll(
    input: AttributeRestoreInput,
    onProgress?: (done: number, total: number | undefined) => void
): Promise<AttributeRestoreResult> {
    let total = emptyRestoreResult;

    if (input.date && input.assets && input.assets.length > 0) {
        const assets = input.assets;
        for (let i = 0; i < assets.length; i += RESTORE_CHUNK_SIZE) {
            const chunk = assets.slice(i, i + RESTORE_CHUNK_SIZE);
            total = addResults(
                total,
                await restoreAttributes({...input, assets: chunk})
            );
            onProgress?.(i + chunk.length, assets.length);
        }

        return total;
    }

    let cursor = input.cursor;
    let calls = 0;
    do {
        const result = await restoreAttributes(
            cursor ? {...input, cursor} : input
        );
        total = addResults(total, result);
        cursor = input.operationId ? (result.next ?? undefined) : undefined;
        onProgress?.(++calls, cursor ? undefined : calls);
    } while (cursor);

    return total;
}
