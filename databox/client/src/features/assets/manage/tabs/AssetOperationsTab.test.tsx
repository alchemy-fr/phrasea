import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {AssetTabProps} from '../types';
import {AssetOperationsTab} from './AssetOperationsTab';

const mocks = vi.hoisted(() => ({
    back: vi.fn(),
    openModal: vi.fn(),
    deleteAssets: vi.fn(),
    success: vi.fn(),
}));
vi.mock('next/navigation', () => ({
    useRouter: () => ({back: mocks.back}),
}));
vi.mock('@alchemy/ui/modals/ModalProvider', () => ({
    useModals: () => ({openModal: mocks.openModal}),
}));
vi.mock('sonner', () => ({toast: {success: mocks.success}}));
vi.mock('@/components/chips', () => ({
    CollectionChip: () => null,
    WorkspaceChip: () => null,
}));
vi.mock('@/lib/api/assets', () => ({
    deleteAssets: mocks.deleteAssets,
    deleteAssetShortcut: vi.fn(),
    restoreAssets: vi.fn(),
}));
vi.mock('@/lib/analytics/events', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/analytics/events')>()),
    track: vi.fn(),
}));

async function confirmDeletion(deleted: boolean, buttonName: string) {
    const asset = {
        id: 'a',
        name: 'Asset',
        deleted,
        workspace: {id: 'ws'},
        capabilities: {delete: true},
    } as unknown as AssetTabProps['asset'];
    render(
        <QueryClientProvider client={new QueryClient()}>
            <I18nextProvider i18n={createI18n('en')}>
                <AssetOperationsTab asset={asset} refresh={vi.fn()} />
            </I18nextProvider>
        </QueryClientProvider>
    );
    fireEvent.click(screen.getByRole('button', {name: buttonName}));
    await mocks.openModal.mock.calls[0][1].onConfirm();
}

describe('AssetOperationsTab', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('announces that the asset is in the trash', async () => {
        await confirmDeletion(false, 'Delete');

        expect(mocks.deleteAssets).toHaveBeenCalledWith(['a'], {
            hardDelete: false,
        });
        expect(mocks.success).toHaveBeenCalledWith('1 asset moved to trash');
    });

    it('announces the permanent deletion of a trashed asset', async () => {
        await confirmDeletion(true, 'Delete permanently');

        expect(mocks.deleteAssets).toHaveBeenCalledWith(['a'], {
            hardDelete: true,
        });
        expect(mocks.success).toHaveBeenCalledWith(
            '1 asset permanently deleted'
        );
    });
});
