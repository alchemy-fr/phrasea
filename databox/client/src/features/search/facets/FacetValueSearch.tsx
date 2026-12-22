'use client';

import {useTranslation} from 'react-i18next';
import {keepPreviousData, useQuery} from '@tanstack/react-query';
import {useDebouncedValue} from '@alchemy/ui/hooks/useDebouncedValue';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {cn} from '@alchemy/ui/utils/cn';
import {getFacetValues, searchScope} from '@/lib/api/assets';
import {FilterInput} from '@/components/ui/filter-input';
import {AttributeType, type Facet, FacetType} from '@/types/api';
import {useSearch} from '../SearchProvider';
import {useResults} from '../ResultProvider';
import type {ScalarValue} from '../aql/types';
import {BucketRow} from './widgets/ListFacet';
import {useFacetCondition} from './useFacetCondition';
import {bucketPath, collectionName, resolveBucket} from './buckets';

/** The longest text the API accepts */
const MAX_LENGTH = 50;

/**
 * Whether the values of the facet can be searched: it lists them, and shows
 * them as the API compares them.
 */
export function isSearchableFacet({meta}: Facet): boolean {
    return (
        (!meta.widget ||
            meta.widget === FacetType.Text ||
            meta.widget === FacetType.Entity) &&
        meta.type !== AttributeType.Boolean &&
        meta.type !== AttributeType.Duration &&
        meta.type !== AttributeType.FileSize
    );
}

export function FacetValueSearchInput({
    value,
    onValueChange,
    onClose,
}: {
    value: string;
    onValueChange: (value: string) => void;
    /** Escape in the empty field */
    onClose: () => void;
}) {
    const {t} = useTranslation();
    const label = t('facets.search_value', 'Search a value');

    return (
        <FilterInput
            className="pt-0.5 pb-1.5"
            autoFocus
            maxLength={MAX_LENGTH}
            aria-label={label}
            placeholder={label}
            value={value}
            onValueChange={onValueChange}
            onKeyDown={e => {
                // Already handled when it cleared the field
                if (e.key === 'Escape' && !e.defaultPrevented) {
                    e.preventDefault();
                    e.stopPropagation();
                    onClose();
                }
            }}
        />
    );
}

/**
 * The values of the facet matching the text, among all those of the current
 * results: the facet only lists the most frequent ones. They are flat, each
 * with the path of its parents.
 *
 * To be mounted before the text is typed, for its first letters to be debounced.
 */
export function FacetValueResults({
    name,
    facet,
    text,
}: {
    name: string;
    facet: Facet;
    /** Nothing is shown when blank */
    text: string;
}) {
    const {t} = useTranslation();
    const {reloadInc} = useSearch();
    const scope = searchScope(useResults().searchOptions);
    const {hasValue, toggleValue} = useFacetCondition(name);
    const trimmed = text.trim();
    const debounced = useDebouncedValue(trimmed);
    const {data, isError, isFetching} = useQuery({
        queryKey: ['facet-values', name, debounced, scope, reloadInc],
        queryFn: ({signal}) =>
            getFacetValues(scope, {facet: name, search: debounced}, signal),
        enabled: debounced !== '',
        placeholderData: keepPreviousData,
    });

    if (!trimmed) {
        return null;
    }

    if (isError) {
        return (
            <p role="alert" className="px-1.5 py-1 text-xs text-destructive">
                {t('common.error', 'An error occurred')}
            </p>
        );
    }
    if (!data) {
        return (
            <div
                className="space-y-1 px-1.5 py-1"
                aria-busy="true"
                data-testid="facet-values-loading"
            >
                <Skeleton className="h-5" />
                <Skeleton className="h-5" />
            </div>
        );
    }

    const pending = isFetching || debounced !== trimmed;

    return (
        <div
            aria-busy={pending}
            className={cn('transition-opacity', pending && 'opacity-60')}
        >
            {data.buckets.length > 0 ? (
                <ul className="space-y-0.5">
                    {data.buckets.map(bucket => {
                        const {value, label} = resolveBucket(bucket);
                        const key = String(value);

                        return (
                            <li key={key}>
                                <BucketRow
                                    bucket={bucket}
                                    facet={facet}
                                    label={collectionName(bucket)}
                                    path={bucketPath(bucket)}
                                    title={label}
                                    selected={hasValue(key as ScalarValue)}
                                    onToggle={() =>
                                        toggleValue(key as ScalarValue)
                                    }
                                />
                            </li>
                        );
                    })}
                </ul>
            ) : (
                <p className="px-1.5 py-1 text-xs text-muted-foreground">
                    {t('common.no_match', 'No match')}
                </p>
            )}
            {data.hasMore ? (
                <p className="px-1.5 py-1 text-xs text-muted-foreground">
                    {t(
                        'facets.search_more',
                        'Refine the search to see more values'
                    )}
                </p>
            ) : null}
        </div>
    );
}
