'use client';

import {
    createContext,
    PropsWithChildren,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type {Asset, ESDebug, Facets} from '@/types/api';
import {searchAssets, SearchAssetsOptions} from '@/lib/api/assets';
import {isAbortError, isTimeoutError} from '@/lib/api/http';
import {useSearch} from './SearchProvider';
import {conditionQuery, resolveSortBy} from './searchState';
import {appendPage} from './resultPages';
import {useAssetStore} from '@/features/assets/assetStore';
import {useRenditionUpdate} from '@/lib/realtime/renditionUpdates';
import {trackSiteSearch} from '@alchemy/core/analytics/matomo';
import {useQueryClient} from '@tanstack/react-query';
import {useAuth} from '@/lib/auth/AuthProvider';
import {recordRecentSearch} from './recent/useRecentSearches';

export type ResultContextValue = {
    pages: Asset[][];
    /**
     * Checksum of the search the current pages come from. It lags behind
     * `useSearch().checksum` while a new search runs: the screen keeps showing
     * the previous results instead of flashing empty.
     */
    checksum?: string;
    loading: boolean;
    loadingMore: boolean;
    total?: number;
    facets?: Facets;
    debug?: ESDebug;
    /** Similarity scores of the loaded assets, by asset ID, see `SearchAssetsResult` */
    scores?: Record<string, number>;
    error?: string;
    /** The error is a timeout: the API did not answer in time */
    timedOut: boolean;
    hasMore: boolean;
    loadMore: () => Promise<void>;
    reload: () => Promise<void>;
    /** increments at every new search (used to reset selection / scroll) */
    searchGeneration: number;
    /** The options of the current search, for other requests on the same assets */
    searchOptions: SearchAssetsOptions;
};

const ResultContext = createContext<ResultContextValue | null>(null);
export const ResultContextInternal = ResultContext;

export function ResultProvider({
    children,
    savedSearch,
    extraOptions,
}: PropsWithChildren<{
    savedSearch?: string;
    extraOptions?: Partial<SearchAssetsOptions>;
}>) {
    const search = useSearch();
    const [state, setState] = useState<{
        pages: Asset[][];
        checksum?: string;
        loading: boolean;
        loadingMore: boolean;
        total?: number;
        next?: string;
        facets?: Facets;
        debug?: ESDebug;
        scores?: Record<string, number>;
        error?: string;
        timedOut?: boolean;
        generation: number;
    }>({pages: [], loading: true, loadingMore: false, generation: 0});
    const controller = useRef<AbortController | null>(null);
    // A search is reported to the analytics once, with its first page
    const searchRef = useRef(search);
    searchRef.current = search;
    const trackedChecksum = useRef<string | undefined>(undefined);
    const queryClient = useQueryClient();
    const {isAuthenticated} = useAuth();
    const isAuthenticatedRef = useRef(isAuthenticated);
    isAuthenticatedRef.current = isAuthenticated;
    const storeAssets = useAssetStore(s => s.setAssets);
    const reloadAsset = useAssetStore(s => s.reloadAsset);

    useRenditionUpdate(event => {
        void reloadAsset(event.assetId);
    });

    const extraOptionsKey = JSON.stringify(extraOptions ?? null);
    const stableExtraOptions = useMemo(
        () =>
            JSON.parse(extraOptionsKey) as Partial<SearchAssetsOptions> | null,
        [extraOptionsKey]
    );

    const searchOptions = useMemo<SearchAssetsOptions>(() => {
        const order: Record<string, 'asc' | 'desc'> = {};
        const sortBy = resolveSortBy(search.sortBy);
        sortBy.forEach(s => {
            order[s.a] = s.w === 1 ? 'desc' : 'asc';
        });
        const group = sortBy.filter(s => s.g).map(s => s.a);

        return {
            query: search.query,
            conditions: search.conditions
                .filter(c => !c.disabled)
                .map(conditionQuery),
            order,
            group: group.length > 0 ? group.slice(0, 1) : undefined,
            savedSearch,
            context: search.geolocation
                ? {position: search.geolocation}
                : undefined,
            ...stableExtraOptions,
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search.checksum, search.geolocation, savedSearch, stableExtraOptions]);

    const run = useCallback(
        async (nextUrl?: string) => {
            controller.current?.abort();
            const ctrl = new AbortController();
            controller.current = ctrl;

            setState(prev => ({
                ...prev,
                loading: !nextUrl,
                loadingMore: !!nextUrl,
                error: undefined,
                timedOut: false,
            }));

            const checksum = search.checksum;

            try {
                const result = await searchAssets(
                    {
                        url: nextUrl,
                        ...searchOptions,
                        // Those of the first page stand for the whole search
                        facets: !nextUrl,
                    },
                    ctrl.signal
                );
                if (ctrl.signal.aborted) {
                    return;
                }
                storeAssets(result.items);
                const current = searchRef.current;
                if (
                    !nextUrl &&
                    current.hasSearch &&
                    trackedChecksum.current !== checksum
                ) {
                    trackedChecksum.current = checksum;
                    trackSiteSearch(
                        current.query,
                        current.conditions.some(c => !c.disabled)
                            ? 'filters'
                            : undefined,
                        result.total
                    );
                    if (isAuthenticatedRef.current) {
                        recordRecentSearch(queryClient, current.userState);
                    }
                }
                setState(prev => ({
                    pages: nextUrl
                        ? appendPage(prev.pages, result.items)
                        : [result.items],
                    checksum,
                    next: result.next,
                    total: result.total,
                    facets: nextUrl ? prev.facets : result.facets,
                    // The requests of the first page, which computed the facets shown
                    debug: nextUrl ? prev.debug : result.debug,
                    scores:
                        nextUrl && prev.scores && result.scores
                            ? {...prev.scores, ...result.scores}
                            : result.scores,
                    loading: false,
                    loadingMore: false,
                    generation: nextUrl ? prev.generation : prev.generation + 1,
                }));
            } catch (e: any) {
                if (isAbortError(e) || ctrl.signal.aborted) {
                    return;
                }
                setState(prev => ({
                    ...prev,
                    loading: false,
                    loadingMore: false,
                    error: e?.message ?? String(e),
                    timedOut: isTimeoutError(e),
                }));
            }
        },
        [search.checksum, searchOptions, storeAssets, queryClient]
    );

    useEffect(() => {
        void run();

        return () => controller.current?.abort();
    }, [run, search.reloadInc]);

    const value = useMemo<ResultContextValue>(
        () => ({
            pages: state.pages,
            checksum: state.checksum,
            loading: state.loading,
            loadingMore: state.loadingMore,
            total: state.total,
            facets: state.facets,
            debug: state.debug,
            scores: state.scores,
            error: state.error,
            timedOut: !!state.timedOut,
            hasMore: !!state.next,
            loadMore: async () => {
                if (state.next && !state.loadingMore) {
                    await run(state.next);
                }
            },
            reload: () => run(),
            searchGeneration: state.generation,
            searchOptions,
        }),
        [state, run, searchOptions]
    );

    return (
        <ResultContext.Provider value={value}>
            {children}
        </ResultContext.Provider>
    );
}

export function useResults(): ResultContextValue {
    const ctx = useContext(ResultContext);
    if (!ctx) {
        throw new Error('useResults must be used within ResultProvider');
    }

    return ctx;
}
