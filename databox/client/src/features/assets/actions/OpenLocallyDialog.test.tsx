import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import type {Asset} from '@/types/api';
import {OpenLocallyDialog} from './OpenLocallyDialog';

const {misc} = vi.hoisted(() => ({
    misc: {getAssetRenditions: vi.fn()},
}));

vi.mock('@/lib/api/misc', async importOriginal => ({
    ...(await importOriginal<object>()),
    ...misc,
}));
vi.mock('@/lib/config/ConfigProvider', () => ({
    useConfig: () => ({
        apiUrl: 'https://api.test',
        desktopAppUrl: 'https://get.test/desktop',
    }),
}));

function asset(editable: boolean): Asset {
    return {
        id: 'a1',
        capabilities: {edit: editable},
        source: {
            id: 'rs',
            name: 'source',
            file: {id: 'f1', url: 'https://files/source'},
        },
    } as unknown as Asset;
}

async function renderDialog(a: Asset) {
    await act(async () => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <I18nextProvider i18n={createI18n('en')}>
                    <OpenLocallyDialog
                        open
                        onOpenChange={() => undefined}
                        asset={a}
                    />
                </I18nextProvider>
            </QueryClientProvider>
        );
    });
}

describe('OpenLocallyDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        misc.getAssetRenditions.mockResolvedValue([
            {
                id: 'rs',
                name: 'source',
                file: {url: 'https://files/source'},
                downloadUrl: 'https://api.test/renditions/rs/download?jwt=s',
            },
            {
                id: 'r1',
                name: 'preview',
                file: {url: 'https://files/r1'},
                downloadUrl: 'https://api.test/renditions/r1/download?jwt=1',
            },
            {id: 'r2', name: 'pending'},
            // Served by an older API: no download link
            {id: 'r3', name: 'legacy', file: {url: 'https://files/r3'}},
        ]);
    });

    it('offers the source to the editors, then the other readable renditions', async () => {
        await renderDialog(asset(true));

        const links = await screen.findAllByRole('link');
        expect(links.map(l => l.textContent?.trim())).toEqual([
            'Source file',
            'preview',
            'legacy',
        ]);
        expect(links[0].getAttribute('href')).toBe(
            'phrasea://open?server=https%3A%2F%2Fapi.test&asset=a1'
        );
        expect(links[1].getAttribute('href')).toBe(
            'phrasea://open?server=https%3A%2F%2Fapi.test&asset=a1&rendition=r1'
        );
    });

    it('only offers the renditions, read-only, to the other readers', async () => {
        await renderDialog(asset(false));

        const links = await screen.findAllByRole('link');
        expect(links.map(l => l.textContent?.trim())).toEqual([
            'source',
            'preview',
            'legacy',
        ]);
        expect(links[0].getAttribute('href')).toBe(
            'phrasea://open?server=https%3A%2F%2Fapi.test&asset=a1&rendition=rs'
        );
    });

    it('offers to install the app or download the file once launched', async () => {
        await renderDialog(asset(true));

        // jsdom does not navigate to the custom scheme
        fireEvent.click(await screen.findByRole('link', {name: 'preview'}));

        expect(screen.getByText('Nothing opened?')).toBeTruthy();
        expect(
            screen
                .getByRole('link', {name: 'Install the desktop app'})
                .getAttribute('href')
        ).toBe('https://get.test/desktop');
        // The link of the API, which logs the download
        expect(
            screen
                .getByRole('link', {name: 'Download the file'})
                .getAttribute('href')
        ).toBe('https://api.test/renditions/r1/download?jwt=1');
    });

    it('downloads the source file through the link of its rendition', async () => {
        await renderDialog(asset(true));

        fireEvent.click(await screen.findByRole('link', {name: 'Source file'}));

        expect(
            screen
                .getByRole('link', {name: 'Download the file'})
                .getAttribute('href')
        ).toBe('https://api.test/renditions/rs/download?jwt=s');
    });

    it('downloads the file itself without a download link', async () => {
        await renderDialog(asset(true));

        fireEvent.click(await screen.findByRole('link', {name: 'legacy'}));

        expect(
            screen
                .getByRole('link', {name: 'Download the file'})
                .getAttribute('href')
        ).toBe('https://files/r3');
    });
});
