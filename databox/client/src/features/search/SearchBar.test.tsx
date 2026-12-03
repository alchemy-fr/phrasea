import type {ReactNode} from 'react';
import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import {AttributeType, Facets, FacetType} from '@/types/api';
import {seedDefinitions} from '@/features/attributes/definitionsStore';
import {SearchBar} from './SearchBar';

const search = vi.hoisted(() => ({
    query: '',
    conditions: [] as {id: string; query: string}[],
    geolocation: undefined,
    inputQuery: {current: ''},
    setInputQuery: vi.fn(),
    setQuery: vi.fn(),
    setGeolocation: vi.fn(),
    upsertCondition: vi.fn(),
    selectCollection: vi.fn(),
    selectWorkspace: vi.fn(),
}));
const api = vi.hoisted(() => ({
    getSearchSuggestions: vi.fn(async () => ({items: []})),
    getAttributeDefinitionsPage: vi.fn(async () => ({items: [], total: 0})),
    getAttributeEntities: vi.fn(),
}));

const results = vi.hoisted(() => ({
    facets: undefined as Facets | undefined,
}));

vi.mock('./SearchProvider', () => ({useSearch: () => search}));
vi.mock('./ResultProvider', () => ({
    useResults: () => ({loading: false, facets: results.facets}),
}));
vi.mock('@/lib/api/assets', () => api);
vi.mock('@/lib/api/metadata', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/metadata')>()),
    getAttributeDefinitionsPage: api.getAttributeDefinitionsPage,
    getAttributeEntities: api.getAttributeEntities,
}));
vi.mock('./SearchMoreMenu', () => ({SearchMoreMenu: () => null}));
vi.mock('./sort/SortByButton', () => ({SortByButton: () => null}));
vi.mock('@/hooks/useBrowserLocation', () => ({
    useBrowserLocation: () => ({requestLocation: vi.fn(), loading: false}),
}));
vi.mock('@alchemy/ui/ui/overlays', () => ({
    Tooltip: ({children}: {children: ReactNode}) => children,
}));

function renderBar() {
    act(() => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <QueryClientProvider client={new QueryClient()}>
                    <SearchBar />
                </QueryClientProvider>
            </I18nextProvider>
        );
    });

    return screen.getByTestId('search-input') as HTMLInputElement;
}

function type(input: HTMLInputElement, value: string) {
    act(() => {
        fireEvent.focus(input);
        fireEvent.change(input, {target: {value}});
    });
}

function options(): string[] {
    return screen
        .queryAllByRole('option')
        .map(o => (o.querySelector('span') as HTMLElement).textContent ?? '');
}

describe('SearchBar filter suggestions', () => {
    beforeEach(() => {
        search.conditions = [];
        search.upsertCondition.mockReset();
        search.setInputQuery.mockReset();
        search.setQuery.mockReset();
        results.facets = undefined;
        seedDefinitions({
            builtIn: [
                {
                    id: '@id',
                    name: '@id',
                    slug: '@id',
                    searchSlug: '@id',
                    displayName: 'ID',
                    type: AttributeType.Id,
                    builtIn: true,
                    enabled: true,
                    searchable: true,
                },
                {
                    id: '@story',
                    name: '@story',
                    slug: '@story',
                    searchSlug: '@story',
                    displayName: 'Stories',
                    type: AttributeType.Story,
                    builtIn: true,
                    enabled: true,
                    searchable: true,
                },
                {
                    id: '@isStory',
                    name: '@isStory',
                    slug: '@isStory',
                    searchSlug: '@isStory',
                    displayName: 'Is story',
                    type: AttributeType.Boolean,
                    builtIn: true,
                    enabled: true,
                    searchable: true,
                },
            ] as any,
            definitions: [
                {
                    id: 'd1',
                    name: 'Title',
                    slug: 'title',
                    searchSlug: 'title_text_s',
                    displayName: 'Title',
                    type: AttributeType.Text,
                    enabled: true,
                    searchable: true,
                },
            ] as any,
        });
    });

    it('suggests the fields matching a word, then the values of the field', () => {
        const input = renderBar();
        type(input, 'story');
        expect(options()).toEqual(['@story:', '@isStory:']);

        act(() => {
            fireEvent.click(screen.getAllByRole('option')[1]);
        });
        expect(input.value).toBe('@isStory:');
        expect(search.setInputQuery).toHaveBeenLastCalledWith('@isStory:');
        expect(options()).toEqual(['Yes', 'No']);

        act(() => {
            fireEvent.click(screen.getAllByRole('option')[0]);
        });
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: '@isStory',
            query: '@isStory IS true',
            resetQuery: true,
        });
        expect(input.value).toBe('');
        expect(search.setQuery).not.toHaveBeenCalled();
    });

    it('applies the highlighted value on Enter', () => {
        const input = renderBar();
        type(input, '@isStory:');
        expect(options()).toEqual(['Yes', 'No']);

        act(() => {
            fireEvent.keyDown(input, {key: 'ArrowDown'});
        });
        act(() => {
            fireEvent.keyDown(input, {key: 'ArrowDown'});
        });
        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: '@isStory',
            query: '@isStory IS false',
            resetQuery: true,
        });
    });

    it('applies the only value left by the typed prefix on Enter', () => {
        const input = renderBar();
        type(input, '@isStory:tr');
        expect(options()).toEqual(['Yes']);

        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: '@isStory',
            query: '@isStory IS true',
            resetQuery: true,
        });
    });

    it('turns a typed text value into a condition on Enter', () => {
        const input = renderBar();
        type(input, 'title:chat');
        expect(options()).toEqual(['title IS "chat"']);

        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: 'title_text_s',
            query: 'title IS "chat"',
            resetQuery: true,
        });
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(input.value).toBe('');
    });

    it('turns a pasted id into a condition on Enter', () => {
        const uuid = '0f2c5a3e-8b1d-4c7a-9e6f-2d4b8a1c3e5f';
        const input = renderBar();
        type(input, `@id:${uuid}`);

        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: '@id',
            query: `@id IS "${uuid}"`,
            resetQuery: true,
        });
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(input.value).toBe('');
    });

    it('applies the value matching the typed text exactly on Enter', () => {
        results.facets = {
            title_text_s: {
                meta: {
                    displayName: 'Title',
                    sortable: false,
                    widget: FacetType.Text,
                },
                buckets: [
                    {key: 'Chat', doc_count: 2},
                    {key: 'Chaton', doc_count: 1},
                ],
            },
        };
        const input = renderBar();
        type(input, 'title:chat');
        expect(options()).toEqual(['Chat', 'Chaton']);

        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: 'title_text_s',
            query: 'title IS "Chat"',
            resetQuery: true,
        });
        expect(search.setQuery).not.toHaveBeenCalled();
    });

    it('never submits a field being typed as a text search', () => {
        const input = renderBar();
        type(input, '@isStory:');
        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(search.upsertCondition).not.toHaveBeenCalled();
        expect(input.value).toBe('@isStory:');
    });

    it('does not query the API for text terms while a field is typed', () => {
        const input = renderBar();
        type(input, '@isStory:');
        expect(api.getSearchSuggestions).not.toHaveBeenCalled();
    });
});

