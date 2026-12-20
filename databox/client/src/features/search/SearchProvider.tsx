'use client';

import {
    createContext,
    PropsWithChildren,
    useCallback,
    useContext,
    useMemo,
    useRef,
    useState,
    useEffect,
} from 'react';
import {usePathname, useRouter, useSearchParams} from 'next/navigation';
import {
    type AQLQuery,
    type Collection,
    EntityName,
    type SavedSearch,
    type SavedSearchData,
    type SortBy,
    type Workspace,
} from '@/types/api';
import {
    BuiltInAttribute,
    hasActiveSearch,
    paramsToSearchState,
    quoteAQL,
    removeConditions,
    resolveSortBy,
    searchChecksum,
    SearchState,
    searchStateToParams,
    upsertCondition,
} from './searchState';
import {parseAQL} from './aql/parser';
import {resolveScalar} from './aql/serializer';
import {isCondition, isField} from './aql/types';
import {getSavedSearch} from '@/lib/api/misc';
import {useEntitiesStore} from './entitiesStore';
import {shortId} from '@alchemy/ui/utils/misc';
import {iri} from '@/lib/utils/iri';
import {useProfileStore} from '@/features/profiles/profileStore';
import {pinnedDefaults, withPinnedDefaults} from './pinned/pinnedFilterQuery';
import {conditionField} from './conditionField';
import {EventCategory, SavedSearchEvent, track} from '@/lib/analytics/events';

export type SearchContextValue = SearchState & {
    /** Stable checksum of the effective search (undefined when nothing is searched) */
    checksum: string;
    /**
     * URL of the search screen showing this search: the way back to it from
     * any other route
     */
    url: string;
    reloadInc: number;
    hasSearch: boolean;
    /**
     * The search of the user as its URL carries it, without the defaults of
     * the pinned filters
     */
    userState: SearchState;
    /** ids of collections / workspaces currently filtered */
    collections: string[];
    /** Story asset ids selected through `@story` conditions */
    stories: string[];
    workspaces: string[];
    /** query typed in the search input but not submitted yet */
    inputQuery: React.RefObject<string>;
    setInputQuery: (q: string) => void;
    setQuery: (query: string) => void;
    setSortBy: (sortBy: SortBy[]) => void;
    setGeolocation: (position: string | undefined) => void;
    /**
     * Adds or replaces a condition. `resetQuery` also clears the text query
     * in the same navigation (a filter picked from the search input),
     * `resetSort` goes back to the default sort, by relevance.
     */
    upsertCondition: (
        condition: AQLQuery & {
            renewId?: boolean;
            resetQuery?: boolean;
            resetSort?: boolean;
        }
    ) => void;
    removeCondition: (id: string) => void;
    resetWithCondition: (condition: AQLQuery) => void;
    selectWorkspace: (id: string | undefined, workspace?: Workspace) => void;
    /**
     * Filter by collection. A story collection (`storyAsset` set) is
     * searched through its story asset (`@story`) rather than `@collection`.
     * `reset` replaces the whole search (text, conditions, saved search) by
     * the collection filter alone; sort, geolocation and the pinned defaults
     * of the profile still apply.
     */
    selectCollection: (
        id: string | undefined,
        collection?: Collection,
        options?: {reset?: boolean}
    ) => void;
    loadSavedSearch: (savedSearch: SavedSearch) => void;
    /** Replays a search: its text, conditions and sort */
    restoreSearch: (data: SavedSearchData) => void;
    setSearchId: (id: string | undefined) => void;
    reset: () => void;
    reload: () => void;
};

const SearchContext = createContext<SearchContextValue | null>(null);

function trackSearch(action: string, name?: string): void {
    track(EventCategory.Search, action, {name});
}

function searchUrl(basePath: string, state: SearchState): string {
    const qs = searchStateToParams(state).toString();

    return qs ? `${basePath}?${qs}` : basePath;
}

