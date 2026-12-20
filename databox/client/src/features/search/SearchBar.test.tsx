import type {ReactNode} from 'react';
import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import {
    AttributeType,
    Facets,
    FacetType,
    RecentSearch,
    SearchSuggestion,
} from '@/types/api';
import {seedDefinitions} from '@/features/attributes/definitionsStore';
import {useAssetStore} from '@/features/assets/assetStore';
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
    restoreSearch: vi.fn(),
}));
const api = vi.hoisted(() => ({
    getSearchSuggestions: vi.fn(
        async (_query: string): Promise<{items: SearchSuggestion[]}> => ({
            items: [],
        })
    ),
    getPopularTerms: vi.fn(async (): Promise<SearchSuggestion[]> => []),
    getAttributeDefinitionsPage: vi.fn(async () => ({items: [], total: 0})),
    getAttributeEntities: vi.fn(),
    getAsset: vi.fn(),
}));
const recentApi = vi.hoisted(() => ({
    getRecentSearches: vi.fn(async (): Promise<RecentSearch[]> => []),
    postRecentSearch: vi.fn(),
    deleteRecentSearch: vi.fn(async () => undefined),
    clearRecentSearches: vi.fn(async () => undefined),
}));
const auth = vi.hoisted(() => ({isAuthenticated: true}));
const collectionsApi = vi.hoisted(() => ({
    getCollection: vi.fn(),
    getWorkspace: vi.fn(),
}));
const openAsset = vi.hoisted(() => vi.fn());

const results = vi.hoisted(() => ({
    facets: undefined as Facets | undefined,
}));

vi.mock('./SearchProvider', () => ({useSearch: () => search}));
vi.mock('./ResultProvider', () => ({
    useResults: () => ({loading: false, facets: results.facets}),
}));
vi.mock('@/lib/api/assets', () => api);
vi.mock('@/lib/api/recentSearches', () => recentApi);
vi.mock('@/lib/auth/AuthProvider', () => ({useAuth: () => auth}));
vi.mock('@/lib/api/collections', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/collections')>()),
    ...collectionsApi,
}));
vi.mock('@/features/assets/useAssetOpener', () => ({
    useAssetOpener: () => openAsset,
}));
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

