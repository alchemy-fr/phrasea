import {afterEach, describe, expect, it} from 'vitest';
import {cleanup, render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {AttributeType, type BuiltInAttribute} from '@/types/api';
import {seedDefinitions} from '@/features/attributes/definitionsStore';
import {useEntitiesStore} from '../entitiesStore';
import {parseAQL} from '../aql/parser';
import {HumanizedExpression, InversedExpression} from './SearchConditionChip';

function renderCondition(query: string, lng = 'en', inversed = false) {
    return render(
        <I18nextProvider i18n={createI18n(lng)}>
            <InversedExpression inversed={inversed}>
                <HumanizedExpression expression={parseAQL(query)!.expression} />
            </InversedExpression>
        </I18nextProvider>
    );
}

describe('@similar condition', () => {
    afterEach(() => {
        cleanup();
        useEntitiesStore.setState({index: {}});
        seedDefinitions({builtIn: []});
    });

    it('shows the reference asset, its thumbnail and no operator', () => {
        seedDefinitions({
            builtIn: [
                {
                    id: '@similar',
                    slug: '@similar',
                    searchSlug: '@similar',
                    name: 'Similar to',
                    type: AttributeType.Asset,
                    builtIn: true,
                    enabled: true,
                } as unknown as BuiltInAttribute,
            ],
        });
        useEntitiesStore.setState({
            index: {
                '/assets/a1': {
                    id: 'a1',
                    name: 'Sunset',
                    thumbnail: {
                        file: {url: 'https://files/a1.png', type: 'image/png'},
                    },
                },
            },
        });

        const {container} = renderCondition('@similar = "a1"');

        expect(container.textContent).toBe('Similar to Sunset');
        expect(
            screen.getByTestId('similar-asset-thumb').getAttribute('src')
        ).toBe('https://files/a1.png');
    });

    it('shows no thumbnail when the asset has none', () => {
        useEntitiesStore.setState({
            index: {'/assets/a2': {id: 'a2', name: 'Report', thumbnail: null}},
        });

        renderCondition('@similar = "a2"');

        expect(screen.queryByTestId('similar-asset-thumb')).toBeNull();
    });
});

describe('@visual condition', () => {
    afterEach(() => {
        cleanup();
        seedDefinitions({builtIn: []});
    });

    it('shows the phrase without any operator', () => {
        seedDefinitions({
            builtIn: [
                {
                    id: '@visual',
                    slug: '@visual',
                    searchSlug: '@visual',
                    name: 'visual',
                    displayName: 'Image content',
                    type: AttributeType.Keyword,
                    builtIn: true,
                    enabled: true,
                } as unknown as BuiltInAttribute,
            ],
        });

        const {container} = renderCondition(
            '@visual = "a man with a \\"blue\\" helmet"'
        );

        expect(container.textContent).toBe(
            'Image content: a man with a "blue" helmet'
        );
    });
});

describe('logical keywords', () => {
    afterEach(cleanup);

    const text = (...args: Parameters<typeof renderCondition>) =>
        renderCondition(...args).container.textContent;

    it('are translated', () => {
        expect(text('a = "1" AND b = "2"', 'fr')).toBe(
            'a Est "1" ET b Est "2"'
        );
        expect(text('a = "1" OR b = "2"', 'fr')).toBe('a Est "1" OU b Est "2"');
        expect(text('NOT a = "1"', 'fr')).toBe('NON a Est "1"');
        expect(text('a = "1"', 'fr', true)).toBe('NON (a Est "1")');
        expect(text('a BETWEEN 1 AND 2', 'fr')).toMatch(/ 1 ET 2$/);
    });

    it('are the ones of AQL in English', () => {
        expect(text('a = "1" AND b = "2"')).toBe('a Is "1" AND b Is "2"');
        expect(text('a = "1"', 'en', true)).toBe('NOT (a Is "1")');
        expect(text('a BETWEEN 1 AND 2')).toMatch(/ 1 AND 2$/);
    });
});
