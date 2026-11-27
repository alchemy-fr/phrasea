import {describe, expect, it} from 'vitest';
import type {Asset, AttributeDefinition} from '@/types/api';
import {AssetType, AttributeType} from '@/types/api';
import {NO_LOCALE} from '@/lib/utils/locale';
import {applyTemplateValues, type ValueMap} from './applyTemplate';

function definition(
    id: string,
    overrides: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id,
        name: id,
        type: AttributeType.Text,
        multiple: false,
        translatable: false,
        canEdit: true,
        editable: true,
        editableInGui: true,
        target: AssetType.Both,
        ...overrides,
    } as AttributeDefinition;
}

function asset(id: string, story = false): Asset {
    return {
        id,
        ...(story ? {storyCollection: {id: `c-${id}`}} : {}),
    } as unknown as Asset;
}

const keywords = definition('keywords', {multiple: true});
const title = definition('title');
const description = definition('description', {
    translatable: true,
    locales: ['en', 'fr'],
});
const count = definition('count', {type: AttributeType.Number});
const storyOnly = definition('story-only', {target: AssetType.Story});
const locked = definition('locked', {canEdit: false});

const definitions = [keywords, title, description, count, storyOnly, locked];
const assets = [asset('a1'), asset('a2'), asset('a3')];

function initialValues(): ValueMap {
    return {
        a1: {
            keywords: {[NO_LOCALE]: ['red', 'blue']},
            title: {[NO_LOCALE]: ['Old']},
        },
        a2: {keywords: {[NO_LOCALE]: ['green']}},
        a3: {},
    };
}

const all = {definitions, assets, targetIds: ['a1', 'a2', 'a3']};

describe('applyTemplateValues', () => {
    it('adds the multiple values without duplicate, keeping the existing ones in order', () => {
        const result = applyTemplateValues(
            initialValues(),
            [
                {definition: {id: 'keywords'}, value: 'blue'},
                {definition: {id: 'keywords'}, value: 'yellow'},
                {definitionId: 'keywords', value: 'red'},
                {definitionId: 'keywords', value: 'yellow'},
            ],
            all
        );

        expect(result.values.a1.keywords[NO_LOCALE]).toEqual([
            'red',
            'blue',
            'yellow',
        ]);
        expect(result.values.a2.keywords[NO_LOCALE]).toEqual([
            'green',
            'blue',
            'yellow',
            'red',
        ]);
        expect(result.values.a3.keywords[NO_LOCALE]).toEqual([
            'blue',
            'yellow',
            'red',
        ]);
        expect(result.applied).toBe(3);
        expect(result.assets).toBe(3);
    });

    it('replaces a single value with the last one of the template', () => {
        const result = applyTemplateValues(
            initialValues(),
            [
                {definitionId: 'title', value: 'First'},
                {definitionId: 'title', value: 'New'},
            ],
            all
        );

        expect(result.values.a1.title[NO_LOCALE]).toEqual(['New']);
        expect(result.values.a2.title[NO_LOCALE]).toEqual(['New']);
        expect(result.values.a3.title[NO_LOCALE]).toEqual(['New']);
        // Untouched attributes
        expect(result.values.a1.keywords[NO_LOCALE]).toEqual(['red', 'blue']);
    });

    it('only changes the target assets eligible for the definition', () => {
        const values = initialValues();
        const result = applyTemplateValues(
            values,
            [
                {definitionId: 'title', value: 'New'},
                {definitionId: 'story-only', value: 'Story'},
            ],
            {
                definitions,
                assets: [...assets, asset('s1', true)],
                targetIds: ['a2', 's1'],
            }
        );

        expect(result.values.a1).toEqual(values.a1);
        expect(result.values.a2.title[NO_LOCALE]).toEqual(['New']);
        expect(result.values.a2['story-only']).toBeUndefined();
        expect(result.values.s1['story-only'][NO_LOCALE]).toEqual(['Story']);
        expect(result.values.s1.title[NO_LOCALE]).toEqual(['New']);
        expect(result.applied).toBe(3);
        expect(result.assets).toBe(2);
    });

    it('skips the unknown and not editable definitions', () => {
        const values = initialValues();
        const result = applyTemplateValues(
            values,
            [
                {definitionId: 'unknown', value: 'x'},
                {definitionId: 'locked', value: 'y'},
                {value: 'z'},
            ],
            all
        );

        expect(result.values).toEqual(values);
        expect(result.applied).toBe(0);
        expect(result.skipped).toBe(3);
    });

    it('keeps the template locale of a translatable definition only', () => {
        const result = applyTemplateValues(
            {},
            [
                {definitionId: 'description', locale: 'fr', value: 'Bonjour'},
                {definitionId: 'description', value: 'Neutral'},
                {definitionId: 'title', locale: 'fr', value: 'Titre'},
            ],
            {definitions, assets, targetIds: ['a1']}
        );

        expect(result.values.a1.description).toEqual({
            fr: ['Bonjour'],
            [NO_LOCALE]: ['Neutral'],
        });
        expect(result.values.a1.title).toEqual({[NO_LOCALE]: ['Titre']});
    });

    it('normalizes the values and ignores the empty ones', () => {
        const result = applyTemplateValues(
            {},
            [
                {definitionId: 'count', value: '12'},
                {definitionId: 'title', value: ''},
                {definitionId: 'keywords', value: undefined},
            ],
            {definitions, assets, targetIds: ['a1']}
        );

        expect(result.values.a1).toEqual({count: {[NO_LOCALE]: [12]}});
        expect(result.applied).toBe(1);
        expect(result.skipped).toBe(0);
    });

    it('does not mutate its input and applies nothing already present', () => {
        const values = initialValues();
        const snapshot = structuredClone(values);
        const result = applyTemplateValues(
            values,
            [
                {definitionId: 'keywords', value: 'red'},
                {definitionId: 'title', value: 'Old'},
            ],
            {definitions, assets, targetIds: ['a1']}
        );

        expect(values).toEqual(snapshot);
        expect(result.values).toEqual(snapshot);
        expect(result.values).not.toBe(values);
        expect(result.applied).toBe(0);
        expect(result.assets).toBe(0);

        const changed = applyTemplateValues(
            values,
            [{definitionId: 'keywords', value: 'pink'}],
            all
        );
        expect(values).toEqual(snapshot);
        expect(changed.values.a1.keywords[NO_LOCALE]).toEqual([
            'red',
            'blue',
            'pink',
        ]);
    });
});
