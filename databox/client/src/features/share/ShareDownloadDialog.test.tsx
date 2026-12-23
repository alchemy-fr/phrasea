import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Asset} from '@/types/api';
import {
    ShareDownloadDialog,
    type ShareDownloadItem,
} from './ShareDownloadDialog';

const {misc, api, toasts} = vi.hoisted(() => ({
    misc: {
        saveUrlAs: vi.fn(
            (
                _url: string,
                _filename: string,
                _size?: number,
                _options?: {attachment?: boolean}
            ) => Promise.resolve()
        ),
    },
    api: {getShareDownloadFileUrl: vi.fn()},
    toasts: {error: vi.fn()},
}));
vi.mock('@alchemy/ui/utils/misc', async importOriginal => ({
    ...(await importOriginal<object>()),
    ...misc,
}));
vi.mock('@/lib/api/misc', () => api);
vi.mock('sonner', () => ({toast: toasts}));

// Used by the Radix checkbox, missing from jsdom
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;

function asset(id: string): Asset {
    return {id, name: `Photo ${id}.jpg`} as unknown as Asset;
}

function renderDialog(items: ShareDownloadItem[]) {
    const resolve = vi.fn();
    act(() => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <ShareDownloadDialog
                    open
                    onOpenChange={() => undefined}
                    resolve={resolve}
                    items={items}
                />
            </I18nextProvider>
        );
    });

    return {resolve};
}

/** Selects every rendition and downloads them */
function downloadAll() {
    act(() => {
        fireEvent.click(screen.getByRole('checkbox', {name: 'Select all'}));
    });
    act(() => {
        screen.getByRole('button', {name: 'Download'}).click();
    });
}

describe('ShareDownloadDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        misc.saveUrlAs.mockImplementation(() => Promise.resolve());
    });

    it('asks each download link for the URL of the file, then saves it, one file after the other', async () => {
        const steps: string[] = [];
        api.getShareDownloadFileUrl.mockImplementation(async (url: string) => {
            steps.push(`ask ${url}`);

            return `${url}&signed`;
        });
        misc.saveUrlAs.mockImplementation(async url => {
            steps.push(`save ${url}`);
        });
        const {resolve} = renderDialog([
            {
                asset: asset('a1'),
                renditions: [
                    {
                        id: 'r1',
                        name: 'preview',
                        label: 'Preview',
                        url: 'https://api/s/1/a/a1/r/d1',
                        downloadUrl: 'https://api/s/1/a/a1/r/d1/download?t=1',
                        type: 'image/jpeg',
                        size: 12,
                    },
                    {
                        id: 'r2',
                        name: 'original',
                        label: 'Original',
                        url: 'https://api/s/1/a/a1/r/d2',
                        downloadUrl: 'https://api/s/1/a/a1/r/d2/download?t=1',
                        type: 'image/jpeg',
                    },
                ],
            },
        ]);
        downloadAll();

        await waitFor(() => expect(resolve).toHaveBeenCalledWith(2));
        expect(steps).toEqual([
            'ask https://api/s/1/a/a1/r/d1/download?t=1',
            'save https://api/s/1/a/a1/r/d1/download?t=1&signed',
            'ask https://api/s/1/a/a1/r/d2/download?t=1',
            'save https://api/s/1/a/a1/r/d2/download?t=1&signed',
        ]);
        expect(misc.saveUrlAs.mock.calls[0]).toEqual([
            'https://api/s/1/a/a1/r/d1/download?t=1&signed',
            'Photo a1 - Preview.jpg',
            12,
            {attachment: true},
        ]);
        expect(toasts.error).not.toHaveBeenCalled();
    });

    it('goes on with the other files when one fails, and tells how many failed', async () => {
        api.getShareDownloadFileUrl.mockImplementation(async (url: string) => {
            if (url === 'd1') {
                throw new Error('gone');
            }

            return `${url}-signed`;
        });
        const rendition = (n: number) => ({
            id: `r${n}`,
            name: `n${n}`,
            label: `L${n}`,
            url: `u${n}`,
            downloadUrl: `d${n}`,
        });
        const {resolve} = renderDialog([
            {
                asset: asset('a1'),
                renditions: [rendition(1), rendition(2), rendition(3)],
            },
        ]);
        downloadAll();

        await waitFor(() => expect(resolve).toHaveBeenCalledWith(2));
        expect(misc.saveUrlAs.mock.calls.map(c => c[0])).toEqual([
            'd2-signed',
            'd3-signed',
        ]);
        expect(toasts.error).toHaveBeenCalledWith(
            '1 file could not be downloaded'
        );
    });

    it('saves the displayed file when the share gives no download link', async () => {
        const {resolve} = renderDialog([
            {
                asset: asset('a1'),
                renditions: [
                    {id: 'r1', name: 'web', label: 'Web', url: 'u1', size: 3},
                ],
            },
        ]);
        // A single choice is already selected
        act(() => {
            screen.getByRole('button', {name: 'Download'}).click();
        });

        await waitFor(() => expect(resolve).toHaveBeenCalledWith(1));
        expect(api.getShareDownloadFileUrl).not.toHaveBeenCalled();
        expect(misc.saveUrlAs.mock.calls).toEqual([
            ['u1', 'Photo a1 - Web', 3],
        ]);
    });

    it('lists and downloads renditions pointing to the same file', async () => {
        const a = asset('a1');
        const {resolve} = renderDialog([
            {
                asset: a,
                renditions: [
                    {
                        id: 'r1',
                        name: 'preview',
                        label: 'Preview',
                        url: 'https://api/s/1/a/a1/r/d1',
                        type: 'image/jpeg',
                    },
                    {
                        id: 'r2',
                        name: 'original',
                        label: 'Original',
                        url: 'https://api/s/1/a/a1/r/d1',
                        type: 'image/jpeg',
                    },
                ],
            },
        ]);

        expect(screen.getAllByTestId('share-download-rendition')).toHaveLength(
            2
        );
        act(() => {
            fireEvent.click(screen.getByRole('checkbox', {name: 'Select all'}));
        });
        act(() => {
            screen.getByRole('button', {name: 'Download'}).click();
        });

        await waitFor(() => expect(resolve).toHaveBeenCalledWith(2));
        expect(misc.saveUrlAs.mock.calls.map(c => c[1])).toEqual([
            'Photo a1 - Preview.jpg',
            'Photo a1 - Original.jpg',
        ]);
    });

    it('downloads a rendition name for every asset having it', async () => {
        const {resolve} = renderDialog([
            {
                asset: asset('a1'),
                renditions: [
                    {
                        id: 'r1',
                        name: 'web',
                        label: 'Web',
                        url: 'u1',
                        type: 'image/jpeg',
                    },
                    {id: 'r2', name: 'original', label: 'Original', url: 'u2'},
                ],
            },
            {
                asset: asset('a2'),
                renditions: [
                    {
                        id: 'r3',
                        name: 'web',
                        label: 'Web',
                        url: 'u3',
                        type: 'image/jpeg',
                    },
                ],
            },
        ]);

        expect(screen.getAllByTestId('share-download-rendition')).toHaveLength(
            2
        );
        expect(screen.getByText('2 files')).toBeTruthy();
        act(() => {
            fireEvent.click(screen.getByRole('checkbox', {name: /Web/}));
        });
        act(() => {
            screen.getByRole('button', {name: 'Download'}).click();
        });

        await waitFor(() => expect(resolve).toHaveBeenCalledWith(2));
        expect(misc.saveUrlAs.mock.calls.map(c => c[0])).toEqual(['u1', 'u3']);
    });
});
