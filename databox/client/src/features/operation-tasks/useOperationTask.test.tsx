import type {PropsWithChildren} from 'react';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {act, cleanup, renderHook} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {type OperationTask, OperationTaskStatus} from '@/types/api';
import {useOperationTask} from './useOperationTask';

const realtime = vi.hoisted(() => ({
    enabled: true,
    channels: {} as Record<string, string | undefined>,
    handlers: {} as Record<string, (data: unknown) => void>,
}));

vi.mock('@/lib/realtime/RealtimeProvider', () => ({
    useRealtime: () => ({enabled: realtime.enabled}),
    useChannelEvent: (
        channel: string | undefined,
        event: string,
        callback: (data: unknown) => void
    ) => {
        realtime.channels[event] = channel;
        realtime.handlers[event] = callback;
    },
}));

const api = vi.hoisted(() => ({getOperationTask: vi.fn()}));

vi.mock('@/lib/api/misc', () => api);

const runningTask: OperationTask = {
    id: 't-1',
    task: 'index_assets',
    payload: {},
    owner: 'admin',
    status: OperationTaskStatus.InProgress,
    progression: 40,
    createdAt: '2026-03-01T10:00:00+00:00',
};

const completedTask: OperationTask = {
    ...runningTask,
    status: OperationTaskStatus.Completed,
    progression: 100,
};

/** Lets the timers run and the pending requests settle */
async function advance(ms: number) {
    await act(() => vi.advanceTimersByTimeAsync(ms));
}

/** An event received on the channel of the task, if subscribed */
function emit(event: string) {
    if (realtime.channels[event] !== 'private-task-t-1') {
        throw new Error(`Not subscribed to "${event}"`);
    }
    act(() => realtime.handlers[event]({}));
}

let queryClient: QueryClient;

function renderTask() {
    queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });
    const wrapper = ({children}: PropsWithChildren) => (
        <QueryClientProvider client={queryClient}>
            {children}
        </QueryClientProvider>
    );

    return renderHook(() => useOperationTask('t-1'), {wrapper});
}

describe('useOperationTask', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        realtime.enabled = true;
        realtime.channels = {};
        realtime.handlers = {};
        api.getOperationTask.mockReset();
        api.getOperationTask.mockResolvedValue(runningTask);
    });

    afterEach(() => {
        cleanup();
        queryClient.clear();
        vi.useRealTimers();
    });

    it('reads the task and the list again on a status event', async () => {
        renderTask();
        await advance(0);
        expect(api.getOperationTask).toHaveBeenCalledTimes(1);
        const invalidate = vi.spyOn(queryClient, 'invalidateQueries');

        emit('status');
        await advance(0);

        expect(api.getOperationTask).toHaveBeenCalledTimes(2);
        expect(invalidate).toHaveBeenCalledWith({
            queryKey: ['operation-tasks'],
        });
    });

    it('reads the task once, a second after a burst of progress events', async () => {
        renderTask();
        await advance(0);

        for (let i = 0; i < 5; i++) {
            emit('progress');
            await advance(100);
        }
        expect(api.getOperationTask).toHaveBeenCalledTimes(1);

        await advance(500);
        expect(api.getOperationTask).toHaveBeenCalledTimes(2);

        await advance(5_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(2);
    });

    it('reads the task again once subscribed', async () => {
        renderTask();
        await advance(0);

        emit('pusher:subscription_succeeded');
        await advance(0);

        expect(api.getOperationTask).toHaveBeenCalledTimes(2);
    });

    it('reads the task every 30 seconds with realtime', async () => {
        renderTask();
        await advance(0);

        await advance(29_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(1);

        await advance(1_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(2);
    });

    it('reads the task every 3 seconds without realtime', async () => {
        realtime.enabled = false;
        renderTask();
        await advance(0);

        await advance(3_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(2);

        await advance(3_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(3);
    });

    it('reads nothing more once the task is over', async () => {
        renderTask();
        await advance(0);
        expect(realtime.channels.status).toBe('private-task-t-1');

        api.getOperationTask.mockResolvedValue(completedTask);
        emit('status');
        await advance(0);
        expect(api.getOperationTask).toHaveBeenCalledTimes(2);

        expect(realtime.channels.status).toBeUndefined();
        expect(realtime.channels.progress).toBeUndefined();
        await advance(60_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(2);
    });

    it('does not follow a task already over', async () => {
        api.getOperationTask.mockResolvedValue(completedTask);
        renderTask();
        await advance(0);

        expect(realtime.channels.status).toBeUndefined();
        await advance(60_000);
        expect(api.getOperationTask).toHaveBeenCalledTimes(1);
    });

    it('reads nothing more once unmounted', async () => {
        const {unmount} = renderTask();
        await advance(0);

        emit('progress');
        unmount();
        await advance(60_000);

        expect(api.getOperationTask).toHaveBeenCalledTimes(1);
    });
});
