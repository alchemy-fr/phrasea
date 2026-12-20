import {describe, expect, it} from 'vitest';
import {
    conditionQuery,
    fileSearchState,
    paramsToSearchState,
    searchChecksum,
    searchStateToParams,
    similarSearchState,
    visualCondition,
} from './searchState';
import {parseAQL} from './aql/parser';

describe('inverted conditions', () => {
    const condition = {id: 'c', query: 'a = 1 OR b = 2'};

    it('negates the whole query', () => {
        expect(conditionQuery(condition)).toBe('a = 1 OR b = 2');
        expect(conditionQuery({...condition, inversed: true})).toBe(
            'NOT (a = 1 OR b = 2)'
        );
    });

    it('changes the search checksum', () => {
        const state = {query: '', sortBy: [], conditions: [condition]};
        expect(
            searchChecksum({
                ...state,
                conditions: [{...condition, inversed: true}],
            })
        ).not.toBe(searchChecksum(state));
    });
});

describe('similarity search', () => {
    it('searches the similar assets alone, by score', () => {
        const state = similarSearchState('a"b');
        expect(state).toEqual({
            query: '',
            conditions: [{id: '@similar', query: '@similar = "a\\"b"'}],
            sortBy: [],
        });
        expect(paramsToSearchState(searchStateToParams(state))).toMatchObject(
            state
        );
    });
});

describe('visual search', () => {
    it('escapes the phrase, through the URL included', () => {
        const condition = visualCondition('a "red" \\ car: 50% & more!');
        expect(condition).toEqual({
            id: '@visual',
            query: '@visual = "a \\"red\\" \\\\ car: 50% & more!"',
        });

        const ast = parseAQL(condition.query, true);
        expect(ast?.expression).toMatchObject({
            leftOperand: {field: '@visual'},
            rightOperand: {literal: 'a "red" \\ car: 50% & more!'},
        });

        const state = {query: '', conditions: [condition], sortBy: []};
        expect(
            paramsToSearchState(
                new URLSearchParams(searchStateToParams(state).toString())
            )
        ).toMatchObject(state);
    });
});

describe('file search', () => {
    it('searches the assets using the file, in the default order', () => {
        const state = fileSearchState('f1');
        expect(state).toEqual({
            query: '',
            conditions: [{id: '@fileId', query: '@fileId = "f1"'}],
            sortBy: [],
        });
        expect(paramsToSearchState(searchStateToParams(state))).toMatchObject(
            state
        );
    });
});
