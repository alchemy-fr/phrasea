import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import type {Asset, QuarantineBatchPrepareItem} from '@/types/api';
import {AssetStatus} from '@/types/api';
import {ModalProvider} from '@alchemy/ui/modals/ModalProvider';
import {QuarantineScreen} from './QuarantineScreen';
import {useQuarantineQueueStore} from './quarantineQueue';

vi.mock('next/navigation', () => ({
    usePathname: () => '/quarantine',
    useSearchParams: () => new URLSearchParams(),
    useRouter: () => ({push: vi.fn(), replace: vi.fn()}),
}));

vi.mock('next/link', () => ({
    default: ({href, children, ...props}: any) => (
        <a href={typeof href === 'string' ? href : '#'} {...props}>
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

const {api} = vi.hoisted(() => ({
    api: {
        searchAssets: vi.fn(),
        getAssetDuplicates: vi.fn(),
        bypassQuarantine: vi.fn(),
        rerunQuarantineAnalysis: vi.fn(),
        acceptDetectedType: vi.fn(),
        prepareQuarantineBatch: vi.fn(),
        runQuarantineBatch: vi.fn(),
    },
}));

vi.mock('@/lib/api/assets', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/assets')>();

    return {...actual, ...api};
});

function quarantined(i: number): Asset {
    return {
        'id': `q-${i}`,
        '@id': `/assets/q-${i}`,
        'name': `Quarantined ${i}`,
        'status': AssetStatus.Quarantined,
        'createdAt': `2026-01-0${i}T10:00:00+00:00`,
        'capabilities': {},
        'attributes': [],
        'collections': [],
        'workspace': {id: 'ws', name: 'Workspace'},
        'source': {
            id: `rendition-${i}`,
            file: {
                id: `file-${i}`,
                type: 'image/png',
                accepted: false,
                analysis: {
                    status: 'failed',
                    results: [
                        {
                            name: 'checksum',
                            output: {
                                messages: [
                                    [3, 'duplicate_checksum', {count: 1}],
                                ],
                            },
                        },
                    ],
                },
            },
        },
    } as unknown as Asset;
}

function renderScreen() {
    const i18n = createI18n('en');
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });

    return render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={i18n}>
                <ModalProvider>
                    <QuarantineScreen />
                </ModalProvider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

function eligibility(
    id: string,
    eligible: Partial<
        Record<'bypass' | 'trash' | 'delete' | 'rerunAnalysis', boolean>
    >
): QuarantineBatchPrepareItem {
    return {
        id,
        bypass: false,
        trash: false,
        delete: false,
        mergeAsVersion: false,
        mergeDiscard: false,
        rerunAnalysis: false,
        ...eligible,
        reasons: {},
        duplicates: [],
    };
}

const queueItems = () =>
    screen.queryAllByTestId('quarantine-queue-item').length;

describe('QuarantineScreen', () => {
    beforeEach(() => {
        // Resolved ids live in a store shared by every screen of the session
        useQuarantineQueueStore.getState().reset();
        vi.clearAllMocks();
    });

    it('reviews the queue and moves on to the next asset once resolved', async () => {
        const assets = [quarantined(1), quarantined(2)];
        api.searchAssets.mockResolvedValue({
            items: assets,
            total: assets.length,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        api.bypassQuarantine.mockResolvedValue({
            ...assets[0],
            status: AssetStatus.Accepted,
        });

        renderScreen();

        // The queue only holds quarantined assets
        await waitFor(() => expect(queueItems()).toBe(2));
        expect(api.searchAssets).toHaveBeenCalledWith(
            expect.objectContaining({conditions: ['@assetStatus IS 2']})
        );

        // The head of the queue is the one being reviewed, with its report
        const details = screen.getByTestId('quarantine-details');
        expect(details.textContent).toContain('Quarantined 1');
        expect(details.textContent).toContain('checksum');
        expect(details.textContent).toContain('duplicate checksum (count: 1)');

        fireEvent.click(screen.getByTestId('quarantine-bypass'));

        // Resolved: out of the queue, and the next one takes its place
        await waitFor(() =>
            expect(
                screen.getByTestId('quarantine-details').textContent
            ).toContain('Quarantined 2')
        );
        expect(api.bypassQuarantine).toHaveBeenCalledWith('q-1');
        expect(queueItems()).toBe(1);
    });

    it('reruns the analysis and keeps the asset in the queue', async () => {
        const assets = [quarantined(1), quarantined(2)];
        api.searchAssets.mockResolvedValue({
            items: assets,
            total: assets.length,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        api.rerunQuarantineAnalysis.mockResolvedValue(assets[0]);

        renderScreen();
        await waitFor(() => expect(queueItems()).toBe(2));
        // The content was not refused: its type is not in question
        expect(
            screen.queryByTestId('quarantine-accept-detected-type')
        ).toBeNull();
        expect(screen.queryByTestId('quarantine-type-mismatch')).toBeNull();

        fireEvent.click(screen.getByTestId('quarantine-rerun-analysis'));

        await waitFor(() =>
            expect(api.rerunQuarantineAnalysis).toHaveBeenCalledWith('q-1')
        );
        expect(queueItems()).toBe(2);
        expect(screen.getByTestId('quarantine-details').textContent).toContain(
            'Quarantined 1'
        );
    });

    it('offers the type detected from a refused content', async () => {
        const refused = {
            ...quarantined(1),
            source: {
                id: 'rendition-1',
                file: {
                    id: 'file-1',
                    type: 'image/jpeg',
                    detectedType: 'image/png',
                    contentRejected: true,
                    accepted: false,
                    analysis: {
                        status: 'failed',
                        message:
                            'Declared type "image/jpeg", content is "image/png"',
                    },
                },
            },
        } as unknown as Asset;
        api.searchAssets.mockResolvedValue({
            items: [refused],
            total: 1,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        api.acceptDetectedType.mockResolvedValue(refused);

        renderScreen();
        const mismatch = await screen.findByTestId('quarantine-type-mismatch');
        expect(mismatch.textContent).toBe(
            'Declared type image/jpeg, detected image/png'
        );
        const accept = screen.getByTestId('quarantine-accept-detected-type');
        expect(accept.textContent).toContain(
            'Accept the detected type (image/png)'
        );

        fireEvent.click(accept);

        await waitFor(() =>
            expect(api.acceptDetectedType).toHaveBeenCalledWith('q-1')
        );
        // Checked again: it leaves the queue once accepted only
        expect(queueItems()).toBe(1);
    });

    it('keeps resolved assets out of the queue when the screen is revisited', async () => {
        const assets = [quarantined(1), quarantined(2)];
        // The search index lags behind: the asset is still listed as quarantined
        api.searchAssets.mockResolvedValue({
            items: assets,
            total: assets.length,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        api.bypassQuarantine.mockResolvedValue({
            ...assets[0],
            status: AssetStatus.Accepted,
        });

        const first = renderScreen();
        await waitFor(() => expect(queueItems()).toBe(2));
        fireEvent.click(screen.getByTestId('quarantine-bypass'));
        await waitFor(() => expect(queueItems()).toBe(1));
        first.unmount();

        renderScreen();
        await waitFor(() =>
            expect(screen.getByTestId('quarantine-details')).toBeTruthy()
        );
        expect(queueItems()).toBe(1);
        expect(screen.getByTestId('quarantine-details').textContent).toContain(
            'Quarantined 2'
        );
    });

    it('counts, for each batch action, the selected assets it applies to', async () => {
        const assets = [quarantined(1), quarantined(2), quarantined(3)];
        api.searchAssets.mockResolvedValue({
            items: assets,
            total: assets.length,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        // q-3 cannot be accepted
        api.prepareQuarantineBatch.mockImplementation(async (ids: string[]) =>
            ids.map(id =>
                eligibility(id, {
                    bypass: id !== 'q-3',
                    trash: true,
                    delete: true,
                    rerunAnalysis: true,
                })
            )
        );

        renderScreen();
        await waitFor(() => expect(queueItems()).toBe(3));
        expect(screen.queryByTestId('quarantine-batch-bar')).toBeNull();

        const boxes = screen.getAllByTestId('quarantine-queue-checkbox');
        boxes.forEach(box => fireEvent.click(box));

        expect(
            screen.getByTestId('quarantine-batch-selected').textContent
        ).toBe('3 selected');
        await waitFor(() =>
            expect(
                screen.getByTestId('quarantine-batch-bypass').textContent
            ).toBe('Bypass (2 of 3)')
        );
        expect(screen.getByTestId('quarantine-batch-trash').textContent).toBe(
            'Move to trash (3 of 3)'
        );
        const merge = screen.getByTestId(
            'quarantine-batch-merge'
        ) as HTMLButtonElement;
        expect(merge.textContent).toBe('Merge duplicates (0 of 3)');
        expect(merge.disabled).toBe(true);
        expect(
            screen.getByTestId('quarantine-batch-rerun_analysis').textContent
        ).toBe('Rerun the analysis (3 of 3)');
        expect(api.prepareQuarantineBatch).toHaveBeenCalledTimes(1);
        expect(api.prepareQuarantineBatch).toHaveBeenCalledWith([
            'q-1',
            'q-2',
            'q-3',
        ]);
        // Checking assets does not change the one being reviewed
        expect(screen.getByTestId('quarantine-details').textContent).toContain(
            'Quarantined 1'
        );

        // Unchecking recounts without asking the server again
        fireEvent.click(boxes[0]);
        expect(
            screen.getByTestId('quarantine-batch-selected').textContent
        ).toBe('2 selected');
        expect(screen.getByTestId('quarantine-batch-bypass').textContent).toBe(
            'Bypass (1 of 2)'
        );
        expect(screen.getByTestId('quarantine-batch-trash').textContent).toBe(
            'Move to trash (2 of 2)'
        );
        expect(api.prepareQuarantineBatch).toHaveBeenCalledTimes(1);
    });

    it('leaves the actions to the batch bar while assets are selected', async () => {
        const assets = [quarantined(1), quarantined(2)];
        api.searchAssets.mockResolvedValue({
            items: assets,
            total: assets.length,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        api.prepareQuarantineBatch.mockImplementation(async (ids: string[]) =>
            ids.map(id => eligibility(id, {bypass: true}))
        );

        renderScreen();
        await waitFor(() => expect(queueItems()).toBe(2));
        expect(screen.getByTestId('quarantine-bypass')).toBeTruthy();
        expect(
            screen.queryByTestId('quarantine-actions-batch-hint')
        ).toBeNull();

        const boxes = screen.getAllByTestId('quarantine-queue-checkbox');
        boxes.forEach(box => fireEvent.click(box));

        expect(screen.queryByTestId('quarantine-bypass')).toBeNull();
        expect(
            screen.getByTestId('quarantine-actions-batch-hint')
        ).toBeTruthy();
        expect(screen.getByTestId('quarantine-batch-bypass')).toBeTruthy();
        // The asset under review stays readable
        expect(screen.getByTestId('quarantine-details').textContent).toContain(
            'Quarantined 1'
        );

        // A single checked asset is still a selection
        fireEvent.click(boxes[0]);
        expect(screen.queryByTestId('quarantine-bypass')).toBeNull();

        fireEvent.click(boxes[1]);
        expect(screen.getByTestId('quarantine-bypass')).toBeTruthy();
        expect(
            screen.queryByTestId('quarantine-actions-batch-hint')
        ).toBeNull();
    });

    describe('selecting rows with modifier keys', () => {
        beforeEach(() => {
            const assets = [1, 2, 3, 4].map(quarantined);
            api.searchAssets.mockResolvedValue({
                items: assets,
                total: assets.length,
                facets: {},
            });
            api.getAssetDuplicates.mockResolvedValue([]);
            api.prepareQuarantineBatch.mockImplementation(
                async (ids: string[]) => ids.map(id => eligibility(id, {}))
            );
        });

        const rows = () => screen.getAllByTestId('quarantine-queue-item');
        const checked = () =>
            screen
                .getAllByTestId('quarantine-queue-checkbox')
                .map((box, i) =>
                    box.getAttribute('aria-checked') === 'true'
                        ? `q-${i + 1}`
                        : undefined
                )
                .filter(Boolean);
        const selectedCount = () =>
            screen.getByTestId('quarantine-batch-selected').textContent;
        const opened = () =>
            screen.getByTestId('quarantine-details').textContent;

        async function ready() {
            renderScreen();
            await waitFor(() => expect(queueItems()).toBe(4));
            await waitFor(() => expect(opened()).toContain('Quarantined 1'));
        }

        it('toggles a row with Ctrl+click, the opened asset included', async () => {
            await ready();

            fireEvent.click(rows()[2], {ctrlKey: true});
            expect(selectedCount()).toBe('2 selected');
            expect(checked()).toEqual(['q-1', 'q-3']);
            expect(opened()).toContain('Quarantined 1');

            fireEvent.click(rows()[2], {ctrlKey: true});
            expect(selectedCount()).toBe('1 selected');
            expect(checked()).toEqual(['q-1']);
            expect(opened()).toContain('Quarantined 1');
        });

        it('toggles a row with Cmd+click as with Ctrl+click', async () => {
            await ready();

            fireEvent.click(rows()[2], {metaKey: true});
            expect(checked()).toEqual(['q-1', 'q-3']);

            fireEvent.click(rows()[2], {metaKey: true});
            expect(checked()).toEqual(['q-1']);
            expect(opened()).toContain('Quarantined 1');
        });

        it('only checks the row when Ctrl+clicking the opened asset', async () => {
            await ready();

            fireEvent.click(rows()[0], {ctrlKey: true});
            expect(checked()).toEqual(['q-1']);
        });

        it('checks the range from the row last opened with Shift+click', async () => {
            await ready();

            fireEvent.click(rows()[1]);
            await waitFor(() => expect(opened()).toContain('Quarantined 2'));
            expect(screen.queryByTestId('quarantine-batch-bar')).toBeNull();

            fireEvent.click(rows()[3], {shiftKey: true});
            expect(checked()).toEqual(['q-2', 'q-3', 'q-4']);
            expect(selectedCount()).toBe('3 selected');
            expect(opened()).toContain('Quarantined 2');
        });

        it('checks the range from the opened asset with no row clicked yet', async () => {
            await ready();

            fireEvent.click(rows()[2], {shiftKey: true});
            expect(checked()).toEqual(['q-1', 'q-2', 'q-3']);
            expect(opened()).toContain('Quarantined 1');
        });

        it('adds the Shift+click range to the checked assets', async () => {
            await ready();

            fireEvent.click(
                screen.getAllByTestId('quarantine-queue-checkbox')[0]
            );
            fireEvent.click(rows()[2]);
            await waitFor(() => expect(opened()).toContain('Quarantined 3'));

            fireEvent.click(rows()[3], {shiftKey: true});
            expect(checked()).toEqual(['q-1', 'q-3', 'q-4']);
            expect(opened()).toContain('Quarantined 3');
        });

        it('keeps the checked assets on a plain click on a row', async () => {
            await ready();

            fireEvent.click(rows()[1], {ctrlKey: true});
            expect(checked()).toEqual(['q-1', 'q-2']);

            fireEvent.click(rows()[3]);
            await waitFor(() => expect(opened()).toContain('Quarantined 4'));
            expect(checked()).toEqual(['q-1', 'q-2']);
            expect(selectedCount()).toBe('2 selected');
        });
    });

    it('tells when the eligibility could not be read and retries', async () => {
        const assets = [quarantined(1), quarantined(2)];
        api.searchAssets.mockResolvedValue({
            items: assets,
            total: assets.length,
            facets: {},
        });
        api.getAssetDuplicates.mockResolvedValue([]);
        api.prepareQuarantineBatch.mockRejectedValueOnce(
            new Error('Bad Gateway')
        );

        renderScreen();
        await waitFor(() => expect(queueItems()).toBe(2));
        screen
            .getAllByTestId('quarantine-queue-checkbox')
            .forEach(box => fireEvent.click(box));

        const alert = await screen.findByTestId(
            'quarantine-batch-eligibility-failed'
        );
        expect(alert.textContent).toContain(
            'The actions available to the selection could not be checked'
        );
        expect(api.prepareQuarantineBatch).toHaveBeenCalledTimes(1);

        api.prepareQuarantineBatch.mockImplementation(async (ids: string[]) =>
            ids.map(id => eligibility(id, {bypass: true}))
        );
        fireEvent.click(screen.getByRole('button', {name: /Retry/}));

        await waitFor(() =>
            expect(
                screen.getByTestId('quarantine-batch-bypass').textContent
            ).toBe('Bypass (2 of 2)')
        );
        expect(api.prepareQuarantineBatch).toHaveBeenCalledTimes(2);
        expect(
            screen.queryByTestId('quarantine-batch-eligibility-failed')
        ).toBeNull();
    });

    it('tells the user when nothing is quarantined', async () => {
        api.searchAssets.mockResolvedValue({items: [], total: 0, facets: {}});
        api.getAssetDuplicates.mockResolvedValue([]);

        renderScreen();

        const empty = await screen.findByTestId('quarantine-empty');
        expect(empty.textContent).toContain('Nothing in quarantine');
    });
});
