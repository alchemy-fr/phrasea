import {useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery} from '@tanstack/react-query';
import type {
    AttributeDefinitionOrBuiltIn,
    AttributeEntity,
    Facets,
    SearchSuggestion,
} from '@/types/api';
import {
    aqlKey,
    normalizeDefinition,
    useDefinitionsBySlug,
    useDefinitionsStore,
    useDefinitionsWithSlug,
} from '@/features/attributes/definitionsStore';
import {getAttributeDefinitionsPage} from '@/lib/api/metadata';
import {getWorkspaces} from '@/lib/api/collections';
import {debounce} from '@alchemy/ui/utils/misc';
import {
    candidateToValueSuggestion,
    clientValueSuggestions,
    isFieldToken,
    mergeValueSuggestions,
    parseSearchInput,
    rawSuggestionFor,
    suggestFields,
    SuggestionItem,
    ValueSuggestion,
} from './filterSuggestions';
import {
    fetchHierarchyValues,
    fetchRemoteValues,
    hasRemoteValues,
} from './remoteValues';
import {useGroupedSuggestions} from './useGroupedSuggestions';
import {isHierarchyEntityField} from '@/features/attributes/hierarchy/hierarchyField';
import {entityLabel} from '@/features/attributes/types/registry';
import {entityPathLabel} from '@/components/form/selects';
import {getSearchSuggestions} from '@/lib/api/assets';
import {AttributeType} from '@/types/api';

const DEBOUNCE_MS = 200;
const NO_SUGGESTIONS: SearchSuggestion[] = [];

/** An entity opened while browsing a hierarchical field: its children are listed */
export type HierarchyLevel = {id: string; label: string};

/**
 * Suggestions for the search input: fields to filter on and text terms while
 * typing a word, the values of the field once `field:` is typed. Client-side
 * items follow the input synchronously, only the API calls are debounced.
 */
