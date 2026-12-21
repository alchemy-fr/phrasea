import {beforeEach, describe, expect, it, vi} from 'vitest';
import {render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {type OperationTask, OperationTaskStatus} from '@/types/api';
import {TaskDetails} from './OperationTasksScreen';

const {api} = vi.hoisted(() => ({
    api: {
        getOperationTask: vi.fn(),
    },
}));

vi.mock('next/navigation', () => ({
    useParams: () => ({}),
    usePathname: () => '/admin/tasks/t-1',
    useRouter: () => ({push: vi.fn(), replace: vi.fn()}),
}));

vi.mock('next/link', () => ({
    default: ({href, children, className, ...props}: any) => (
        <a
            href={typeof href === 'string' ? href : '#'}
            className={className}
            data-testid={props['data-testid']}
        >
            {children}
        </a>
    ),
}));

vi.mock('@alchemy/ui/ui/confirm', () => ({
    useConfirm: () => vi.fn(),
}));

vi.mock('@/lib/api/misc', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/misc')>();

    return {...actual, getOperationTask: api.getOperationTask};
});

const task: OperationTask = {
    id: 't-1',
    task: 'ingest_workspace_assets',
    payload: {workspaceId: 'ws-1'},
    owner: 'admin',
    status: OperationTaskStatus.InProgress,
    progression: 40,
    createdAt: '2026-03-01T10:00:00+00:00',
};

function renderDetails() {
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });

    return render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={createI18n('en')}>
                <TooltipPrimitive.Provider>
                    <TaskDetails id="t-1" types={[]} />
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

describe('TaskDetails', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('opens the workflows of the task by status', async () => {
        api.getOperationTask.mockResolvedValue({
            ...task,
            workflowCounts: {
                started: 3,
                success: 120,
                failure: 2,
                cancelled: 0,
            },
        });
        renderDetails();

        await screen.findByTestId('task-workflows');
        const started = screen.getByTestId('task-workflows-started');
        expect(started.textContent).toContain('3');
        expect(started.getAttribute('href')).toBe(
            '/admin/workflows?status=started&task=t-1'
        );
        const failure = screen.getByTestId('task-workflows-failure');
        expect(failure.textContent).toContain('2');
        expect(failure.getAttribute('href')).toBe(
            '/admin/workflows?status=failure&task=t-1'
        );
        expect(
            screen.getByTestId('task-workflows-success').textContent
        ).toContain('120');
        expect(
            screen.getByTestId('task-workflows-cancelled').textContent
        ).toContain('0');
        expect(
            screen.getByTestId('task-workflows-all').getAttribute('href')
        ).toBe('/admin/workflows?task=t-1');
    });

    it('has no workflow summary without counts', async () => {
        api.getOperationTask.mockResolvedValue({...task, task: 'index_assets'});
        renderDetails();

        await screen.findByText('index_assets');
        expect(screen.queryByTestId('task-workflows')).toBeNull();
    });
});
