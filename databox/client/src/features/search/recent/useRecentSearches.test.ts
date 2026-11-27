import {describe, expect, it} from 'vitest';
import type {RecentSearch} from '@/types/api';
import {filterRecentSearches, isRecordableSearch} from './useRecentSearches';

function recent(
    id: string,
    query: string,
    conditions: string[] = []
): RecentSearch {
    return {
        id,
        data: {
            query,
            conditions: conditions.map((q, i) => ({id: `c${i}`, query: q})),
            sortBy: [],
        },
        usedAt: '2026-11-27T10:00:00+00:00',
    };
}

describe('filterRecentSearches', () => {
    const searches = [
        recent('1', 'Été à Paris'),
        recent('2', '', ['city = "Lyon"']),
        recent('3', 'Paris by night', ['@isStory IS true']),
    ];
    const ids = (text: string) =>
        filterRecentSearches(searches, text).map(s => s.id);

    it('keeps every search without text', () => {
        expect(ids('')).toEqual(['1', '2', '3']);
        expect(ids('   ')).toEqual(['1', '2', '3']);
    });

    it('matches the text, case and accent insensitive', () => {
        expect(ids('ETE')).toEqual(['1']);
        expect(ids('paris')).toEqual(['1', '3']);
    });

    it('matches the conditions', () => {
        expect(ids('lyon')).toEqual(['2']);
        expect(ids('isstory')).toEqual(['3']);
    });

    it('needs every word typed', () => {
        expect(ids('paris night')).toEqual(['3']);
        expect(ids('paris lyon')).toEqual([]);
    });
});

describe('isRecordableSearch', () => {
    it('needs a text or an active condition', () => {
        expect(
            isRecordableSearch({query: '', conditions: [], sortBy: []})
        ).toBe(false);
        expect(
            isRecordableSearch({query: '  ', conditions: [], sortBy: []})
        ).toBe(false);
        expect(
            isRecordableSearch({query: 'cats', conditions: [], sortBy: []})
        ).toBe(true);
        expect(
            isRecordableSearch({
                query: '',
                conditions: [
                    {id: 'a', query: 'x = 1', disabled: true},
                    {id: 'b', query: ''},
                ],
                sortBy: [],
            })
        ).toBe(false);
        expect(
            isRecordableSearch({
                query: '',
                conditions: [{id: 'a', query: 'x = 1', inversed: true}],
                sortBy: [],
            })
        ).toBe(true);
    });
});
