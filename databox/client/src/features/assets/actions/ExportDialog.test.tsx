import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import type {Asset, Workspace} from '@/types/api';
import {ApiError} from '@/lib/api/http';
import {ExportDialog} from './ExportDialog';

const {misc, collections, utils} = vi.hoisted(() => ({
    misc: {
        getRenditionDefinitions: vi.fn(),
        exportAssets: vi.fn(),
    },
    collections: {
        getWorkspace: vi.fn(),
        getWorkspaces: vi.fn(),
        signWorkspaceTerms: vi.fn(),
    },
    utils: {downloadUrl: vi.fn()},
}));

vi.mock('@/lib/api/misc', async importOriginal => ({
    ...(await importOriginal<object>()),
    ...misc,
}));
vi.mock('@/lib/api/collections', async importOriginal => ({
    ...(await importOriginal<object>()),
    ...collections,
}));
vi.mock('@alchemy/ui/utils/misc', async importOriginal => ({
    ...(await importOriginal<object>()),
    ...utils,
}));

// Used by the Radix checkbox, missing from jsdom
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;

function workspace(id: string, signed: boolean | null): Workspace {
    return {
        id,
        name: `Workspace ${id}`,
        terms:
            signed === null
                ? null
                : {text: `Terms of ${id}`, version: 3, signed},
    } as unknown as Workspace;
}

function asset(id: string, workspaceId: string): Asset {
    return {id, workspace: {id: workspaceId}} as unknown as Asset;
}

function renderDialog(assets: Asset[]) {
    const resolve = vi.fn();
    act(() => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <I18nextProvider i18n={createI18n('en')}>
                    <ExportDialog
                        open
                        onOpenChange={() => undefined}
                        resolve={resolve}
                        assets={assets}
                    />
                </I18nextProvider>
            </QueryClientProvider>
        );
    });

    return {resolve};
}

