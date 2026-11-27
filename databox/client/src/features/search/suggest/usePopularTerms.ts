import {useQuery} from '@tanstack/react-query';
import type {SearchSuggestion} from '@/types/api';
import {getPopularTerms} from '@/lib/api/assets';

const EMPTY: SearchSuggestion[] = [];

/**
 * The most frequent attribute values among the assets the user can see,
 * offered by the search input while empty.
 */
export function usePopularTerms({
    enabled,
}: {
    enabled: boolean;
}): SearchSuggestion[] {
    const query = useQuery({
        // Not ['suggest', 'popular']: the key of the terms suggested for "popular"
        queryKey: ['suggest', 'popular', 'terms'],
        queryFn: ({signal}) => getPopularTerms(signal),
        enabled,
        staleTime: 5 * 60_000,
    });

    return (enabled ? query.data : undefined) ?? EMPTY;
}