export function useSearchSuggestions(
    input: string,
    {
        enabled,
        facets,
        levels = [],
    }: {
        enabled: boolean;
        facets?: Facets;
        /** The opened levels of a hierarchical field, from the top */
        levels?: HierarchyLevel[];
    }
): {
    mode: 'text' | 'field';
    /** The values of the field are browsed level by level */
    hierarchy: boolean;
    items: SuggestionItem[];
    fieldDefinition?: AttributeDefinitionOrBuiltIn;
    /** Value typed after `field:` */
    valuePrefix: string;
} {
    const {t} = useTranslation();
    const builtIn = useDefinitionsStore(s => s.builtIn);
    const [debounced, setDebounced] = useState(input);
    const setDebouncedInput = useRef(
        debounce((q: string) => setDebounced(q), DEBOUNCE_MS)
    ).current;
    useEffect(() => {
        setDebouncedInput(input);

        return () => setDebouncedInput.cancel();
    }, [input, setDebouncedInput]);

    const parsed = useMemo(() => parseSearchInput(input), [input]);
    const debouncedParsed = useMemo(
        () => parseSearchInput(debounced),
        [debounced]
    );

    const fieldSlugs = useMemo(
        () => (parsed.mode === 'field' ? [parsed.field] : []),
        [parsed]
    );
    const bySlug = useDefinitionsBySlug({slugs: fieldSlugs});
    const fieldDefinition =
        parsed.mode === 'field'
            ? (bySlug[parsed.field] ?? bySlug[`@${parsed.field}`])
            : undefined;
    // The same slug in every workspace: the values of all of them
    const sameSlug = useDefinitionsWithSlug(
        fieldDefinition && !fieldDefinition.builtIn
            ? fieldDefinition.slug
            : undefined
    );
    const debouncedFieldDefinition =
        debouncedParsed.mode === 'field'
            ? (bySlug[debouncedParsed.field] ??
              bySlug[`@${debouncedParsed.field}`])
            : undefined;

    // `@workspace:` lists the workspaces named like the value typed
    const workspacePrefix =
        enabled &&
        fieldDefinition?.type === AttributeType.Workspace &&
        debouncedParsed.mode === 'field' &&
        debouncedFieldDefinition === fieldDefinition
            ? debouncedParsed.valuePrefix.trim()
            : undefined;
    const workspaceValues = useQuery({
        queryKey: ['workspaces', 'suggest', workspacePrefix],
        queryFn: ({signal}) =>
            getWorkspaces(
                {query: workspacePrefix || undefined, limit: 20},
                signal
            ),
        enabled: workspacePrefix !== undefined,
        staleTime: 30_000,
        placeholderData: previous => previous,
        select: page => page.items,
    });
    const workspaces = workspaceValues.data;

    // Remote values are fetched for the definition of the debounced input, as
    // long as it is still the field being typed
    const remote = useMemo(
        () =>
            fieldDefinition &&
            debouncedParsed.mode === 'field' &&
            debouncedFieldDefinition === fieldDefinition &&
            hasRemoteValues(fieldDefinition)
                ? {
                      definition: fieldDefinition,
                      definitionIds: fieldDefinition.builtIn
                          ? []
                          : sameSlug.map(d => d.id),
                      prefix: debouncedParsed.valuePrefix,
                  }
                : undefined,
        [fieldDefinition, debouncedFieldDefinition, debouncedParsed, sameSlug]
    );

    // A hierarchical entity field: its levels are browsed without a prefix,
    // the matches are listed in the order of the hierarchy with one
    const hierarchyField =
        fieldDefinition && isHierarchyEntityField(fieldDefinition)
            ? fieldDefinition
            : undefined;
    const hierarchyPrefix =
        parsed.mode !== 'field' || !parsed.valuePrefix
            ? ''
            : debouncedParsed.mode === 'field' &&
                debouncedFieldDefinition === fieldDefinition
              ? debouncedParsed.valuePrefix
              : undefined;
    const levelId = levels[levels.length - 1]?.id;
    const hierarchyValues = useQuery({
        queryKey: [
            'suggest',
            'hierarchy',
            hierarchyField?.id,
            hierarchyPrefix ? {prefix: hierarchyPrefix} : {parent: levelId},
        ],
        queryFn: () =>
            fetchHierarchyValues({
                definition: hierarchyField!,
                parent: levelId,
                prefix: hierarchyPrefix!,
            }),
        enabled: enabled && !!hierarchyField && hierarchyPrefix !== undefined,
        staleTime: 30_000,
        // While typing only: an opened level never shows the former one
        placeholderData: hierarchyPrefix ? previous => previous : undefined,
    });

    const textQuery =
        parsed.mode === 'text' && debouncedParsed.mode === 'text'
            ? debouncedParsed.text
            : '';

    // The fields matching the word typed, searched by the API (the built-ins
    // are all known)
    const fieldQuery =
        parsed.mode === 'text' &&
        debouncedParsed.mode === 'text' &&
        isFieldToken(debouncedParsed.text) &&
        !debouncedParsed.text.startsWith('@')
            ? debouncedParsed.text
            : '';
    const ingest = useDefinitionsStore(s => s.ingest);
    const fieldSuggestions = useQuery({
        queryKey: ['attribute-definitions', 'suggest', fieldQuery],
        queryFn: async ({signal}) => {
            const page = await getAttributeDefinitionsPage(
                {
                    query: fieldQuery,
                    searchable: true,
                    enabled: true,
                    limit: 20,
                },
                signal
            );
            const definitions = page.items.map(normalizeDefinition);
            ingest(definitions);

            return definitions;
        },
        enabled: enabled && fieldQuery.length > 0,
        staleTime: 30_000,
        placeholderData: previous => previous,
    });

    const textSuggestions = useQuery({
        queryKey: ['suggest', textQuery],
        queryFn: ({signal}) => getSearchSuggestions(textQuery, {}, signal),
        enabled: enabled && textQuery.length > 0,
        staleTime: 30_000,
        select: r => r.items,
    });
    const textGroups = useGroupedSuggestions(
        (textQuery ? textSuggestions.data : undefined) ?? NO_SUGGESTIONS
    );

    const remoteValues = useQuery({
        queryKey: [
            'suggest',
            'values',
            remote?.definition.id,
            remote?.definitionIds,
            remote?.prefix,
        ],
        queryFn: ({signal}) => fetchRemoteValues({...remote!, signal}),
        enabled: enabled && !!remote,
        staleTime: 30_000,
    });

    const items = useMemo((): SuggestionItem[] => {
        if (!enabled) {
            return [];
        }
        if (parsed.mode === 'field') {
            if (!fieldDefinition) {
                return [];
            }
            if (hierarchyField) {
                return hierarchyItems(
                    hierarchyField,
                    parsed.valuePrefix,
                    levels,
                    hierarchyValues.data ?? []
                );
            }
            const client = clientValueSuggestions({
                definition: fieldDefinition,
                prefix: parsed.valuePrefix,
                facets,
                workspaces,
                t,
            });
            const api: ValueSuggestion[] = remote
                ? (remoteValues.data ?? [])
                      .map(candidate =>
                          candidateToValueSuggestion(fieldDefinition, candidate)
                      )
                      .filter((s): s is ValueSuggestion => s !== null)
                : [];
            const values = mergeValueSuggestions(client, api);
            const raw = rawSuggestionFor(
                fieldDefinition,
                parsed.valuePrefix,
                values
            );

            return raw ? [...values, raw] : values;
        }

        const fields = isFieldToken(parsed.text)
            ? suggestFields(parsed.text, [
                  ...builtIn,
                  ...(fieldSuggestions.data ?? []),
              ])
            : [];
        const texts = textGroups.map((group): SuggestionItem => ({
            kind: 'text',
            ...group,
        }));

        return [...fields, ...texts];
    }, [
        enabled,
        parsed,
        fieldDefinition,
        facets,
        workspaces,
        t,
        remote,
        remoteValues.data,
        builtIn,
        fieldSuggestions.data,
        textGroups,
        hierarchyField,
        levels,
        hierarchyValues.data,
    ]);

    return {
        mode: parsed.mode,
        hierarchy: parsed.mode === 'field' && !!hierarchyField,
        items,
        fieldDefinition,
        valuePrefix: parsed.mode === 'field' ? parsed.valuePrefix : '',
    };
}

function hierarchyItems(
    definition: AttributeDefinitionOrBuiltIn,
    prefix: string,
    levels: HierarchyLevel[],
    entities: AttributeEntity[]
): SuggestionItem[] {
    const depthMax = definition.builtIn
        ? null
        : definition.entityHierarchyDepthMax;
    const searching = !!prefix.trim();
    const values = entities
        .map((entity): ValueSuggestion | null => {
            const s = candidateToValueSuggestion(definition, {
                value: entity.id,
                label: entityLabel(entity),
            });

            return s
                ? {
                      ...s,
                      hierarchy: {
                          entity,
                          path: searching ? entityPathLabel(entity) : undefined,
                          selectable: !entity.placeholder,
                          // No value is below the deepest accepted level
                          canOpen:
                              !searching &&
                              (entity.childCount ?? 0) > 0 &&
                              (depthMax == null ||
                                  (entity.hierarchyDepth ?? 0) < depthMax),
                      },
                  }
                : null;
        })
        .filter((s): s is ValueSuggestion => s !== null);

    return !searching && levels.length > 0
        ? [
              {
                  kind: 'up',
                  field: aqlKey(definition),
                  label: levels.map(l => l.label).join(' / '),
              },
              ...values,
          ]
        : values;
}
