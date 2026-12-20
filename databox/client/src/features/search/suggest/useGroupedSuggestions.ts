import {useMemo} from 'react';
import type {SearchSuggestion} from '@/types/api';
import {useDefinitionsById} from '@/features/attributes/definitionsStore';
import {
    GroupedSuggestion,
    groupValueSuggestions,
    isAttributeValue,
} from './groupValueSuggestions';

/**
 * `groupValueSuggestions` with the definitions of the values, resolved when
 * they are not known yet: their filters come once loaded.
 */
export function useGroupedSuggestions(
    suggestions: SearchSuggestion[]
): GroupedSuggestion[] {
    const ids = useMemo(
        () => [...new Set(suggestions.filter(isAttributeValue).map(s => s.t))],
        [suggestions]
    );
    const definitionsById = useDefinitionsById({ids});

    return useMemo(
        () => groupValueSuggestions(suggestions, definitionsById),
        [suggestions, definitionsById]
    );
}
