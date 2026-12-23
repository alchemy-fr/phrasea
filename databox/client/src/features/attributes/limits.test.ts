import {describe, expect, it} from 'vitest';
import {createI18n} from '@/i18n';
import {
    AssetType,
    AssetTypeFilter,
    type AttributeDefinition,
    AttributeType,
} from '@/types/api';
import {
    effectiveLimits,
    formatRange,
    getEntriesError,
    getEntriesErrors,
    getLimitsHelp,
    getValueLimitError,
    isMandatoryAtCreation,
    supportsLengthLimits,
    supportsValueLimits,
    valueLength,
} from './limits';

const {t} = createI18n('en');

function definition(
    props: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id: 'd',
        name: 'd',
        type: AttributeType.Text,
        multiple: false,
        enabled: true,
        editable: true,
        editableInGui: true,
        canEdit: true,
        allowInvalid: false,
        target: AssetType.Both,
        ...props,
    } as AttributeDefinition;
}

describe('limit types', () => {
    it('bounds the length of text, textarea and keyword only', () => {
        expect(
            Object.values(AttributeType).filter(supportsLengthLimits).sort()
        ).toEqual([
            AttributeType.Keyword,
            AttributeType.Text,
            AttributeType.Textarea,
        ]);
    });

    it('bounds the value of number, duration and filesize only', () => {
        expect(
            Object.values(AttributeType).filter(supportsValueLimits).sort()
        ).toEqual([
            AttributeType.Duration,
            AttributeType.FileSize,
            AttributeType.Number,
        ]);
    });

    it('ignores the limits the type or a single value has no use for', () => {
        expect(
            effectiveLimits(
                definition({
                    type: AttributeType.Number,
                    minLength: 2,
                    maxLength: 5,
                    minValue: 1,
                    minEntries: 1,
                    maxEntries: 3,
                })
            )
        ).toEqual({
            minLength: null,
            maxLength: null,
            minValue: 1,
            maxValue: null,
            minEntries: null,
            maxEntries: null,
        });
    });
});

describe('formatRange', () => {
    it.each([
        [2, 5, '2–5'],
        [3, 3, '3'],
        [2, null, '≥ 2'],
        [undefined, 100, '≤ 100'],
        [0, null, '≥ 0'],
        [null, null, ''],
    ])('%s, %s → "%s"', (min, max, expected) => {
        expect(formatRange(min, max)).toBe(expected);
    });
});

describe('getLimitsHelp', () => {
    it('tells every limit of the definition', () => {
        expect(
            getLimitsHelp(
                definition({
                    type: AttributeType.Keyword,
                    multiple: true,
                    maxLength: 100,
                    minEntries: 2,
                    maxEntries: 5,
                }),
                t
            )
        ).toBe('Characters: ≤ 100 · Number of values: 2–5');
        expect(
            getLimitsHelp(
                definition({type: AttributeType.Number, minValue: 0.5}),
                t
            )
        ).toBe('Value: ≥ 0.5');
    });

    it('is nothing without limit', () => {
        expect(getLimitsHelp(definition(), t)).toBe(undefined);
    });
});

describe('getValueLimitError', () => {
    const text = definition({minLength: 2, maxLength: 5});

    it('accepts the bounds themselves', () => {
        expect(getValueLimitError(text, 'ab', t)).toBe(undefined);
        expect(getValueLimitError(text, 'abcde', t)).toBe(undefined);
    });

    it('refuses a value too short or too long, with the bound', () => {
        expect(getValueLimitError(text, 'a', t)).toBe(
            'This value is too short: 1 character, 2 at least'
        );
        expect(getValueLimitError(text, 'abcdef', t)).toBe(
            'This value is too long: 6 characters, 5 at most'
        );
    });

    it('counts the characters of the trimmed value, an emoji for one', () => {
        expect(valueLength('  été  ')).toBe(3);
        expect(valueLength('👍🏽')).toBe(2);
        expect(valueLength('😀😀')).toBe(2);
        expect(getValueLimitError(text, '  abcde  ', t)).toBe(undefined);
        expect(getValueLimitError(text, '😀😀😀😀😀', t)).toBe(undefined);
        expect(getValueLimitError(text, 'éèàçù', t)).toBe(undefined);
    });

    it('leaves an empty value alone: it is no value', () => {
        expect(getValueLimitError(text, '', t)).toBe(undefined);
        expect(getValueLimitError(text, '   ', t)).toBe(undefined);
        expect(getValueLimitError(text, undefined, t)).toBe(undefined);
    });

    it('bounds a number, decimals, zero and negatives included', () => {
        const number = definition({
            type: AttributeType.Number,
            minValue: -1.5,
            maxValue: 10,
        });
        expect(getValueLimitError(number, -1.5, t)).toBe(undefined);
        expect(getValueLimitError(number, 0, t)).toBe(undefined);
        expect(getValueLimitError(number, 10, t)).toBe(undefined);
        expect(getValueLimitError(number, '10', t)).toBe(undefined);
        expect(getValueLimitError(number, -1.51, t)).toBe(
            'This value is too small: -1.5 at least'
        );
        expect(getValueLimitError(number, 10.01, t)).toBe(
            'This value is too large: 10 at most'
        );
        expect(getValueLimitError(number, undefined, t)).toBe(undefined);
        expect(getValueLimitError(number, '', t)).toBe(undefined);
    });

    it('applies a minimum of zero', () => {
        const positive = definition({
            type: AttributeType.Duration,
            minValue: 0,
        });
        expect(getValueLimitError(positive, 0, t)).toBe(undefined);
        expect(getValueLimitError(positive, -1, t)).toBe(
            'This value is too small: 0 at least'
        );
    });

    it('ignores the limits of another type', () => {
        expect(
            getValueLimitError(
                definition({type: AttributeType.Html, maxLength: 2}),
                'abcdef',
                t
            )
        ).toBe(undefined);
        expect(
            getValueLimitError(
                definition({type: AttributeType.Text, maxValue: 2}),
                '5',
                t
            )
        ).toBe(undefined);
    });
});

