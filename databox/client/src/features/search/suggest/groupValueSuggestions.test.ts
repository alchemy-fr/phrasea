import {describe, expect, it} from 'vitest';
import {
    AttributeDefinition,
    AttributeType,
    SearchSuggestion,
} from '@/types/api';
import {groupValueSuggestions} from './groupValueSuggestions';

function definition(
    id: string,
    slug: string,
    type = AttributeType.Text
): AttributeDefinition {
    return {
        id,
        name: slug,
        slug,
        searchSlug: `${slug}_${type}_s`,
        displayName: slug,
        type,
        enabled: true,
        searchable: true,
    } as AttributeDefinition;
}

const definitions = Object.fromEntries(
    [
        definition('city-1', 'city'),
        definition('city-2', 'city'),
        definition('title-1', 'title'),
        definition('place-1', 'place', AttributeType.Entity),
    ].map(d => [d.id, d])
);

function value(
    t: string,
    name: string,
    extra: Partial<SearchSuggestion> = {}
): SearchSuggestion {
    return {id: `${t}-${name}`, name, hl: name, t, tName: t, ...extra};
}

/** Names of the lines, with the conditions of their filters */
function summary(suggestions: SearchSuggestion[]): [string, string[]][] {
    return groupValueSuggestions(suggestions, definitions).map(g => [
        g.suggestion.name,
        g.filters.map(f => f.query),
    ]);
}

describe('groupValueSuggestions', () => {
    it('groups a value held by several attributes, in order of appearance', () => {
        const first = value('city-1', 'Paris', {hl: '[hl]Par[/hl]is'});
        const groups = groupValueSuggestions(
            [first, value('city-1', 'Parma'), value('title-1', 'Paris')],
            definitions
        );

        expect(groups.map(g => g.suggestion.name)).toEqual(['Paris', 'Parma']);
        expect(groups[0].suggestion).toBe(first);
        expect(groups[0].filters.map(f => f.query)).toEqual([
            'city IS "Paris"',
            'title IS "Paris"',
        ]);
    });

    it('has one filter for the same slug in several workspaces', () => {
        expect(
            summary([value('city-1', 'Paris'), value('city-2', 'Paris')])
        ).toEqual([['Paris', ['city IS "Paris"']]]);
    });

    it('ignores the case and the surrounding spaces', () => {
        expect(
            summary([value('city-1', 'Paris'), value('title-1', ' PARIS ')])
        ).toEqual([['Paris', ['city IS "Paris"', 'title IS " PARIS "']]]);
    });

    it('leaves the collections, workspaces and assets in place', () => {
        expect(
            summary([
                value('collection', 'Paris'),
                value('city-1', 'Paris'),
                value('workspace', 'Paris'),
                value('title-1', 'Paris'),
                value('asset', 'Paris'),
            ])
        ).toEqual([
            ['Paris', []],
            ['Paris', ['city IS "Paris"', 'title IS "Paris"']],
            ['Paris', []],
            ['Paris', []],
        ]);
    });

    it('filters on the entity of an entity value, the first one of a slug', () => {
        expect(
            summary([
                value('place-1', 'Paris', {entityId: 'e1'}),
                value('place-1', 'Paris', {entityId: 'e2'}),
            ])
        ).toEqual([['Paris', ['place IS "e1"']]]);
        expect(summary([value('place-1', 'Paris')])).toEqual([['Paris', []]]);
    });

    it('has no filter for an unknown definition', () => {
        expect(
            summary([value('unknown', 'Paris'), value('title-1', 'Paris')])
        ).toEqual([['Paris', ['title IS "Paris"']]]);
    });
});
