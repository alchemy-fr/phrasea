import type {AttributeDefinitionOrBuiltIn, SearchSuggestion} from '@/types/api';
import {apiItemToValueSuggestion, ValueSuggestion} from './filterSuggestions';

export type GroupedSuggestion = {
    /** The first suggestion of the group, the most frequent one */
    suggestion: SearchSuggestion;
    /** One filter per attribute holding the value, in order of appearance */
    filters: ValueSuggestion[];
};

const OBJECT_KINDS: SearchSuggestion['t'][] = [
    'collection',
    'workspace',
    'asset',
];

/** The suggestion is an attribute value: its `t` is the id of the definition */
export function isAttributeValue(suggestion: SearchSuggestion): boolean {
    return !OBJECT_KINDS.includes(suggestion.t);
}

/**
 * The API lists a value once per definition holding it: one line per value
 * here, with a filter per attribute. A condition targets the slug of the
 * definition, so the same slug in several workspaces is a single filter.
 */
export function groupValueSuggestions(
    suggestions: SearchSuggestion[],
    definitionsById: Record<string, AttributeDefinitionOrBuiltIn | undefined>
): GroupedSuggestion[] {
    const groups: GroupedSuggestion[] = [];
    const byName = new Map<string, GroupedSuggestion>();

    for (const suggestion of suggestions) {
        if (!isAttributeValue(suggestion)) {
            groups.push({suggestion, filters: []});
            continue;
        }

        const name = suggestion.name.trim().toLocaleLowerCase();
        let group = byName.get(name);
        if (!group) {
            group = {suggestion, filters: []};
            byName.set(name, group);
            groups.push(group);
        }

        const definition = definitionsById[suggestion.t];
        const filter = definition
            ? apiItemToValueSuggestion(suggestion, definition)
            : null;
        if (filter && !group.filters.some(f => f.field === filter.field)) {
            group.filters.push(filter);
        }
    }

    return groups;
}