describe('SearchBar hierarchical entity values', () => {
    const entity = (
        id: string,
        depth: number,
        childCount = 0,
        extra: Record<string, unknown> = {}
    ) => ({
        id,
        value: id,
        translations: {},
        hierarchyDepth: depth,
        childCount,
        ...extra,
    });
    /**
     *   animal (0)
     *   ├─ [placeholder] (1) ─ mammal (2)
     *   └─ bird (1)
     *   plant (0)
     */
    const levels: Record<string, unknown[]> = {
        root: [entity('animal', 0, 2), entity('plant', 0)],
        animal: [entity('none', 1, 1, {placeholder: true}), entity('bird', 1)],
        none: [entity('mammal', 2)],
    };

    beforeEach(() => {
        search.upsertCondition.mockReset();
        api.getAttributeEntities.mockReset();
        api.getAttributeEntities.mockImplementation(
            async (o: {parent?: string; query?: string}) => ({
                items: o.query
                    ? [
                          entity('animal', 0, 2),
                          entity('mammal', 2, 0, {
                              path: [{id: 'animal', value: 'animal'}],
                          }),
                      ]
                    : levels[o.parent ?? 'root'],
                total: 2,
            })
        );
        seedDefinitions({
            builtIn: [],
            definitions: [
                {
                    id: 'd2',
                    name: 'Place',
                    slug: 'place',
                    searchSlug: 'place',
                    displayName: 'Place',
                    type: AttributeType.Entity,
                    entityList: {id: 'l1', isHierarchy: true},
                    enabled: true,
                    searchable: true,
                },
            ] as any,
        });
    });

    it('browses the levels of the hierarchy without a value typed', async () => {
        const input = renderBar();
        type(input, 'place:');
        await screen.findByText('plant');
        expect(options()).toEqual(['animal', 'plant']);
        expect(api.getAttributeEntities).toHaveBeenCalledWith(
            expect.objectContaining({list: 'l1', depth: 0})
        );

        act(() => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Show the values under animal',
                })
            );
        });
        await screen.findByText('bird');
        // The upper level first, then the level opened
        expect(options()).toEqual(['animal', 'none', 'bird']);

        // An empty level is only opened
        act(() => {
            fireEvent.click(screen.getByText('none'));
        });
        await screen.findByText('mammal');
        expect(search.upsertCondition).not.toHaveBeenCalled();

        // Left: back to the upper level
        act(() => {
            fireEvent.keyDown(input, {key: 'ArrowLeft'});
        });
        await screen.findByText('bird');
        act(() => {
            fireEvent.click(screen.getByText('bird'));
        });
        expect(search.upsertCondition).toHaveBeenCalledWith(
            expect.objectContaining({
                id: 'place',
                query: expect.stringContaining('bird'),
            })
        );
    });

    it('lists the matches in the order of the hierarchy, with their path', async () => {
        const input = renderBar();
        type(input, 'place:a');
        await screen.findByText('mammal');
        await waitFor(() =>
            expect(api.getAttributeEntities).toHaveBeenCalledWith(
                expect.objectContaining({
                    list: 'l1',
                    query: 'a',
                    placeholder: false,
                    order: {hierarchy: 'asc'},
                })
            )
        );
        expect(options()).toEqual(['animal', 'mammalanimal']);
        // A parent is a value too: it matches its descendants
        act(() => {
            fireEvent.click(screen.getAllByRole('option')[0]);
        });
        expect(search.upsertCondition).toHaveBeenCalledWith(
            expect.objectContaining({query: expect.stringContaining('animal')})
        );
    });
});
