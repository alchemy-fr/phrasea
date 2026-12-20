import {useQuery} from '@tanstack/react-query';
import type {SearchSuggestion} from '@/types/api';
import {getPopularTerms} from '@/lib/api/assets';
import type {GroupedSuggestion} from './groupValueSuggestions';
import {useGroupedSuggestions} from './useGroupedSuggestions';

const EMPTY: SearchSuggestion[] = [];

/**
 * The most frequent attribute values among the assets the user can see,
 * offered by the search input while empty.
 */
export function usePopularTerms({
    enabled,
}: {
    enabled: boolean;
}): GroupedSuggestion[] {
    const query = useQuery({
        // Not ['suggest', 'popular']: the key of the terms suggested for "popular"
        queryKey: ['suggest', 'popular', 'terms'],
        queryFn: ({signal}) => getPopularTerms(signal),
        enabled,
        staleTime: 5 * 60_000,
    });

    return useGroupedSuggestions((enabled ? query.data : undefined) ?? EMPTY);
}
