'use client';

import {useCallback, useEffect, useRef} from 'react';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {type OperationTask, OperationTaskStatus} from '@/types/api';
import {getOperationTask} from '@/lib/api/misc';
import {useChannelEvent, useRealtime} from '@/lib/realtime/RealtimeProvider';
import {operationTaskChannel} from '@/lib/realtime/channels';
import {
    RUNNING_POLL_MS,
    RUNNING_POLL_REALTIME_MS,
} from '@/lib/realtime/polling';

export const listQueryKey = ['operation-tasks'];

export const operationTaskQueryKey = (id: string) => ['operation-task', id];

/**
 * The API sends at most one progress event per second and per task: reading
 * the task a second after an event also sees the changes whose event was
 * dropped, and a burst of events does not keep cancelling the current read.
 */
export const PROGRESS_REFETCH_DELAY_MS = 1_000;

export function isCancellable(task: OperationTask): boolean {
    return [
        OperationTaskStatus.Pending,
        OperationTaskStatus.InProgress,
    ].includes(task.status);
}

/**
 * A task, read again on the signals of its realtime channel while it is pending
 * or in progress, and periodically in case an event is missed.
 */
export function useOperationTask(id: string) {
    const queryClient = useQueryClient();
    const {enabled: realtimeEnabled} = useRealtime();
    const pollInterval = realtimeEnabled
        ? RUNNING_POLL_REALTIME_MS
        : RUNNING_POLL_MS;

    const query = useQuery({
        queryKey: operationTaskQueryKey(id),
        queryFn: () => getOperationTask(id),
        refetchInterval: q =>
            q.state.data && isCancellable(q.state.data) ? pollInterval : false,
    });
    const running = !!query.data && isCancellable(query.data);

    const reload = useCallback(() => {
        void queryClient.invalidateQueries({
            queryKey: operationTaskQueryKey(id),
            exact: true,
        });
    }, [queryClient, id]);

    const onStatus = useCallback(() => {
        reload();
        void queryClient.invalidateQueries({queryKey: listQueryKey});
    }, [reload, queryClient]);

    const progressTimer = useRef<ReturnType<typeof setTimeout> | undefined>(
        undefined
    );
    const onProgress = useCallback(() => {
        if (progressTimer.current) {
            return;
        }
        progressTimer.current = setTimeout(() => {
            progressTimer.current = undefined;
            reload();
        }, PROGRESS_REFETCH_DELAY_MS);
    }, [reload]);
    useEffect(
        () => () => {
            clearTimeout(progressTimer.current);
            progressTimer.current = undefined;
        },
        []
    );

    const channel = running ? operationTaskChannel(id) : undefined;
    useChannelEvent(channel, 'status', onStatus);
    useChannelEvent(channel, 'progress', onProgress);
    // A change made before the subscription, or during a network outage, sent no event
    useChannelEvent(channel, 'pusher:subscription_succeeded', reload);

    return query;
}
