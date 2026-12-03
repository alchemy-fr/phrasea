import {beforeEach, describe, expect, it, vi} from 'vitest';
import {cleanup, fireEvent, render, screen} from '@testing-library/react';
import type {ReactNode} from 'react';
import {I18nextProvider} from 'react-i18next';
import {
    type InfiniteData,
    QueryClient,
    QueryClientProvider,
} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import type {Collection, Page} from '@/types/api';
import {
    PermanentlyDeleteCollectionDialog,
    RestoreCollectionDialog,
} from '../CollectionDialogs';
import {
    CollectionMenuItems,
    collectionSearchQueryKey,
    patchCollectionSearchResults,
} from './CollectionMenu';

const {openModal} = vi.hoisted(() => ({openModal: vi.fn()}));

vi.mock('next/navigation', () => ({
    useRouter: () => ({push: vi.fn()}),
}));
vi.mock('@/lib/auth/AuthProvider', () => ({
    useAuth: () => ({isAuthenticated: true}),
}));
vi.mock('@alchemy/ui/modals/ModalProvider', () => ({
    useModals: () => ({openModal}),
}));
vi.mock('@/features/saved-searches/usePinAsSavedSearch', () => ({
    usePinAsSavedSearch: () => vi.fn(),
}));
vi.mock('@/features/upload/UploadDialog', () => ({UploadDialog: () => null}));
vi.mock('@/features/import/ImportAssetsDialog', () => ({
    ImportAssetsDialog: () => null,
}));
vi.mock('../CreateCollectionDialog', () => ({
    CreateCollectionDialog: () => null,
}));

function Item({
    children,
    onSelect,
    variant: _variant,
    ...props
}: {
    children: ReactNode;
    onSelect?: () => void;
    variant?: string;
}) {
    return (
        <button type="button" onClick={onSelect} {...props}>
            {children}
        </button>
    );
}

function Sep() {
    return <hr />;
}

function collection(
    deleted: boolean,
    capabilities: Partial<Collection['capabilities']> = {delete: true}
): Collection {
    return {
        id: 'c1',
        name: 'Col',
        displayName: 'Col',
        workspace: {id: 'w1'},
        deleted,
        capabilities: {
            createAsset: false,
            createCollection: false,
            edit: false,
            ...capabilities,
        },
    } as unknown as Collection;
}

function renderMenu(c: Collection, queryClient = new QueryClient()) {
    render(
        <I18nextProvider i18n={createI18n('en')}>
            <QueryClientProvider client={queryClient}>
                <CollectionMenuItems
                    collection={c}
                    workspaceId="w1"
                    Item={Item as any}
                    Sep={Sep as any}
                />
            </QueryClientProvider>
        </I18nextProvider>
    );
}

const item = (name: string) =>
    screen.queryByRole('button', {name: new RegExp(`^${name}$`)});

describe('CollectionMenuItems', () => {
    beforeEach(() => {
        openModal.mockReset();
    });

    it('offers to move a collection to the trash', () => {
        renderMenu(collection(false));
        expect(item('Delete')).not.toBeNull();
        expect(item('Restore')).toBeNull();
        expect(item('Delete permanently')).toBeNull();
    });

    it('offers to restore or permanently delete a deleted collection', () => {
        renderMenu(collection(true));
        expect(item('Delete')).toBeNull();
        expect(item('Restore')).not.toBeNull();
        expect(item('Delete permanently')).toBe(
            screen.getByTestId('collection-delete-permanently')
        );

        fireEvent.click(item('Restore')!);
        expect(openModal).toHaveBeenLastCalledWith(
            RestoreCollectionDialog,
            expect.objectContaining({collection: expect.anything()})
        );
        fireEvent.click(screen.getByTestId('collection-delete-permanently'));
        expect(openModal).toHaveBeenLastCalledWith(
            PermanentlyDeleteCollectionDialog,
            expect.objectContaining({collection: expect.anything()})
        );
    });

    it('offers none of them without the delete capability', () => {
        for (const deleted of [false, true]) {
            renderMenu(collection(deleted, {delete: false}));
            expect(item('Delete')).toBeNull();
            expect(item('Restore')).toBeNull();
            expect(item('Delete permanently')).toBeNull();
            cleanup();
        }
    });

    it('updates the cached search results once the dialog is done', () => {
        const queryClient = new QueryClient();
        const key = [...collectionSearchQueryKey, 'col in:all'];
        queryClient.setQueryData<InfiniteData<Page<Collection>>>(key, {
            pages: [{total: 1, items: [collection(true)]}],
            pageParams: [undefined],
        });
        renderMenu(collection(true), queryClient);

        fireEvent.click(item('Restore')!);
        openModal.mock.lastCall![1].onRestored();
        expect(
            queryClient.getQueryData<InfiniteData<Page<Collection>>>(key)!
                .pages[0].items[0].deleted
        ).toBe(false);
        expect(queryClient.getQueryState(key)!.isInvalidated).toBe(true);

        fireEvent.click(screen.getByTestId('collection-delete-permanently'));
        openModal.mock.lastCall![1].onDeleted();
        expect(
            queryClient.getQueryData<InfiniteData<Page<Collection>>>(key)!
                .pages[0]
        ).toEqual({total: 0, items: []});
    });
});

describe('patchCollectionSearchResults', () => {
    it('leaves the pages without the collection untouched', () => {
        const queryClient = new QueryClient();
        const key = [...collectionSearchQueryKey, 'other'];
        const page = {total: 1, items: [{id: 'c2'} as Collection]};
        queryClient.setQueryData<InfiniteData<Page<Collection>>>(key, {
            pages: [page],
            pageParams: [undefined],
        });
        patchCollectionSearchResults(queryClient, 'c1', null);
        expect(
            queryClient.getQueryData<InfiniteData<Page<Collection>>>(key)!
                .pages[0]
        ).toBe(page);
    });
});
