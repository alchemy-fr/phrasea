'use client';

import {useQuery} from '@tanstack/react-query';
import {runIntegrationAction} from '@/lib/api/integrations';

export type FaceDetectionStatus = {pending: boolean};

/**
 * Polling interval while a detection is pending, in case the realtime event
 * announcing its end is missed.
 */
const PENDING_REFETCH_INTERVAL = 5000;

export function faceDetectionStatusKey(integrationId: string, assetId: string) {
    return ['face-detection-status', integrationId, assetId];
}

/**
 * Whether a face detection requested on the asset is waiting to run (held by
 * the server until the worker has handled it, for every user of the asset).
 */
export function useFaceDetectionStatus(
    integrationId: string,
    assetId: string,
    enabled: boolean
): boolean {
    const {data} = useQuery({
        queryKey: faceDetectionStatusKey(integrationId, assetId),
        queryFn: (): Promise<FaceDetectionStatus> =>
            runIntegrationAction(integrationId, 'status', {assetId}),
        enabled,
        select: (r: FaceDetectionStatus | undefined) => r?.pending === true,
        refetchInterval: q =>
            q.state.data?.pending ? PENDING_REFETCH_INTERVAL : false,
    });

    return data ?? false;
}
