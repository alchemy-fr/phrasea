import {api} from './http';
import {toPage} from './hydra';
import {type AuditLogFilters, auditLogParams} from './auditLogs';
import {
    type AssetAudit,
    type AssetUserAccess,
    type AuditLog,
    EntityName,
    type HydraCollection,
    type Page,
} from '@/types/api';

/** The filters of the history of an asset */
export type AssetAuditLogFilters = Pick<
    AuditLogFilters,
    'actions' | 'actorType' | 'userId' | 'dateAfter' | 'dateBefore'
>;

/** Where an asset is distributed and who may see it (`editPermissions` capability) */
export function getAssetAudit(assetId: string): Promise<AssetAudit> {
    return api.get<AssetAudit>(`/${EntityName.Asset}/${assetId}/audit`);
}

/** What a user may do on an asset, as if they were signed in */
export function getAssetUserAccess(
    assetId: string,
    userId: string
): Promise<AssetUserAccess> {
    return api.get<AssetUserAccess>(
        `/${EntityName.Asset}/${assetId}/audit-access`,
        {params: {userId}}
    );
}

/**
 * The history of an asset, the last entry first. `next` is the `next` link of
 * a previous page: it replaces the filters, which it carries.
 */
export async function getAssetAuditLogs(
    assetId: string,
    filters: AssetAuditLogFilters = {},
    next?: string
): Promise<Page<AuditLog>> {
    if (next) {
        return toPage(await api.get<HydraCollection<AuditLog>>(next));
    }

    return toPage(
        await api.get<HydraCollection<AuditLog>>(
            `/${EntityName.Asset}/${assetId}/audit-logs`,
            {params: auditLogParams(filters)}
        )
    );
}

/** The history of an asset, as a CSV file */
export async function exportAssetAuditLogs(
    assetId: string,
    filters: AssetAuditLogFilters = {}
): Promise<{blob: Blob; filename: string}> {
    const res = await api.raw(
        `/${EntityName.Asset}/${assetId}/audit-logs/export`,
        {params: auditLogParams(filters)}
    );

    return {
        blob: await res.blob(),
        filename:
            dispositionFilename(res.headers.get('content-disposition')) ??
            'history.csv',
    };
}

/**
 * The file name of a Content-Disposition header: `filename*` when present, as
 * `filename` is then its ASCII fallback.
 */
export function dispositionFilename(
    disposition: string | null
): string | undefined {
    const encoded = disposition?.match(/filename\*=utf-8''([^;]+)/i)?.[1];
    if (encoded) {
        try {
            return decodeURIComponent(encoded);
        } catch {
            // Malformed: the fallback applies
        }
    }

    return disposition?.match(/filename="?([^";]+)"?/)?.[1];
}