export function SearchProvider({
    children,
    basePath = '/assets',
}: PropsWithChildren<{basePath?: string}>) {
    const router = useRouter();
    const pathname = usePathname();
    const searchParams = useSearchParams();
    const [reloadInc, setReloadInc] = useState(0);
    const inputQuery = useRef<string>('');
    const storeEntity = useEntitiesStore(s => s.store);

    // Only the search screen carries the search in its URL. Dialog routes
    // (workspace management, asset view...) are rendered above it: keep the
    // last search instead of running an unfiltered one, so that closing the
    // dialog finds the results as they were.
    const onSearchScreen = pathname === basePath;
    const qs = searchParams.toString();
    const urlState = useMemo(
        () => paramsToSearchState(new URLSearchParams(qs)),
        [qs]
    );
    const [state, setState] = useState(urlState);
    if (onSearchScreen && urlState !== state) {
        setState(urlState);
    }

    const stateRef = useRef(state);
    stateRef.current = state;

    // The defaults of the pinned filters apply to every search that does not
    // set them, the URL left as is: a bare search URL (home, reset) has them.
    const profileItems = useProfileStore(s => s.current?.items);
    const defaults = useMemo(
        () => pinnedDefaults(profileItems),
        [profileItems]
    );
    const defaultsRef = useRef(defaults);
    defaultsRef.current = defaults;
    if (inputQuery.current !== state.query && !inputQuery.current) {
        inputQuery.current = state.query;
    }

    const commit = useCallback(
        (next: SearchState): boolean => {
            const url = searchUrl(basePath, next);
            const onSearchScreen = pathname === basePath;
            if (
                url === searchUrl(basePath, stateRef.current) &&
                onSearchScreen
            ) {
                return false;
            }
            // From any other route (dialog, viewer...), go to the search screen
            router.push(url, {scroll: false});

            return true;
        },
        [router, pathname, basePath]
    );

    const update = useCallback(
        (
            patch:
                | Partial<SearchState>
                | ((prev: SearchState) => Partial<SearchState>)
        ) => {
            const prev = stateRef.current;
            const p = typeof patch === 'function' ? patch(prev) : patch;

            return commit({...prev, ...p});
        },
        [commit]
    );

    const setQuery = useCallback(
        (query: string) => {
            // Never the text searched, sent by the site search of the results
            trackSearch('setQuery');
            inputQuery.current = query;
            if (!update({query})) {
                setReloadInc(i => i + 1);
            }
        },
        [update]
    );

    const selectFilter = useCallback(
        (
            attribute:
                | BuiltInAttribute.Workspace
                | BuiltInAttribute.Collection
                | BuiltInAttribute.Story,
            id: string | undefined,
            reset = false
        ) => {
            if (reset && id) {
                inputQuery.current = '';
                update({
                    conditions: [
                        {
                            id: attribute,
                            query: `${attribute} IS ${quoteAQL(id)}`,
                        },
                    ],
                    query: '',
                    searchId: undefined,
                });

                return;
            }
            update(prev => {
                let conditions = removeConditions(prev.conditions, [
                    BuiltInAttribute.Workspace,
                    BuiltInAttribute.Collection,
                    BuiltInAttribute.Story,
                    BuiltInAttribute.Deleted,
                    BuiltInAttribute.AssetStatus,
                ]);
                if (id) {
                    conditions = upsertCondition(conditions, {
                        id: attribute,
                        query: `${attribute} IS ${quoteAQL(id)}`,
                    });
                }

                return {conditions};
            });
        },
        [update]
    );

    const commitRef = useRef(commit);
    commitRef.current = commit;

    // Deep link / left panel: `?id=<saved search>` without any other state
    // loads the saved search definition. Only a new id is a deep link: a
    // saved search emptied by the user keeps its id and must stay empty,
    // whatever route (asset view...) is opened above the search afterwards.
    useEffect(() => {
        const {searchId, query, conditions, sortBy} = stateRef.current;
        if (!searchId || query || conditions.length > 0 || sortBy.length > 0) {
            return;
        }
        let cancelled = false;
        getSavedSearch(searchId)
            .then(saved => {
                if (cancelled || !saved.data) {
                    return;
                }
                inputQuery.current = saved.data.query ?? '';
                commitRef.current({
                    ...stateRef.current,
                    query: saved.data.query ?? '',
                    conditions: saved.data.conditions ?? [],
                    sortBy: saved.data.sortBy ?? [],
                });
            })
            .catch(() => undefined);

        return () => {
            cancelled = true;
        };
    }, [state.searchId]);

    const value = useMemo<SearchContextValue>(() => {
        const conditions = withPinnedDefaults(state.conditions, defaults);
        const effective = {...state, conditions};
        // An inverted condition selects no collection nor workspace
        const enabledAsts = conditions
            .filter(c => !c.disabled && !c.inversed)
            .map(c => parseAQL(c.query)?.expression)
            .filter(e => e && isCondition(e));

        const idsOf = (field: string): string[] =>
            enabledAsts.flatMap(expr => {
                if (
                    !expr ||
                    !isCondition(expr) ||
                    !isField(expr.leftOperand) ||
                    expr.leftOperand.field !== field
                ) {
                    return [];
                }
                const right = expr.rightOperand;
                if (right === undefined) {
                    return [];
                }
                const list = Array.isArray(right) ? right : [right];

                return list
                    .map(v => {
                        try {
                            return resolveScalar(v);
                        } catch {
                            return null;
                        }
                    })
                    .filter((v): v is string => typeof v === 'string');
            });

        // The defaults alone are no search of the user's
        const hasSearch = hasActiveSearch(state);

        return {
            ...effective,
            checksum: searchChecksum(effective),
            url: searchUrl(basePath, state),
            reloadInc,
            hasSearch,
            userState: state,
            collections: idsOf(BuiltInAttribute.Collection),
            stories: idsOf(BuiltInAttribute.Story),
            workspaces: idsOf(BuiltInAttribute.Workspace),
            inputQuery,
            setInputQuery: q => {
                inputQuery.current = q;
            },
            setQuery,
            setSortBy: sortBy => {
                trackSearch('setSortBy', sortBy.map(s => s.a).join(','));
                update({sortBy});
            },
            setGeolocation: geolocation => {
                trackSearch('setGeolocation', geolocation ? 'set' : 'clear');
                update({geolocation});
            },
            upsertCondition: condition => {
                const {renewId, resetQuery, resetSort, ...c} = condition;
                trackSearch('upsertCondition', conditionField(c.query));
                if (resetQuery) {
                    inputQuery.current = '';
                }
                const isDefault = defaultsRef.current.some(
                    d => d.id === c.id && d.query === c.query && !c.disabled
                );
                update(prev => ({
                    // Back to a default: the URL no longer needs to carry it
                    conditions: isDefault
                        ? removeConditions(prev.conditions, [c.id])
                        : upsertCondition(
                              prev.conditions,
                              renewId ? {...c, id: shortId()} : c
                          ),
                    ...(resetQuery ? {query: ''} : {}),
                    ...(resetSort ? {sortBy: []} : {}),
                }));
            },
            removeCondition: id => {
                trackSearch(
                    'removeCondition',
                    conditionField(
                        conditions.find(c => c.id === id)?.query ?? ''
                    )
                );
                update(prev => ({
                    // A cleared default is kept out by an empty condition
                    conditions: defaultsRef.current.some(d => d.id === id)
                        ? upsertCondition(prev.conditions, {id, query: ''})
                        : prev.conditions.filter(c => c.id !== id),
                }));
            },
            resetWithCondition: condition => {
                trackSearch(
                    'resetWithCondition',
                    conditionField(condition.query)
                );
                update({
                    conditions: [condition],
                    query: '',
                    searchId: undefined,
                });
            },
            selectWorkspace: (id, workspace) => {
                trackSearch('selectWorkspace', id ? undefined : 'clear');
                if (workspace) {
                    storeEntity(workspace['@id'], workspace as any);
                }
                selectFilter(BuiltInAttribute.Workspace, id);
            },
            selectCollection: (id, collection, options) => {
                trackSearch(
                    'selectCollection',
                    id
                        ? collection?.storyAsset
                            ? 'story'
                            : undefined
                        : 'clear'
                );
                if (collection) {
                    storeEntity(collection['@id'], collection as any);
                }
                // A story collection has no indexed path of its own: its
                // assets are found by the story asset (`@story`).
                const storyAsset = collection?.storyAsset;
                if (id && storyAsset) {
                    storeEntity(
                        iri(EntityName.Asset, storyAsset.id),
                        storyAsset as any
                    );
                    selectFilter(
                        BuiltInAttribute.Story,
                        storyAsset.id,
                        options?.reset
                    );

                    return;
                }
                selectFilter(BuiltInAttribute.Collection, id, options?.reset);
            },
            loadSavedSearch: saved => {
                trackSearch('loadSavedSearch');
                track(EventCategory.SavedSearch, SavedSearchEvent.Load);
                inputQuery.current = saved.data.query ?? '';
                commit({
                    searchId: saved.id,
                    query: saved.data.query ?? '',
                    conditions: saved.data.conditions ?? [],
                    sortBy: saved.data.sortBy ?? [],
                    geolocation: state.geolocation,
                });
            },
            restoreSearch: data => {
                trackSearch('restoreRecentSearch');
                inputQuery.current = data.query ?? '';
                commit({
                    searchId: undefined,
                    query: data.query ?? '',
                    conditions: data.conditions ?? [],
                    sortBy: data.sortBy ?? [],
                    geolocation: state.geolocation,
                });
            },
            setSearchId: searchId => update({searchId}),
            reset: () => {
                trackSearch('reset');
                inputQuery.current = '';
                commit({query: '', conditions: [], sortBy: []});
            },
            reload: () => setReloadInc(i => i + 1),
        };
    }, [
        state,
        defaults,
        basePath,
        reloadInc,
        setQuery,
        update,
        commit,
        selectFilter,
        storeEntity,
    ]);

    return (
        <SearchContext.Provider value={value}>
            {children}
        </SearchContext.Provider>
    );
}

export function useSearch(): SearchContextValue {
    const ctx = useContext(SearchContext);
    if (!ctx) {
        throw new Error('useSearch must be used within SearchProvider');
    }

    return ctx;
}

export function useOptionalSearch(): SearchContextValue | null {
    return useContext(SearchContext);
}

export {resolveSortBy};