describe('ExportDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        misc.getRenditionDefinitions.mockResolvedValue({
            items: [
                {
                    id: 'rd1',
                    name: 'Preview',
                    workspace: {id: 'a', name: 'Workspace a'},
                },
            ],
        });
        misc.exportAssets.mockResolvedValue({id: 'e1'});
        collections.getWorkspaces.mockResolvedValue({items: []});
        collections.signWorkspaceTerms.mockResolvedValue({});
    });

    it('signs the unsigned terms before exporting', async () => {
        collections.getWorkspace.mockImplementation((id: string) =>
            Promise.resolve(workspace(id, id === 'b'))
        );
        const {resolve} = renderDialog([asset('1', 'a'), asset('2', 'b')]);

        await screen.findByText('Terms of a');
        // Signed already: nothing to accept
        expect(screen.queryByText('Terms of b')).toBeNull();

        fireEvent.click(screen.getByRole('checkbox', {name: 'Preview'}));
        const submit = screen.getByRole('button', {name: 'Export'});
        expect(submit).toHaveProperty('disabled', true);

        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'I have read and accept the Terms & Conditions (version 3)',
            })
        );
        expect(submit).toHaveProperty('disabled', false);
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalledWith(['rd1']));
        expect(collections.signWorkspaceTerms).toHaveBeenCalledTimes(1);
        expect(collections.signWorkspaceTerms).toHaveBeenCalledWith('a');
        expect(
            collections.signWorkspaceTerms.mock.invocationCallOrder[0]
        ).toBeLessThan(misc.exportAssets.mock.invocationCallOrder[0]);
    });

    it('exports right away without terms', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([asset('1', 'a')]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(screen.queryByTestId('export-terms')).toBeNull();
        expect(collections.signWorkspaceTerms).not.toHaveBeenCalled();
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1'],
            renditions: ['rd1'],
        });
        expect(screen.queryByTestId('export-ignore-roi')).toBeNull();
    });

    it('exports basket items with their clips', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([
            {
                ...asset('1', 'a'),
                basketItemId: 'item-1',
                basketClip: {timeRanges: [{s: 1, e: 2}]},
            },
            {...asset('1', 'a'), basketItemId: 'item-2'},
        ]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        expect(screen.getByTestId('export-ignore-roi')).toBeTruthy();
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            basketAssets: ['item-1', 'item-2'],
            renditions: ['rd1'],
        });
    });

    it('exports the assets when some are not basket items', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([
            {
                ...asset('1', 'a'),
                basketItemId: 'item-1',
                basketClip: {timeRanges: [{s: 1, e: 2}]},
            },
            asset('2', 'a'),
        ]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        // Exported as assets: the extracts do not apply
        expect(screen.queryByTestId('export-ignore-roi')).toBeNull();
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1', '2'],
            renditions: ['rd1'],
        });
    });

    it('leaves out the definitions hidden on the exported asset', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        renderDialog([asset('1', 'a')]);

        await screen.findByRole('checkbox', {name: 'Preview'});
        expect(misc.getRenditionDefinitions).toHaveBeenCalledWith({
            workspaceIds: ['a'],
            assetIds: ['1'],
            limit: 100,
        });
    });

    it('leaves out the definitions hidden on every exported asset', async () => {
        collections.getWorkspace.mockImplementation((id: string) =>
            Promise.resolve(workspace(id, null))
        );
        renderDialog([asset('1', 'a'), asset('2', 'a'), asset('3', 'b')]);

        await screen.findByRole('checkbox', {name: 'Preview'});
        expect(misc.getRenditionDefinitions).toHaveBeenCalledTimes(1);
        expect(misc.getRenditionDefinitions).toHaveBeenCalledWith({
            workspaceIds: ['a', 'b'],
            assetIds: ['1', '2', '3'],
            limit: 100,
        });
    });

    it('counts the asset of several basket items once', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        renderDialog([
            {...asset('1', 'a'), basketItemId: 'item-1'},
            {...asset('1', 'a'), basketItemId: 'item-2'},
        ]);

        await screen.findByRole('checkbox', {name: 'Preview'});
        expect(misc.getRenditionDefinitions).toHaveBeenCalledWith({
            workspaceIds: ['a'],
            assetIds: ['1'],
            limit: 100,
        });
    });

    it('merges the definitions of the chunks of assets', async () => {
        collections.getWorkspace.mockImplementation((id: string) =>
            Promise.resolve(workspace(id, null))
        );
        const def = (id: string, name: string, priority: number) => ({
            id,
            name,
            priority,
            workspace: {id: 'a', name: 'Workspace a'},
        });
        misc.getRenditionDefinitions.mockImplementation(
            ({assetIds}: {assetIds: string[]}) =>
                Promise.resolve({
                    items: assetIds.includes('0')
                        ? [def('rd2', 'Thumbnail', 0), def('rd1', 'Main', 5)]
                        : [def('rd3', 'Original', 0), def('rd1', 'Main', 5)],
                })
        );
        // 50 assets of "a", then 10 of "b"
        renderDialog(
            Array.from({length: 60}, (_, i) =>
                asset(String(i), i < 50 ? 'a' : 'b')
            )
        );

        await screen.findByRole('checkbox', {name: 'Original'});
        expect(misc.getRenditionDefinitions).toHaveBeenCalledTimes(2);
        expect(misc.getRenditionDefinitions).toHaveBeenCalledWith({
            workspaceIds: ['a'],
            assetIds: Array.from({length: 50}, (_, i) => String(i)),
            limit: 100,
        });
        expect(misc.getRenditionDefinitions).toHaveBeenCalledWith({
            workspaceIds: ['b'],
            assetIds: Array.from({length: 10}, (_, i) => String(50 + i)),
            limit: 100,
        });
        // Each definition once, in the order of the API
        expect(
            screen
                .getAllByRole('checkbox')
                .filter(c => !c.dataset.testid)
                .map(c => c.closest('label')?.textContent)
        ).toEqual(['Main', 'Original', 'Thumbnail']);
    });

    it('exports the whole files when asked', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([
            {...asset('1', 'a'), roi: {crop: {x: 0, y: 0, w: 0.5, h: 0.5}}},
        ]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        const ignore = screen.getByTestId('export-ignore-roi');
        expect(ignore.getAttribute('aria-checked')).toBe('false');
        fireEvent.click(ignore);
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1'],
            renditions: ['rd1'],
            ignoreRoi: true,
        });
    });

    it('applies the regions of interest by default', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([
            {...asset('1', 'a'), roi: {crop: {x: 0, y: 0, w: 0.5, h: 0.5}}},
        ]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        expect(screen.getByTestId('export-ignore-roi')).toBeTruthy();
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1'],
            renditions: ['rd1'],
        });
    });
    it('hides the file naming until asked', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        renderDialog([asset('1', 'a')]);

        await screen.findByRole('checkbox', {name: 'Preview'});
        expect(screen.queryByTestId('export-file-name')).toBeNull();
        const customize = screen.getByTestId('export-customize-file-name');
        fireEvent.click(customize);
        expect(screen.getByTestId('export-file-name')).toBeTruthy();
        fireEvent.click(customize);
        expect(screen.queryByTestId('export-file-name')).toBeNull();
    });

    it('does not send the file naming once unticked', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([asset('1', 'a')]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        const customize = screen.getByTestId('export-customize-file-name');
        fireEvent.click(customize);
        fireEvent.change(screen.getByTestId('export-file-name'), {
            target: {value: '{assetId}.{ext}'},
        });
        fireEvent.click(customize);
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1'],
            renditions: ['rd1'],
        });
    });

    it('sends the file naming typed', async () => {
        collections.getWorkspace.mockResolvedValue({
            ...workspace('a', null),
            exportFileNameTemplate: '{rendition}/{title}.{ext}',
        });
        const {resolve} = renderDialog([asset('1', 'a')]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        fireEvent.click(screen.getByTestId('export-customize-file-name'));
        const input = screen.getByTestId('export-file-name');
        // The naming of the workspace, applied when left empty
        await waitFor(() =>
            expect(input.getAttribute('placeholder')).toBe(
                '{rendition}/{title}.{ext}'
            )
        );
        fireEvent.change(input, {target: {value: ' {assetId}.{ext} '}});
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1'],
            renditions: ['rd1'],
            fileNameTemplate: '{assetId}.{ext}',
        });
    });

    it('does not send an empty file naming', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        const {resolve} = renderDialog([asset('1', 'a')]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        fireEvent.click(screen.getByTestId('export-customize-file-name'));
        const input = screen.getByTestId('export-file-name');
        expect(input.getAttribute('placeholder')).toBe(
            '{title}-{rendition}.{ext}'
        );
        fireEvent.change(input, {target: {value: '   '}});
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await waitFor(() => expect(resolve).toHaveBeenCalled());
        expect(misc.exportAssets).toHaveBeenCalledWith({
            assets: ['1'],
            renditions: ['rd1'],
        });
    });

    it('shows the error of an invalid file naming', async () => {
        collections.getWorkspace.mockResolvedValue(workspace('a', null));
        misc.exportAssets.mockRejectedValue(
            new ApiError('Validation failed', 422, {
                violations: [
                    {
                        propertyPath: 'fileNameTemplate',
                        message: 'The path cannot contain "..".',
                    },
                ],
            })
        );
        const {resolve} = renderDialog([asset('1', 'a')]);

        fireEvent.click(await screen.findByRole('checkbox', {name: 'Preview'}));
        fireEvent.click(screen.getByTestId('export-customize-file-name'));
        fireEvent.change(screen.getByTestId('export-file-name'), {
            target: {value: '../x'},
        });
        const submit = screen.getByRole('button', {name: 'Export'});
        await waitFor(() => expect(submit).toHaveProperty('disabled', false));
        fireEvent.click(submit);

        await screen.findByText('The path cannot contain "..".');
        expect(resolve).not.toHaveBeenCalled();
    });
});
