import {describe, expect, it} from 'vitest';
import {nextBatchDefinition} from './batchTabbing';

const definitions = [
    {id: 'a', canEdit: true},
    {id: 'locked', canEdit: false},
    {id: 'b', canEdit: true},
    {id: 'c', canEdit: true},
];

describe('nextBatchDefinition', () => {
    it('goes to the next attribute', () => {
        expect(nextBatchDefinition(definitions, 'b', false, false)).toEqual({
            type: 'go',
            id: 'c',
        });
    });

    it('goes to the previous attribute', () => {
        expect(nextBatchDefinition(definitions, 'c', true, false)).toEqual({
            type: 'go',
            id: 'b',
        });
    });

    it('wraps around the list', () => {
        expect(nextBatchDefinition(definitions, 'c', false, false)).toEqual({
            type: 'go',
            id: 'a',
        });
        expect(nextBatchDefinition(definitions, 'a', true, false)).toEqual({
            type: 'go',
            id: 'c',
        });
    });

    it('skips an attribute the user cannot edit', () => {
        expect(nextBatchDefinition(definitions, 'a', false, false)).toEqual({
            type: 'go',
            id: 'b',
        });
        expect(nextBatchDefinition(definitions, 'b', true, false)).toEqual({
            type: 'go',
            id: 'a',
        });
    });

    it('loads the next definitions from the last loaded one', () => {
        expect(nextBatchDefinition(definitions, 'c', false, true)).toEqual({
            type: 'load-more',
        });
        // Not on the way back, nor before the last one
        expect(nextBatchDefinition(definitions, 'a', true, true)).toEqual({
            type: 'go',
            id: 'c',
        });
        expect(nextBatchDefinition(definitions, 'b', false, true)).toEqual({
            type: 'go',
            id: 'c',
        });
    });

    it('stays on the only attribute the user can edit', () => {
        expect(
            nextBatchDefinition(definitions.slice(0, 2), 'a', false, false)
        ).toEqual({type: 'go', id: 'a'});
    });

    it('does nothing when the current attribute is not in the list', () => {
        expect(
            nextBatchDefinition(definitions, 'locked', false, false)
        ).toBeUndefined();
        expect(
            nextBatchDefinition(definitions, undefined, false, true)
        ).toBeUndefined();
        expect(nextBatchDefinition([], 'a', false, true)).toBeUndefined();
    });
});
