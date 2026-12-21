import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {ApiFile, Asset, AssetFileVersion} from '@/types/api';
import {SaveAsDialog} from './SaveAsDialog';

// Radix measures the checkboxes and radios
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;

const mocks = vi.hoisted(() => ({
    patchAsset: vi.fn(),
    restoreAttributes: vi.fn(),
    success: vi.fn(),
    error: vi.fn(),
}));
vi.mock('@/lib/api/assets', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/assets')>()),
    patchAsset: mocks.patchAsset,
}));
vi.mock('@/lib/api/attributeVersions', () => ({
    restoreAttributes: mocks.restoreAttributes,
}));
vi.mock('@/components/form/CollectionTreePicker', () => ({
    CollectionTreePicker: () => null,
}));
vi.mock('@/components/form/selects', () => ({
    RenditionDefinitionSelect: () => null,
}));
vi.mock('@/lib/analytics/events', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/analytics/events')>()),
    track: vi.fn(),
}));
vi.mock('sonner', () => ({
    toast: {success: mocks.success, error: mocks.error},
}));

const file = {id: 'f-old', type: 'image/jpeg'} as unknown as ApiFile;
const fileVersion = {
    id: 'fv1',
    file,
    name: 'v1',
    createdAt: '2026-03-01T10:00:00+00:00',
} as unknown as AssetFileVersion;

function asset(attributeHistory: boolean): Asset {
    return {
        id: 'a1',
        name: 'Asset',
        workspace: {id: 'ws'},
        capabilities: {edit: true, attributeHistory},
    } as unknown as Asset;
}

const summary = {
    assets: 1,
    changes: 2,
    conflicts: 0,
    notEditable: 0,
    unchanged: 1,
    unavailable: 0,
    next: null,
    truncated: false,
};

function renderDialog(a: Asset, withVersion = true) {
    act(() => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <I18nextProvider i18n={createI18n('en')}>
                    <SaveAsDialog
                        open
                        onOpenChange={() => undefined}
                        asset={a}
                        file={file}
                        fileVersion={withVersion ? fileVersion : undefined}
                    />
                </I18nextProvider>
            </QueryClientProvider>
        );
    });
    fireEvent.click(
        screen.getByRole('radio', {name: 'Replace source file of this asset'})
    );
}

describe('SaveAsDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.patchAsset.mockResolvedValue({id: 'a1'});
    });

    it('replaces the source file without the attributes by default', async () => {
        renderDialog(asset(true));
        expect(screen.getByTestId('save-as-restore-attributes')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', {name: 'Save'}));

        await waitFor(() =>
            expect(mocks.patchAsset).toHaveBeenCalledWith('a1', {
                sourceFileId: 'f-old',
            })
        );
        expect(mocks.restoreAttributes).not.toHaveBeenCalled();
    });

    it('also restores the attributes of the date of the version', async () => {
        mocks.restoreAttributes.mockResolvedValue(summary);
        renderDialog(asset(true));

        fireEvent.click(screen.getByTestId('save-as-restore-attributes'));
        await waitFor(() =>
            expect(screen.getByTestId('attribute-restore-summary')).toBeTruthy()
        );
        expect(mocks.restoreAttributes).toHaveBeenCalledWith({
            date: '2026-03-01T10:00:00+00:00',
            assets: ['a1'],
            dryRun: true,
        });

        fireEvent.click(screen.getByRole('button', {name: 'Save'}));

        await waitFor(() =>
            expect(mocks.restoreAttributes).toHaveBeenLastCalledWith({
                date: '2026-03-01T10:00:00+00:00',
                assets: ['a1'],
            })
        );
        expect(mocks.patchAsset).toHaveBeenCalled();
        expect(mocks.patchAsset.mock.invocationCallOrder[0]).toBeLessThan(
            mocks.restoreAttributes.mock.invocationCallOrder[1]
        );
    });

    it('says when the file was replaced but not the attributes', async () => {
        mocks.restoreAttributes
            .mockResolvedValueOnce(summary)
            .mockRejectedValueOnce(new Error('boom'));
        renderDialog(asset(true));
        fireEvent.click(screen.getByTestId('save-as-restore-attributes'));
        await waitFor(() =>
            expect(screen.getByTestId('attribute-restore-summary')).toBeTruthy()
        );

        fireEvent.click(screen.getByRole('button', {name: 'Save'}));

        await waitFor(() =>
            expect(mocks.error).toHaveBeenCalledWith(
                'The source file was replaced, but not the attributes.'
            )
        );
        expect(mocks.success).toHaveBeenCalledWith('Source file replaced');
    });

    it('does not offer the attributes without their history', () => {
        renderDialog(asset(false));
        expect(screen.queryByTestId('save-as-restore-attributes')).toBeNull();
    });

    it('does not offer the attributes for a file that is not a version', () => {
        renderDialog(asset(true), false);
        expect(screen.queryByTestId('save-as-restore-attributes')).toBeNull();
    });
});
