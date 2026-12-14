import {beforeEach, describe, expect, it, vi} from 'vitest';
import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {Accordion} from '@alchemy/ui/ui/misc';
import type {Asset, Attribute} from '@/types/api';
import {AttributeSuggestions} from './AttributeSuggestions';

const realtime = vi.hoisted(() => ({
    handlers: {} as Record<string, (data: unknown) => void>,
}));

vi.mock('@/lib/realtime/RealtimeProvider', () => ({
    useChannelEvent: (
        channel: string | undefined,
        event: string,
        callback: (data: unknown) => void,
        enabled = true
    ) => {
        if (channel && enabled) {
            realtime.handlers[`${channel}|${event}`] = callback;
        }
    },
}));

const {api} = vi.hoisted(() => ({
    api: {
        getAttributeSuggestions: vi.fn(),
        reviewAttribute: vi.fn(),
        reviewAssetSuggestions: vi.fn(),
    },
}));

vi.mock('@/lib/api/assets', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/assets')>();

    return {
        ...actual,
        getAttributeSuggestions: api.getAttributeSuggestions,
        reviewAttribute: api.reviewAttribute,
        reviewAssetSuggestions: api.reviewAssetSuggestions,
    };
});

vi.mock('@/features/attributes/definitionsStore', async importOriginal => {
    const actual =
        await importOriginal<
            typeof import('@/features/attributes/definitionsStore')
        >();

    return {...actual, useDefinitionsById: () => ({})};
});

const description = {id: 'def-1', name: 'Description', type: 'text'};
const keywords = {id: 'def-2', name: 'Keywords', type: 'text', multiple: true};

const suggestions = [
    {
        id: 'attr-1',
        definition: description,
        value: 'A cat on a sofa',
        locale: 'en',
        origin: 'machine',
        originVendor: 'ai.describer',
        originVendorContext: 'openai:gpt-test',
        status: 'review_pending',
    },
    {
        id: 'attr-2',
        definition: keywords,
        value: 'cat',
        origin: 'machine',
        originVendor: 'ai.describer',
        status: 'review_pending',
    },
] as unknown as Attribute[];

const asset = {
    id: 'asset-1',
    source: {id: 'rendition-1', file: {id: 'file-1'}},
    capabilities: {editAttributes: true},
} as unknown as Asset;

function renderSection(props: {asset?: Asset} = {}) {
    const i18n = createI18n('en');
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries');

    const view = render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={i18n}>
                <TooltipPrimitive.Provider>
                    <Accordion type="multiple" defaultValue={['suggestions']}>
                        <AttributeSuggestions asset={props.asset ?? asset} />
                    </Accordion>
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        </QueryClientProvider>
    );

    return {...view, invalidate};
}

describe('AttributeSuggestions', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        realtime.handlers = {};
    });

    it('lists the suggestions by attribute and refreshes on the integration event', async () => {
        api.getAttributeSuggestions.mockResolvedValue(suggestions);
        const {invalidate} = renderSection();

        const items = await screen.findAllByTestId('attribute-suggestion');
        expect(items).toHaveLength(2);
        expect(api.getAttributeSuggestions).toHaveBeenCalledWith('asset-1');
        expect(screen.getByText('Description')).toBeTruthy();
        expect(screen.getByText('Keywords')).toBeTruthy();
        expect(within(items[0]).getByText('A cat on a sofa')).toBeTruthy();
        expect(within(items[0]).getByText('en')).toBeTruthy();
        expect(within(items[0]).getByText('AI')).toBeTruthy();

        realtime.handlers['private-file-file-1|integration:ai.describer']?.({});
        expect(invalidate).toHaveBeenCalledWith({
            queryKey: ['attribute-suggestions', 'asset-1'],
        });
    });

    it('accepts a suggestion and refreshes the asset', async () => {
        api.getAttributeSuggestions.mockResolvedValue(suggestions);
        api.reviewAttribute.mockResolvedValue({
            ...suggestions[0],
            status: 'valid',
        });
        const {invalidate} = renderSection();

        const items = await screen.findAllByTestId('attribute-suggestion');
        fireEvent.click(within(items[0]).getByRole('button', {name: 'Accept'}));

        await waitFor(() =>
            expect(api.reviewAttribute).toHaveBeenCalledWith('attr-1', 'accept')
        );
        await waitFor(() =>
            expect(invalidate).toHaveBeenCalledWith({
                queryKey: ['asset-view', 'asset-1'],
            })
        );
        expect(invalidate).toHaveBeenCalledWith({
            queryKey: ['attribute-suggestions', 'asset-1'],
        });
    });

    it('declines a suggestion', async () => {
        api.getAttributeSuggestions.mockResolvedValue(suggestions);
        api.reviewAttribute.mockResolvedValue({
            ...suggestions[1],
            status: 'declined',
        });
        renderSection();

        const items = await screen.findAllByTestId('attribute-suggestion');
        fireEvent.click(
            within(items[1]).getByRole('button', {name: 'Decline'})
        );

        await waitFor(() =>
            expect(api.reviewAttribute).toHaveBeenCalledWith(
                'attr-2',
                'decline'
            )
        );
    });

    it('accepts every suggestion of the asset at once', async () => {
        api.getAttributeSuggestions.mockResolvedValue(suggestions);
        api.reviewAssetSuggestions.mockResolvedValue(undefined);
        renderSection();

        await screen.findAllByTestId('attribute-suggestion');
        fireEvent.click(screen.getByRole('button', {name: 'Accept all'}));

        await waitFor(() =>
            expect(api.reviewAssetSuggestions).toHaveBeenCalledWith(
                'asset-1',
                'accept',
                undefined
            )
        );
    });

    it('is hidden without suggestion', async () => {
        api.getAttributeSuggestions.mockResolvedValue([]);
        renderSection();

        await waitFor(() =>
            expect(api.getAttributeSuggestions).toHaveBeenCalled()
        );
        expect(screen.queryByTestId('attribute-suggestions')).toBeNull();
    });

    it('is not loaded for a user who cannot edit the attributes', () => {
        renderSection({
            asset: {
                ...asset,
                capabilities: {editAttributes: false},
            } as unknown as Asset,
        });

        expect(api.getAttributeSuggestions).not.toHaveBeenCalled();
        expect(screen.queryByTestId('attribute-suggestions')).toBeNull();
    });
});
