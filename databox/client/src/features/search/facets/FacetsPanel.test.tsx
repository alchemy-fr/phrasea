import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, within} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {AttributeType, type Facets, FacetType} from '@/types/api';
import {FacetsPanel} from './FacetsPanel';

const {api, condition, facets} = vi.hoisted(() => ({
    api: {getFacetValues: vi.fn()},
    condition: {toggleValue: vi.fn()},
    facets: {current: {} as Facets},
}));

vi.mock('@/lib/api/assets', async importOriginal => ({
    ...(await importOriginal<object>()),
    getFacetValues: api.getFacetValues,
}));

vi.mock('../SearchProvider', () => ({
    useSearch: () => ({reloadInc: 0}),
}));

vi.mock('../ResultProvider', () => ({
    useResults: () => ({
        facets: facets.current,
        loading: false,
        searchOptions: {
            query: 'cat',
            conditions: ['@type = "image/png"'],
            order: {'@createdAt': 'desc'},
        },
    }),
}));

vi.mock('./useFacetCondition', () => ({
    useFacetCondition: () => ({
        active: false,
        builder: {includeMissing: false},
        hasValue: () => false,
        toggleValue: condition.toggleValue,
        toggleMissing: vi.fn(),
    }),
}));

vi.mock('@/features/entities/explore/useEntityListsOfFacet', () => ({
    useEntityListsOfFacet: () => [],
}));

vi.mock('@alchemy/ui/modals/ModalProvider', () => ({
    useModals: () => ({openModal: vi.fn()}),
}));

// jsdom has none: the tooltip measures its arrow
vi.stubGlobal(
    'ResizeObserver',
    class {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
);

const meta = {sortable: true};

function renderPanel() {
    render(
        <I18nextProvider i18n={createI18n('en')}>
            <QueryClientProvider
                client={
                    new QueryClient({defaultOptions: {queries: {retry: false}}})
                }
            >
                <TooltipPrimitive.Provider>
                    <FacetsPanel />
                </TooltipPrimitive.Provider>
            </QueryClientProvider>
        </I18nextProvider>
    );
}

const section = (name: string) =>
    within(document.querySelector<HTMLElement>(`[data-facet="${name}"]`)!);
const searchButton = (name: string) =>
    section(name).queryByRole('button', {name: 'Search a value'});
const input = () =>
    screen.queryByRole<HTMLInputElement>('textbox', {name: 'Search a value'});
const values = () =>
    screen.queryAllByTestId('facet-value').map(r => r.textContent);

async function wait(ms: number) {
    await act(() => vi.advanceTimersByTimeAsync(ms));
    // The query started by the render that follows
    await act(() => vi.advanceTimersByTimeAsync(1));
}

describe('FacetsPanel: search of a value', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        api.getFacetValues.mockReset();
        condition.toggleValue.mockReset();
        facets.current = {
            '@collection': {
                meta: {
                    ...meta,
                    displayName: 'Collections',
                    type: AttributeType.CollectionPath,
                },
                buckets: [
                    {
                        key: {
                            value: 'a',
                            label: 'Archives',
                            item: {id: 'a', name: 'Archives', parentId: null},
                        },
                        doc_count: 3,
                    },
                ],
            },
        };
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('is offered by the facets listing values only', () => {
        const facet = (type?: AttributeType, widget?: FacetType) => ({
            meta: {...meta, displayName: `${type} ${widget}`, type, widget},
            buckets: [],
        });
        facets.current = {
            text: facet(),
            entity: facet(AttributeType.Entity, FacetType.Entity),
            number: facet(AttributeType.Number),
            flag: facet(AttributeType.Boolean),
            duration: facet(AttributeType.Duration),
            size: facet(AttributeType.FileSize),
            date: facet(AttributeType.Date, FacetType.DateRange),
        };
        renderPanel();

        expect(
            Object.keys(facets.current).filter(name => searchButton(name))
        ).toEqual(['text', 'entity', 'number']);
    });

    it('searches the text once typed, among the current results', async () => {
        api.getFacetValues.mockResolvedValue({
            buckets: [
                {
                    key: {
                        value: 'b',
                        label: 'Archives / 2019',
                        item: {id: 'b', name: '2019', parentId: 'a'},
                    },
                    doc_count: 2,
                },
            ],
            hasMore: true,
        });
        renderPanel();
        const button = searchButton('@collection')!;
        expect(button.getAttribute('aria-pressed')).toBe('false');

        fireEvent.click(button);
        expect(button.getAttribute('aria-pressed')).toBe('true');
        expect(document.activeElement).toBe(input());
        // The facet stays until a text is typed
        expect(values()).toEqual(['Archives3']);

        fireEvent.change(input()!, {target: {value: '2'}});
        expect(values()).toEqual([]);
        expect(screen.getByTestId('facet-values-loading')).toBeTruthy();
        await wait(100);
        fireEvent.change(input()!, {target: {value: '20 '}});
        await wait(200);
        expect(api.getFacetValues).not.toHaveBeenCalled();
        await wait(200);

        expect(api.getFacetValues).toHaveBeenCalledTimes(1);
        const [scope, options, signal] = api.getFacetValues.mock.calls[0];
        expect(scope).toEqual({
            query: 'cat',
            conditions: ['@type = "image/png"'],
        });
        expect(options).toEqual({facet: '@collection', search: '20'});
        expect(signal).toBeInstanceOf(AbortSignal);

        expect(values()).toEqual(['2019Archives2']);
        expect(
            screen.getByText('Refine the search to see more values')
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('checkbox'));
        expect(condition.toggleValue).toHaveBeenCalledWith('b');
    });

    it('closes with Escape in the empty field, and gives the focus back', async () => {
        api.getFacetValues.mockResolvedValue({buckets: [], hasMore: false});
        renderPanel();
        fireEvent.click(searchButton('@collection')!);
        fireEvent.change(input()!, {target: {value: 'zzz'}});
        await wait(400);
        expect(screen.getByText('No match')).toBeTruthy();

        fireEvent.keyDown(input()!, {key: 'Escape'});
        expect(input()!.value).toBe('');
        expect(values()).toEqual(['Archives3']);

        fireEvent.keyDown(input()!, {key: 'Escape'});
        expect(input()).toBeNull();
        expect(document.activeElement).toBe(searchButton('@collection'));
    });

    it('opens a collapsed facet, and empties the search once closed', async () => {
        api.getFacetValues.mockRejectedValue(new Error('Failed'));
        renderPanel();
        fireEvent.click(
            section('@collection').getByRole('button', {name: 'Collections'})
        );
        expect(values()).toEqual([]);

        fireEvent.click(searchButton('@collection')!);
        expect(values()).toEqual(['Archives3']);
        fireEvent.change(input()!, {target: {value: 'a'}});
        await wait(400);
        expect(screen.getByRole('alert').textContent).toBe('An error occurred');

        fireEvent.click(searchButton('@collection')!);
        expect(input()).toBeNull();
        fireEvent.click(searchButton('@collection')!);
        expect(input()!.value).toBe('');
    });
});
