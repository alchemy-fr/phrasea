import {beforeEach, describe, expect, it, vi} from 'vitest';
import {render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import {type OperationTask, OperationTaskStatus} from '@/types/api';
import {OperationTasksScreen} from './OperationTasksScreen';

const {params, api} = vi.hoisted(() => ({
    params: {path: undefined as string[] | undefined},
    api: {getOperationTasks: vi.fn()},
}));

vi.mock('next/navigation', () => ({
    useParams: () => params,
    usePathname: () => '/admin/tasks',
    useRouter: () => ({push: vi.fn(), replace: vi.fn()}),
}));

vi.mock('@/lib/auth/RequireAuth', () => ({
    RequireAuth: ({children}: {children: React.ReactNode}) => children,
}));

vi.mock('@/lib/auth/AuthProvider', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/auth/AuthProvider')>()),
    useAuth: () => ({hasRole: () => true}),
}));

vi.mock('@/lib/api/misc', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/misc')>()),
    ...api,
}));

const task: OperationTask = {
    id: 't-1',
    task: 'copy_attribute_values',
    payload: {sourceDefinitionId: 'a', targetDefinitionId: 'b'},
    owner: 'admin',
    status: OperationTaskStatus.Completed,
    createdAt: '2026-03-01T10:00:00+00:00',
};

function renderScreen(path?: string[]) {
    params.path = path;

    return render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={createI18n('en')}>
                <OperationTasksScreen />
            </I18nextProvider>
        </QueryClientProvider>
    );
}

describe('OperationTasksScreen', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.getOperationTasks.mockResolvedValue({total: 1, items: [task]});
    });

    it('names the copy of attribute values in the history', async () => {
        renderScreen();

        expect((await screen.findByTestId('task-row')).textContent).toContain(
            'Copy attribute values'
        );
    });

    it('does not offer the copy of attribute values in the catalog', () => {
        renderScreen(['new']);

        expect(screen.getByText('Index assets')).toBeTruthy();
        expect(screen.queryByText('Copy attribute values')).toBeNull();
    });

    it('offers the check of attribute values in the catalog', () => {
        renderScreen(['new']);

        expect(screen.getByText('Check attribute values')).toBeTruthy();
    });

    it('has no form for the copy of attribute values', () => {
        renderScreen(['new', 'copy_attribute_values']);

        expect(screen.getByText('Task not found')).toBeTruthy();
    });
});
