import {useInfiniteQuery, useQuery} from '@tanstack/react-query';
import {
    type AssetAuditLogFilters,
    getAssetAudit,
    getAssetAuditLogs,
} from '@/lib/api/assetAudit';

/** Where the asset is distributed and who may see it */
export function useAssetAudit(assetId: string) {
    return useQuery({
        queryKey: ['asset-audit', assetId],
        queryFn: () => getAssetAudit(assetId),
    });
}

/** The history of the asset, page by page */
export function useAssetAuditLogs(
    assetId: string,
    filters: AssetAuditLogFilters
) {
    return useInfiniteQuery({
        queryKey: ['asset-audit', assetId, 'logs', filters],
        queryFn: ({pageParam}) =>
            getAssetAuditLogs(assetId, filters, pageParam),
        initialPageParam: undefined as string | undefined,
        getNextPageParam: last => last.next,
        // A log: what the user just did must show when they come back to it
        staleTime: 0,
    });
}