describe('SearchBar pasted UUID', () => {
    const uuid = '0f2c5a3e-8b1d-4c7a-9e6f-2d4b8a1c3e5f';
    const notFound = () => Promise.reject(new Error('Not found'));

    beforeEach(() => {
        search.conditions = [];
        search.setQuery.mockReset();
        search.selectCollection.mockReset();
        search.selectWorkspace.mockReset();
        search.upsertCondition.mockReset();
        openAsset.mockReset();
        api.getAsset.mockReset().mockImplementation(notFound);
        collectionsApi.getCollection.mockReset().mockImplementation(notFound);
        collectionsApi.getWorkspace.mockReset().mockImplementation(notFound);
    });

    function paste(input: HTMLInputElement, text: string) {
        act(() => {
            fireEvent.focus(input);
            fireEvent.paste(input, {clipboardData: {getData: () => text}});
            fireEvent.change(input, {
                target: {
                    value:
                        input.value.slice(0, input.selectionStart ?? 0) +
                        text +
                        input.value.slice(input.selectionEnd ?? 0),
                },
            });
        });
    }

    /** Lets the mocked lookups settle */
    async function settle() {
        await act(async () => {
            await new Promise(resolve => setTimeout(resolve, 0));
        });
    }

    it('opens the asset of a pasted UUID', async () => {
        const asset = {id: uuid};
        api.getAsset.mockResolvedValue(asset);
        const input = renderBar();
        paste(input, uuid);

        await waitFor(() =>
            expect(openAsset).toHaveBeenCalledWith(asset, {siblings: [uuid]})
        );
        expect(useAssetStore.getState().assets[uuid]).toBe(asset);
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(search.selectCollection).not.toHaveBeenCalled();
        expect(input.value).toBe('');
    });

    it('filters on the collection of a pasted UUID', async () => {
        const collection = {id: uuid, title: 'Holidays'};
        collectionsApi.getCollection.mockResolvedValue(collection);
        const input = renderBar();
        paste(input, ` ${uuid.toUpperCase()} `);

        await waitFor(() =>
            expect(search.selectCollection).toHaveBeenCalledWith(
                uuid,
                collection
            )
        );
        expect(api.getAsset).toHaveBeenCalledWith(uuid.toUpperCase());
        expect(input.value).toBe('');
        expect(openAsset).not.toHaveBeenCalled();
    });

    it('filters on the workspace of a pasted UUID', async () => {
        const workspace = {id: uuid, name: 'Main'};
        collectionsApi.getWorkspace.mockResolvedValue(workspace);
        const input = renderBar();
        paste(input, uuid);

        await waitFor(() =>
            expect(search.selectWorkspace).toHaveBeenCalledWith(uuid, workspace)
        );
        expect(input.value).toBe('');
    });

    it('leaves an unknown pasted UUID in the input', async () => {
        const input = renderBar();
        paste(input, uuid);
        await waitFor(() =>
            expect(collectionsApi.getWorkspace).toHaveBeenCalledWith(uuid)
        );
        await settle();

        expect(openAsset).not.toHaveBeenCalled();
        expect(search.selectCollection).not.toHaveBeenCalled();
        expect(search.selectWorkspace).not.toHaveBeenCalled();
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(input.value).toBe(uuid);
    });

    it('searches an unknown UUID as text on Enter', async () => {
        const input = renderBar();
        type(input, uuid);
        act(() => {
            fireEvent.submit(screen.getByRole('search'));
        });

        await waitFor(() => expect(search.setQuery).toHaveBeenCalledWith(uuid));
        expect(api.getAsset).toHaveBeenCalledWith(uuid);
    });

    it('filters on the collection of a typed UUID on Enter', async () => {
        const collection = {id: uuid, title: 'Holidays'};
        collectionsApi.getCollection.mockResolvedValue(collection);
        const input = renderBar();
        type(input, uuid);
        act(() => {
            fireEvent.submit(screen.getByRole('search'));
        });

        await waitFor(() =>
            expect(search.selectCollection).toHaveBeenCalledWith(
                uuid,
                collection
            )
        );
        expect(search.setQuery).not.toHaveBeenCalled();
    });

    it('ignores a UUID pasted into a longer text', async () => {
        api.getAsset.mockResolvedValue({id: uuid});
        const input = renderBar();
        type(input, 'chat ');
        paste(input, uuid);
        await settle();

        expect(input.value).toContain(uuid);
        expect(input.value).not.toBe(uuid);
        expect(api.getAsset).not.toHaveBeenCalled();
        expect(openAsset).not.toHaveBeenCalled();
    });

    it('drops the result once the input changed', async () => {
        let resolve: (asset: {id: string}) => void = () => {};
        api.getAsset.mockReturnValue(
            new Promise(r => {
                resolve = r;
            })
        );
        const input = renderBar();
        paste(input, uuid);
        type(input, `${uuid} chat`);
        await act(async () => {
            resolve({id: uuid});
        });
        await settle();

        expect(openAsset).not.toHaveBeenCalled();
        expect(input.value).toBe(`${uuid} chat`);
    });
});