describe('getEntriesError', () => {
    const keywords = definition({
        type: AttributeType.Keyword,
        multiple: true,
        minEntries: 2,
        maxEntries: 3,
    });

    it('accepts the bounds themselves', () => {
        expect(getEntriesError(keywords, 2, t)).toBe(undefined);
        expect(getEntriesError(keywords, 3, t)).toBe(undefined);
    });

    it('refuses too few or too many values', () => {
        expect(getEntriesError(keywords, 1, t)).toBe(
            'Not enough values: 1, 2 at least'
        );
        expect(getEntriesError(keywords, 4, t)).toBe(
            'Too many values: 4, 3 at most'
        );
    });

    it('makes the attribute mandatory with a minimum', () => {
        expect(getEntriesError(keywords, 0, t)).toBe(
            'This attribute is mandatory: 2 values at least'
        );
        expect(getEntriesError({...keywords, minEntries: 1}, 0, t)).toBe(
            'This attribute is mandatory: 1 value at least'
        );
        expect(getEntriesError({...keywords, minEntries: 0}, 0, t)).toBe(
            undefined
        );
    });

    it('does not count the values of a single valued attribute', () => {
        expect(getEntriesError({...keywords, multiple: false}, 0, t)).toBe(
            undefined
        );
    });
});

describe('getEntriesErrors', () => {
    const keywords = definition({
        type: AttributeType.Keyword,
        multiple: true,
        minEntries: 2,
        maxEntries: 3,
    });

    it('judges each filled language, not the empty ones', () => {
        expect(
            getEntriesErrors(keywords, {en: 2, fr: 0, de: 1, es: 4}, t)
        ).toEqual({
            locales: {
                de: 'Not enough values: 1, 2 at least',
                es: 'Too many values: 4, 3 at most',
            },
        });
    });

    it('asks for one filled language at least', () => {
        expect(getEntriesErrors(keywords, {en: 0, fr: 0}, t)).toEqual({
            all: 'This attribute is mandatory: 2 values at least',
            locales: {},
        });
        expect(getEntriesErrors(keywords, {}, t).all).toBeTruthy();
    });

    it('lets every language empty when the attribute is not asked for', () => {
        expect(getEntriesErrors(keywords, {en: 0}, t, false)).toEqual({
            all: undefined,
            locales: {},
        });
    });
});

describe('isMandatoryAtCreation', () => {
    const mandatory = definition({
        type: AttributeType.Keyword,
        multiple: true,
        minEntries: 1,
    });

    it('asks for an attribute with a minimum number of values', () => {
        expect(isMandatoryAtCreation(mandatory, AssetTypeFilter.Asset)).toBe(
            true
        );
        expect(isMandatoryAtCreation(mandatory, AssetTypeFilter.Story)).toBe(
            true
        );
    });

    it.each<[string, Partial<AttributeDefinition>]>([
        ['without minimum', {minEntries: null}],
        ['with a minimum of zero', {minEntries: 0}],
        ['single valued', {multiple: false}],
        ['disabled', {enabled: false}],
        ['not editable', {editable: false}],
        ['not editable in the interface', {editableInGui: false}],
        ['the user cannot edit', {canEdit: false}],
        ['of stories only', {target: AssetType.Story}],
        ['allowing invalid values', {allowInvalid: true}],
        ['with initial values', {initialValues: {_: '{{ file.name }}'}}],
        ['read from the metadata', {readFromMetadata: ['IPTC:Keywords']}],
    ])('does not ask for an attribute %s', (_name, props) => {
        expect(
            isMandatoryAtCreation(
                {...mandatory, ...props},
                AssetTypeFilter.Asset
            )
        ).toBe(false);
    });

    it('asks for it despite empty initial values', () => {
        expect(
            isMandatoryAtCreation(
                {...mandatory, initialValues: {}, readFromMetadata: []},
                AssetTypeFilter.Asset
            )
        ).toBe(true);
    });
});
