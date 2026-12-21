import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {type Workflow, type Workspace, WorkflowStatus} from '@/types/api';
import {useCollectionStore} from '@/features/collections/collectionStore';
import {WorkflowsScreen} from './WorkflowsScreen';

const {nav, api} = vi.hoisted(() => ({
    nav: {
        params: new URLSearchParams(),
        replace: vi.fn(),
    },
    api: {
        getWorkflows: vi.fn(),
    },
}));

vi.mock('next/navigation', () => ({
    usePathname: () => '/admin/workflows',
    useSearchParams: () => nav.params,
    useRouter: () => ({push: vi.fn(), replace: nav.replace}),
}));

vi.mock('next/link', () => ({
    default: ({href, children, className}: any) => (
        <a href={typeof href === 'string' ? href : '#'} className={className}>
            {children}
        </a>
    ),
}));

vi.mock('@/lib/auth/AuthProvider', () => ({
    useAuth: () => ({
        status: 'authenticated',
        isAuthenticated: true,
        hasRole: () => true,
        login: vi.fn(),
        logout: vi.fn(),
    }),
    AppRole: {},
}));

vi.mock('@/lib/api/collections', async importOriginal => {
    const actual =
        await importOriginal<typeof import('@/lib/api/collections')>();

    return {
        ...actual,
        getWorkspaces: () => Promise.resolve({total: 0, items: []}),
    };
});

vi.mock('@/lib/api/misc', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/misc')>();

    return {...actual, getWorkflows: api.getWorkflows};
});

const running: Workflow = {
    id: 'w1',
    name: 'asset-ingest:ws-1',
    type: 'asset-ingest',
    status: WorkflowStatus.Started,
    number: 2,
    startedAt: '2026-03-02T10:00:00+00:00',
    workspaceId: 'ws-1',
    operationTaskId: 't-1',
    assetId: 'a1',
    assetName: 'Sunset',
    progress: {total: 8, done: 5, failed: 0, running: ['Thumbnail', 'OCR']},
};

const ended: Workflow = {
    id: 'w2',
    name: 'attributes-update:ws-1',
    type: 'attributes-update',
    status: WorkflowStatus.Success,
    startedAt: '2026-03-01T10:00:00+00:00',
    endedAt: '2026-03-01T10:01:00+00:00',
    workspaceId: 'ws-1',
};

function renderScreen() {
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });

    return render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={createI18n('en')}>
                <TooltipPrimitive.Provider>
                    <WorkflowsScreen />
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

describe('WorkflowsScreen', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        nav.params = new URLSearchParams();
        api.getWorkflows.mockResolvedValue({total: 2, items: [running, ended]});
        useCollectionStore.setState(s => ({
            workspacesById: {
                ...s.workspacesById,
                'ws-1': {id: 'ws-1', name: 'Photos'} as Workspace,
            },
        }));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('lists the runs with their workspace and the progress of the running ones', async () => {
        renderScreen();

        await waitFor(() =>
            expect(screen.getAllByTestId('workflows-row')).toHaveLength(2)
        );
        const [first, second] = screen.getAllByTestId('workflows-row');
        expect(first.textContent).toContain('Ingest #2');
        expect(first.textContent).toContain('Photos');
        expect(first.textContent).toContain('Sunset');
        const progress = screen.getByTestId('workflows-row-progress');
        expect(progress.textContent).toContain('5/8 jobs');
        expect(progress.textContent).toContain('Running: Thumbnail, OCR');
        expect(first.contains(progress)).toBe(true);
        expect(second.textContent).toContain('Attributes update');
        expect(
            second.querySelector('[data-testid="workflows-row-progress"]')
        ).toBeNull();
    });

    it('reads the filters from the URL', async () => {
        nav.params = new URLSearchParams(
            'status=failure&type=asset-ingest&workspace=ws-1&task=t-1&from=2026-01-01&sort=ended_asc'
        );
        renderScreen();

        await waitFor(() => expect(api.getWorkflows).toHaveBeenCalled());
        const [filters] = api.getWorkflows.mock.calls[0];
        expect(filters).toMatchObject({
            status: WorkflowStatus.Failure,
            type: 'asset-ingest',
            workspace: 'ws-1',
            operationTask: 't-1',
            order: {endedAt: 'asc'},
            url: undefined,
        });
        expect(new Date(filters.startedAfter).getTime()).toBe(
            new Date('2026-01-01T00:00:00').getTime()
        );
    });

    it('changes the status and keeps the other filters', async () => {
        nav.params = new URLSearchParams('task=t-1&sort=started_asc');
        renderScreen();

        fireEvent.mouseDown(await screen.findByRole('tab', {name: 'Failure'}));

        expect(nav.replace).toHaveBeenCalledWith(
            '/admin/workflows?status=failure&task=t-1&sort=started_asc',
            {scroll: false}
        );
    });

    it('filters on a task, removable, that leads back to the task', async () => {
        nav.params = new URLSearchParams('task=t-1&status=started');
        renderScreen();

        const chip = await screen.findByTestId('workflows-task-filter');
        expect(chip.querySelector('a')?.getAttribute('href')).toBe(
            '/admin/tasks/t-1'
        );
        fireEvent.click(within(chip).getByRole('button', {name: 'Remove'}));

        expect(nav.replace).toHaveBeenCalledWith(
            '/admin/workflows?status=started',
            {scroll: false}
        );
    });

    it('clears the filters', async () => {
        nav.params = new URLSearchParams('type=asset-ingest');
        renderScreen();

        fireEvent.click(await screen.findByTestId('workflows-clear-filters'));

        expect(nav.replace).toHaveBeenCalledWith('/admin/workflows', {
            scroll: false,
        });
    });

    it('refreshes itself while a run is started', async () => {
        vi.useFakeTimers({shouldAdvanceTime: true});
        renderScreen();

        await waitFor(() => expect(api.getWorkflows).toHaveBeenCalledTimes(1));
        await act(() => vi.advanceTimersByTimeAsync(5000));

        expect(api.getWorkflows).toHaveBeenCalledTimes(2);
    });

    it('does not refresh itself once every run is over', async () => {
        vi.useFakeTimers({shouldAdvanceTime: true});
        api.getWorkflows.mockResolvedValue({total: 1, items: [ended]});
        renderScreen();

        await waitFor(() => expect(api.getWorkflows).toHaveBeenCalledTimes(1));
        await act(() => vi.advanceTimersByTimeAsync(10000));

        expect(api.getWorkflows).toHaveBeenCalledTimes(1);
    });

    it('refreshes itself on the started runs, even without any yet', async () => {
        vi.useFakeTimers({shouldAdvanceTime: true});
        nav.params = new URLSearchParams('status=started');
        api.getWorkflows.mockResolvedValue({total: 0, items: []});
        renderScreen();

        await waitFor(() => expect(api.getWorkflows).toHaveBeenCalledTimes(1));
        await act(() => vi.advanceTimersByTimeAsync(5000));

        expect(api.getWorkflows).toHaveBeenCalledTimes(2);
    });
});
