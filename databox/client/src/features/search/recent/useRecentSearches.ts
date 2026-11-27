import {useMemo} from 'react';
import {
    QueryClient,
    useMutation,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query';
import type {RecentSearch} from '@/types/api';
import {
    clearRecentSearches,
    deleteRecentSearch,
    getRecentSearches,
    postRecentSearch,
} from '@/lib/api/recentSearches';
import type {SearchState} from '../searchState';

export const RECENT_SEARCHES_KEY = ['recent-searches'];
const LIMIT = 20;

/** A search worth recording: a text, or a condition that applies */
export function isRecordableSearch(state: SearchState): boolean {
    return (
        state.query.trim() !== '' ||
        state.conditions.some(c => !c.disabled && c.query.trim() !== '')
    );
}

/**
 * Records a search of the user in the background: a failure only costs the
 * entry in the history.
 */
export function recordRecentSearch(
    queryClient: QueryClient,
    state: SearchState
): void {
    if (!isRecordableSearch(state)) {
        return;
    }
    postRecentSearch({
        query: state.query,
        conditions: state.conditions,
        sortBy: state.sortBy,
    })
        .then(() =>
            queryClient.invalidateQueries({queryKey: RECENT_SEARCHES_KEY})
        )
        .catch(() => undefined);
}

function fold(s: string): string {
    return s
        .normalize('NFD')
        .replace(/\p{Mn}+/gu, '')
        .toLowerCase();
}

/**
 * The searches whose text or conditions contain every word typed, case and
 * accent insensitive.
 */
export function filterRecentSearches(
    searches: RecentSearch[],
    text: string
): RecentSearch[] {
    const words = fold(text).split(/\s+/).filter(Boolean);
    if (words.length === 0) {
        return searches;
    }

    return searches.filter(s => {
        const haystack = fold(
            [s.data.query ?? '', ...(s.data.conditions ?? []).map(c => c.query)]
                .filter(Boolean)
                .join('\n')
        );

        return words.every(w => haystack.includes(w));
    });
}

/**
 * The recent searches of the user, filtered by the text typed, with the
 * actions removing them from the history.
 */
export function useRecentSearches({
    enabled,
    filter,
}: {
    enabled: boolean;
    filter: string;
}) {
    const queryClient = useQueryClient();
    const query = useQuery({
        queryKey: RECENT_SEARCHES_KEY,
        queryFn: ({signal}) => getRecentSearches(LIMIT, signal),
        enabled,
        staleTime: 60_000,
    });

    const optimistic = async (
        update: (prev: RecentSearch[]) => RecentSearch[]
    ) => {
        await queryClient.cancelQueries({queryKey: RECENT_SEARCHES_KEY});
        const previous =
            queryClient.getQueryData<RecentSearch[]>(RECENT_SEARCHES_KEY);
        queryClient.setQueryData<RecentSearch[]>(RECENT_SEARCHES_KEY, prev =>
            prev ? update(prev) : prev
        );

        return {previous};
    };
    const rollback = (
        _error: unknown,
        _variables: unknown,
        context: {previous?: RecentSearch[]} | undefined
    ) => {
        queryClient.setQueryData(RECENT_SEARCHES_KEY, context?.previous);
    };
    const refresh = () =>
        queryClient.invalidateQueries({queryKey: RECENT_SEARCHES_KEY});

    const remove = useMutation({
        mutationFn: (id: string) => deleteRecentSearch(id),
        onMutate: id => optimistic(prev => prev.filter(s => s.id !== id)),
        onError: rollback,
        onSettled: refresh,
    });
    const clear = useMutation({
        mutationFn: () => clearRecentSearches(),
        onMutate: () => optimistic(() => []),
        onError: rollback,
        onSettled: refresh,
    });

    const items = useMemo(
        () => (enabled ? filterRecentSearches(query.data ?? [], filter) : []),
        [enabled, query.data, filter]
    );

    return {
        items,
        remove: remove.mutate,
        clear: () => clear.mutate(),
    };
}
