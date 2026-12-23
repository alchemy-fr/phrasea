import {describe, expect, it} from 'vitest';
import {createI18n} from '@/i18n';
import type {AttributeDefinition} from '@/types/api';
import {AssetType, AttributeType} from '@/types/api';
import {NO_LOCALE} from '@/lib/utils/locale';
import type {ValueMap} from './applyTemplate';
import {getBatchLimitViolations} from './batchLimits';

const {t} = createI18n('en');

function definition(
    id: string,
    props: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id,
        name: id,
        type: AttributeType.Text,
        multiple: false,
        allowInvalid: false,
        canEdit: true,
        editable: true,
        editableInGui: true,
        target: AssetType.Both,
        ...props,
    } as AttributeDefinition;
}

const keywords = definition('keywords', {
    type: AttributeType.Keyword,
    multiple: true,
    minEntries: 2,
    maxEntries: 3,
});
const title = definition('title', {maxLength: 5});

function values(
    definitionId: string,
    byAsset: Record<string, Record<string, unknown[]>>
): ValueMap {
    return Object.fromEntries(
        Object.entries(byAsset).map(([assetId, byLocale]) => [
            assetId,
            {[definitionId]: byLocale},
        ])
    );
}

describe('getBatchLimitViolations', () => {
    it('finds nothing in an unchanged batch, whatever the assets hold', () => {
        const remote = values('keywords', {
            a1: {[NO_LOCALE]: ['one']},
            a2: {[NO_LOCALE]: []},
        });

        expect(
            getBatchLimitViolations(
                structuredClone(remote),
                remote,
                [keywords],
                t
            )
        ).toEqual([]);
    });

    it('names the attribute and counts the assets out of its number of values', () => {
        const remote = values('keywords', {
            a1: {[NO_LOCALE]: ['one', 'two']},
            a2: {[NO_LOCALE]: ['one', 'two']},
            a3: {[NO_LOCALE]: ['one', 'two']},
        });
        const after = values('keywords', {
            a1: {[NO_LOCALE]: ['one']},
            a2: {[NO_LOCALE]: ['one', 'two', 'three', 'four']},
            a3: {[NO_LOCALE]: ['one', 'two', 'three']},
        });

        expect(
            getBatchLimitViolations(after, remote, [keywords, title], t)
        ).toEqual([
            {
                definition: keywords,
                message: 'Not enough values: 1, 2 at least',
                assets: 2,
            },
        ]);
    });

    it('refuses to empty an attribute with a minimum', () => {
        const remote = values('keywords', {
            a1: {[NO_LOCALE]: ['one', 'two']},
        });
        const after = values('keywords', {a1: {[NO_LOCALE]: []}});

        expect(getBatchLimitViolations(after, remote, [keywords], t)).toEqual([
            {
                definition: keywords,
                message: 'This attribute is mandatory: 2 values at least',
                assets: 1,
            },
        ]);
    });

    it('counts the values of each language on their own', () => {
        const remote = values('keywords', {a1: {en: ['one', 'two']}});

        expect(
            getBatchLimitViolations(
                values('keywords', {a1: {en: ['one', 'two'], fr: ['un']}}),
                remote,
                [keywords],
                t
            )
        ).toEqual([
            {
                definition: keywords,
                message: 'Not enough values: 1, 2 at least',
                assets: 1,
            },
        ]);
        expect(
            getBatchLimitViolations(
                values('keywords', {
                    a1: {en: ['one', 'two'], fr: ['un', 'deux'], de: []},
                }),
                remote,
                [keywords],
                t
            )
        ).toEqual([]);
    });

    it('checks the written values only', () => {
        const remote = values('title', {
            a1: {[NO_LOCALE]: ['far too long']},
            a2: {[NO_LOCALE]: ['short']},
        });
        const after = values('title', {
            a1: {[NO_LOCALE]: ['far too long']},
            a2: {[NO_LOCALE]: ['longer']},
        });

        expect(getBatchLimitViolations(after, remote, [title], t)).toEqual([
            {
                definition: title,
                message: 'This value is too long: 6 characters, 5 at most',
                assets: 1,
            },
        ]);
    });

    it('lets the API flag the values of a definition allowing invalid ones', () => {
        const lenient = {...title, allowInvalid: true};

        expect(
            getBatchLimitViolations(
                values('title', {a1: {[NO_LOCALE]: ['far too long']}}),
                values('title', {a1: {[NO_LOCALE]: []}}),
                [lenient],
                t
            )
        ).toEqual([]);
    });
});