describe('SearchBar menu', () => {
    const recentSearches: RecentSearch[] = [
        {
            id: 'r1',
            data: {
                query: 'Chats roux',
                conditions: [{id: 'c1', query: '@isStory IS true'}],
                sortBy: [{a: 'title', w: 0, g: false}],
            },
            usedAt: '2026-11-27T10:00:00+00:00',
        },
        {
            id: 'r2',
            data: {
                query: '',
                conditions: [
                    {id: 'c1', query: '@isStory IS false'},
                    {id: 'c2', query: 'title = "x"', disabled: true},
                ],
                sortBy: [],
            },
            usedAt: '2026-11-27T09:00:00+00:00',
        },
    ];
    const popularTerms: SearchSuggestion[] = [
        {id: 'p1', name: 'Sea', hl: 'Sea', t: 'd1', tName: 'Keywords'},
    ];

    beforeEach(() => {
        auth.isAuthenticated = true;
        search.query = '';
        search.conditions = [];
        search.setQuery.mockReset();
        search.restoreSearch.mockReset();
        recentApi.getRecentSearches
            .mockReset()
            .mockResolvedValue(recentSearches);
        recentApi.deleteRecentSearch.mockReset().mockResolvedValue(undefined);
        recentApi.clearRecentSearches.mockReset().mockResolvedValue(undefined);
        api.getPopularTerms.mockReset().mockResolvedValue(popularTerms);
        api.getSearchSuggestions.mockReset().mockResolvedValue({items: []});
    });

    function focus(input: HTMLInputElement) {
        act(() => {
            fireEvent.focus(input);
        });
    }

    function texts(testId: string): string[] {
        return screen
            .queryAllByTestId(testId)
            .map(
                o =>
                    (o.querySelector('span > span') as HTMLElement)
                        .textContent ?? ''
            );
    }

    it('shows the recent searches and the popular terms on focus', async () => {
        const input = renderBar();
        expect(screen.queryByTestId('search-menu')).toBeNull();
        focus(input);

        await waitFor(() =>
            expect(texts('search-recent-item')).toEqual([
                'Chats roux',
                'Filters only',
            ])
        );
        await waitFor(() =>
            expect(texts('search-popular-item')).toEqual(['Sea'])
        );
        expect(input.getAttribute('aria-expanded')).toBe('true');
        expect(input.getAttribute('aria-controls')).toBe(
            screen.getByTestId('search-menu').id
        );
    });

    it('does not open on the focus given on mount', async () => {
        renderBar();
        await act(async () => {
            await new Promise(resolve => setTimeout(resolve, 0));
        });
        expect(screen.queryByTestId('search-menu')).toBeNull();
        expect(recentApi.getRecentSearches).not.toHaveBeenCalled();
    });

    it('filters the recent searches with the text typed, accents ignored', async () => {
        const input = renderBar();
        focus(input);
        await waitFor(() =>
            expect(texts('search-recent-item')).toHaveLength(2)
        );

        type(input, 'chäts');
        expect(texts('search-recent-item')).toEqual(['Chats roux']);
        expect(screen.queryByTestId('search-popular')).toBeNull();
    });

    it('replays a recent search', async () => {
        const input = renderBar();
        focus(input);
        await waitFor(() =>
            expect(texts('search-recent-item')).toHaveLength(2)
        );

        act(() => {
            fireEvent.click(screen.getAllByTestId('search-recent-item')[0]);
        });
        expect(search.restoreSearch).toHaveBeenCalledWith(
            recentSearches[0].data
        );
        expect(input.value).toBe('Chats roux');
        expect(screen.queryByTestId('search-menu')).toBeNull();
    });

    /** Returns whether the browser handles the key as well (not prevented) */
    function press(
        input: HTMLInputElement,
        key: string,
        init: {shiftKey?: boolean} = {}
    ): boolean {
        let notPrevented = true;
        act(() => {
            notPrevented = fireEvent.keyDown(input, {key, ...init});
        });

        return notPrevented;
    }

    /** Position of the highlighted line among all of them */
    function activeOption(input: HTMLInputElement): number {
        const id = input.getAttribute('aria-activedescendant');

        return screen.getAllByRole('option').findIndex(o => o.id === id);
    }

    it('navigates in a column, and from a column to the other, with the keyboard', async () => {
        api.getPopularTerms.mockResolvedValue([
            ...popularTerms,
            {id: 'p2', name: 'Sky', hl: 'Sky', t: 'd1', tName: 'Keywords'},
            {id: 'p3', name: 'Sun', hl: 'Sun', t: 'd1', tName: 'Keywords'},
        ]);
        const input = renderBar();
        focus(input);
        await waitFor(() =>
            expect(texts('search-popular-item')).toEqual(['Sea', 'Sky', 'Sun'])
        );
        await waitFor(() =>
            expect(texts('search-recent-item')).toHaveLength(2)
        );
        // The popular terms on the left: 0 to 2, then the recent searches
        expect(
            screen.getAllByRole('option').map(o => o.dataset.testid)
        ).toEqual([
            ...Array(3).fill('search-popular-item'),
            ...Array(2).fill('search-recent-item'),
        ]);

        // The cursor of the input moves until an item is highlighted
        expect(press(input, 'ArrowRight')).toBe(true);
        expect(press(input, 'ArrowLeft')).toBe(true);
        expect(activeOption(input)).toBe(-1);

        press(input, 'ArrowDown');
        expect(activeOption(input)).toBe(0);
        press(input, 'ArrowDown');
        expect(activeOption(input)).toBe(1);

        // The same line of the other column, without looping
        expect(press(input, 'ArrowRight')).toBe(false);
        expect(activeOption(input)).toBe(4);
        expect(press(input, 'ArrowRight')).toBe(false);
        expect(activeOption(input)).toBe(4);
        press(input, 'ArrowDown');
        expect(activeOption(input)).toBe(4);
        press(input, 'ArrowLeft');
        expect(activeOption(input)).toBe(1);

        // The last line of a shorter column
        press(input, 'ArrowDown');
        press(input, 'ArrowDown');
        expect(activeOption(input)).toBe(2);
        press(input, 'ArrowRight');
        expect(activeOption(input)).toBe(4);

        // Back to the input from the first line
        press(input, 'ArrowUp');
        expect(activeOption(input)).toBe(3);
        press(input, 'ArrowUp');
        expect(activeOption(input)).toBe(-1);

        press(input, 'ArrowDown');
        press(input, 'Enter');
        expect(search.setQuery).toHaveBeenCalledWith('"Sea"');
        expect(search.restoreSearch).not.toHaveBeenCalled();
    });

    it('keeps the highlighted item when the suggestions come before it', async () => {
        let answer: (terms: SearchSuggestion[]) => void = () => {};
        api.getPopularTerms.mockReturnValue(
            new Promise(resolve => {
                answer = resolve;
            })
        );
        const input = renderBar();
        focus(input);
        await waitFor(() =>
            expect(texts('search-recent-item')).toHaveLength(2)
        );
        press(input, 'ArrowDown');
        expect(activeOption(input)).toBe(0);

        await act(async () => answer(popularTerms));
        await waitFor(() =>
            expect(texts('search-popular-item')).toEqual(['Sea'])
        );
        expect(activeOption(input)).toBe(1);
        press(input, 'Enter');
        expect(search.restoreSearch).toHaveBeenCalledWith(
            recentSearches[0].data
        );
    });

    describe('with a value held by several attributes', () => {
        const value = (t: string, tName: string): SearchSuggestion => ({
            id: `${t}-paris`,
            name: 'Paris',
            hl: '[hl]Par[/hl]is',
            t,
            tName,
        });

        beforeEach(() => {
            search.upsertCondition.mockReset();
            recentApi.getRecentSearches.mockResolvedValue([]);
            seedDefinitions({
                definitions: ['city', 'title', 'region', 'caption'].map(
                    slug => ({
                        id: slug,
                        name: slug,
                        slug,
                        searchSlug: `${slug}_text_s`,
                        displayName: slug.toUpperCase(),
                        type: AttributeType.Text,
                        enabled: true,
                        searchable: true,
                    })
                ) as any,
            });
            api.getSearchSuggestions.mockResolvedValue({
                items: [value('city', 'City'), value('title', 'Title')],
            });
        });

        const chips = () => screen.queryAllByTestId('search-suggestion-filter');
        const activeChips = () =>
            chips()
                .filter(c => c.getAttribute('aria-current') === 'true')
                .map(c => c.textContent);

        async function suggest(): Promise<HTMLInputElement> {
            const input = renderBar();
            type(input, 'par');
            await waitFor(() => expect(chips().length).toBeGreaterThan(0));

            return input;
        }

        it('lists the value once, with its attributes', async () => {
            await suggest();

            expect(options()).toEqual(['Paris']);
            expect(chips().map(c => c.textContent)).toEqual(['CITY', 'TITLE']);
            expect(chips()[0].getAttribute('aria-label')).toBe(
                'Filter by CITY: Paris'
            );
            expect(
                screen.getByTestId('search-menu-hint').textContent
            ).toContain('Filter by attribute');
            expect(
                screen.getByTestId('search-menu-hint').textContent
            ).not.toContain('Change column');
        });

        it('searches the value everywhere with Enter on the line', async () => {
            const input = await suggest();
            press(input, 'ArrowDown');
            press(input, 'Enter');

            expect(search.setQuery).toHaveBeenCalledWith('"Paris"');
            expect(search.upsertCondition).not.toHaveBeenCalled();
        });

        it('filters on an attribute with Tab then Enter', async () => {
            const input = await suggest();
            // Nothing highlighted: the focus leaves the input
            expect(press(input, 'Tab')).toBe(true);

            press(input, 'ArrowDown');
            expect(activeChips()).toEqual([]);
            expect(press(input, 'Tab', {shiftKey: true})).toBe(true);
            expect(press(input, 'Tab')).toBe(false);
            expect(activeChips()).toEqual(['CITY']);
            const line = screen.getByRole('option');
            expect(input.getAttribute('aria-activedescendant')).toBe(line.id);
            expect(
                document.getElementById(line.getAttribute('aria-describedby')!)
                    ?.textContent
            ).toBe('Filter: CITY = Paris');

            expect(press(input, 'Tab')).toBe(false);
            expect(activeChips()).toEqual(['TITLE']);
            // Past the last attribute, the focus leaves the input
            expect(press(input, 'Tab')).toBe(true);
            expect(press(input, 'Tab', {shiftKey: true})).toBe(false);
            expect(activeChips()).toEqual(['CITY']);

            press(input, 'Enter');
            expect(search.upsertCondition).toHaveBeenCalledWith({
                id: 'city_text_s',
                query: 'city IS "Paris"',
                resetQuery: true,
            });
            expect(search.setQuery).not.toHaveBeenCalled();
            expect(input.value).toBe('');
            expect(screen.queryByTestId('search-menu')).toBeNull();
        });

        it('goes back to the line with Shift+Tab, and when moving', async () => {
            const input = await suggest();
            press(input, 'ArrowDown');
            press(input, 'Tab');
            expect(press(input, 'Tab', {shiftKey: true})).toBe(false);
            expect(activeChips()).toEqual([]);

            press(input, 'Tab');
            press(input, 'ArrowUp');
            press(input, 'ArrowDown');
            expect(activeChips()).toEqual([]);
        });

        it('filters on the attribute clicked', async () => {
            const input = await suggest();
            act(() => {
                fireEvent.click(chips()[1]);
            });

            expect(search.upsertCondition).toHaveBeenCalledTimes(1);
            expect(search.upsertCondition).toHaveBeenCalledWith({
                id: 'title_text_s',
                query: 'title IS "Paris"',
                resetQuery: true,
            });
            expect(search.setQuery).not.toHaveBeenCalled();
            expect(input.value).toBe('');
            expect(screen.queryByTestId('search-menu')).toBeNull();
        });

        it('counts the attributes past the third one', async () => {
            api.getSearchSuggestions.mockResolvedValue({
                items: ['city', 'title', 'region', 'caption'].map(slug =>
                    value(slug, slug)
                ),
            });
            await suggest();

            expect(chips()).toHaveLength(3);
            expect(screen.getByText('+1').getAttribute('title')).toBe(
                'CAPTION'
            );
        });

        it('groups the popular terms too', async () => {
            api.getPopularTerms.mockResolvedValue([
                value('city', 'City'),
                value('title', 'Title'),
            ]);
            const input = renderBar();
            focus(input);
            await waitFor(() => expect(chips()).toHaveLength(2));

            expect(texts('search-popular-item')).toEqual(['Paris']);
            press(input, 'ArrowDown');
            press(input, 'Tab');
            press(input, 'Enter');
            expect(search.upsertCondition).toHaveBeenCalledWith(
                expect.objectContaining({query: 'city IS "Paris"'})
            );
        });
    });

    it('removes a recent search and clears the history', async () => {
        const input = renderBar();
        focus(input);
        await waitFor(() =>
            expect(texts('search-recent-item')).toHaveLength(2)
        );

        act(() => {
            fireEvent.click(screen.getAllByTestId('search-recent-remove')[1]);
        });
        await waitFor(() =>
            expect(recentApi.deleteRecentSearch).toHaveBeenCalledWith('r2')
        );
        expect(search.restoreSearch).not.toHaveBeenCalled();

        act(() => {
            fireEvent.click(screen.getByTestId('search-recent-clear'));
        });
        await waitFor(() =>
            expect(recentApi.clearRecentSearches).toHaveBeenCalled()
        );
    });

    it('has no recent searches without a session', async () => {
        auth.isAuthenticated = false;
        const input = renderBar();
        focus(input);

        await waitFor(() =>
            expect(texts('search-popular-item')).toEqual(['Sea'])
        );
        expect(screen.queryByTestId('search-recent')).toBeNull();
        expect(recentApi.getRecentSearches).not.toHaveBeenCalled();
    });

    it('only lists the values of a field being typed', async () => {
        const input = renderBar();
        focus(input);
        await waitFor(() =>
            expect(texts('search-recent-item')).toHaveLength(2)
        );

        type(input, '@isStory:');
        expect(options()).toEqual(['Yes', 'No']);
        expect(screen.queryByTestId('search-recent')).toBeNull();
    });

    it('drops the highlight of an item gone with the next suggestions', async () => {
        const suggestion = (name: string): SearchSuggestion => ({
            id: name,
            name,
            hl: name,
            t: 'd1',
            tName: 'Keywords',
        });
        api.getSearchSuggestions.mockImplementation(async (q: string) => ({
            items:
                q === 'ch'
                    ? [
                          suggestion('Chat'),
                          suggestion('Chien'),
                          suggestion('Chou'),
                      ]
                    : [suggestion('Chat')],
        }));
        const input = renderBar();
        type(input, 'ch');
        // The recent search "Chats roux" and the three suggestions
        await waitFor(() =>
            expect(screen.queryAllByRole('option')).toHaveLength(4)
        );

        // The arrows move on the suggestions of "ch" until those of "cha" answer
        type(input, 'cha');
        for (let i = 0; i < 4; i++) {
            act(() => {
                fireEvent.keyDown(input, {key: 'ArrowDown'});
            });
        }
        await waitFor(() =>
            expect(screen.queryAllByRole('option')).toHaveLength(2)
        );
        expect(input.getAttribute('aria-activedescendant')).toBeNull();

        act(() => {
            fireEvent.keyDown(input, {key: 'Enter'});
        });
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(search.restoreSearch).not.toHaveBeenCalled();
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

describe('SearchBar search in the images', () => {
    const visual = {
        id: '@visual',
        name: 'visual',
        slug: '@visual',
        searchSlug: '@visual',
        displayName: 'Image content',
        type: AttributeType.Keyword,
        builtIn: true,
        enabled: true,
        searchable: true,
    };
    const suggestion: SearchSuggestion = {
        id: 's1',
        name: 'Helmet',
        hl: 'Helmet',
        t: 'd1',
        tName: 'Keywords',
    };

    beforeEach(() => {
        auth.isAuthenticated = true;
        search.query = '';
        search.conditions = [];
        search.setQuery.mockReset();
        search.upsertCondition.mockReset();
        api.getPopularTerms.mockReset().mockResolvedValue([]);
        api.getSearchSuggestions
            .mockReset()
            .mockResolvedValue({items: [suggestion]});
        recentApi.getRecentSearches.mockReset().mockResolvedValue([
            {
                id: 'r1',
                data: {query: 'blue helmet', conditions: [], sortBy: []},
                usedAt: '2026-11-27T10:00:00+00:00',
            },
        ]);
        seedDefinitions({builtIn: [visual] as any, definitions: []});
    });

    const press = (input: HTMLInputElement, key: string) =>
        act(() => {
            fireEvent.keyDown(input, {key});
        });
    const item = () => screen.queryByTestId('search-visual-item');

    it('is the last suggestion, before the recent searches, never preselected', async () => {
        const input = renderBar();
        type(input, 'blue helmet');
        await waitFor(() =>
            expect(
                screen.getAllByRole('option').map(o => o.dataset.testid)
            ).toEqual([
                'search-suggestion-text',
                'search-visual-item',
                'search-recent-item',
            ])
        );
        expect(item()!.textContent).toBe('Search in the images: “blue helmet”');
        expect(screen.getByTestId('search-suggestions').contains(item())).toBe(
            true
        );
        expect(input.getAttribute('aria-activedescendant')).toBeNull();

        act(() => {
            fireEvent.submit(input.form!);
        });
        expect(search.setQuery).toHaveBeenCalledWith('blue helmet');
        expect(search.upsertCondition).not.toHaveBeenCalled();
    });

    it('is reached with the keyboard, and clears the text and the sort', async () => {
        const input = renderBar();
        type(input, ' a "blue" helmet ');
        await waitFor(() =>
            expect(screen.getAllByRole('option').length).toBeGreaterThan(1)
        );
        press(input, 'ArrowDown');
        press(input, 'ArrowDown');
        expect(input.getAttribute('aria-activedescendant')).toBe(item()!.id);

        press(input, 'Enter');
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: '@visual',
            query: '@visual = "a \\"blue\\" helmet"',
            resetQuery: true,
            resetSort: true,
        });
        expect(search.setQuery).not.toHaveBeenCalled();
        expect(input.value).toBe('');
        expect(screen.queryByTestId('search-menu')).toBeNull();
    });

    it('clears the sort too when the field is typed', () => {
        const input = renderBar();
        type(input, '@visual:a helmet');
        expect(item()).toBeNull();

        press(input, 'Enter');
        expect(search.upsertCondition).toHaveBeenCalledWith({
            id: '@visual',
            query: '@visual IS "a helmet"',
            resetQuery: true,
            resetSort: true,
        });
    });

    it('is not offered for a field, an id, no text or a text too long', () => {
        const input = renderBar();
        type(input, 'a helmet');
        expect(item()).not.toBeNull();

        for (const value of [
            '@isStory:',
            '0f2c5a3e-8b1d-4c7a-9e6f-2d4b8a1c3e5f',
            '  ',
            'a'.repeat(501),
        ]) {
            type(input, value);
            expect(item()).toBeNull();
        }
    });

    it('is not offered when the images cannot be searched', () => {
        seedDefinitions({builtIn: [], definitions: []});
        const input = renderBar();
        type(input, 'a helmet');
        expect(item()).toBeNull();
    });
});
