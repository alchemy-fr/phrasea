import {describe, expect, it, vi} from 'vitest';
import type {PropsWithChildren, ReactElement} from 'react';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import type {EntityList} from '@/types/api';
import {createI18n} from '@/i18n';
import {ImportEntityHierarchyDialog} from './ImportEntityHierarchyDialog';

const api = vi.hoisted(() => ({
    importEntityHierarchy: vi.fn(),
    importEntityList: vi.fn(),
}));
vi.mock('@/lib/api/metadata', () => api);

const list = {id: 'l1', name: 'Geo', isHierarchy: true} as EntityList;

// Typed against the app's @types/react: the workspace holds a second copy,
// the one @tanstack/react-query resolves
const Provider = QueryClientProvider as unknown as (
    props: PropsWithChildren<{client: QueryClient}>
) => ReactElement;

describe('ImportEntityHierarchyDialog', () => {
    it('checks the CSV, then imports it in the background', async () => {
        api.importEntityHierarchy.mockResolvedValue({
            applied: 2,
            created: 1,
            rejected: [],
        });
        api.importEntityList.mockResolvedValue(undefined);
        const onOpenChange = vi.fn();
        render(
            <Provider client={new QueryClient()}>
                <I18nextProvider i18n={createI18n('en')}>
                    <ImportEntityHierarchyDialog
                        open
                        onOpenChange={onOpenChange}
                        list={list}
                    />
                </I18nextProvider>
            </Provider>
        );
        const csv = 'entity_external_id,parent_external_id\nfr,eu\n';
        fireEvent.change(screen.getByTestId('hierarchy-csv-data'), {
            target: {value: csv},
        });
        fireEvent.click(screen.getByRole('button', {name: 'Check'}));
        await waitFor(() =>
            expect(api.importEntityHierarchy).toHaveBeenCalledWith(
                'l1',
                csv,
                true
            )
        );

        fireEvent.click(await screen.findByRole('button', {name: /^import$/i}));
        await waitFor(() =>
            expect(api.importEntityList).toHaveBeenCalledWith(
                'l1',
                'hierarchy_csv',
                csv,
                {onProgress: expect.any(Function)}
            )
        );
        await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
    });
});
