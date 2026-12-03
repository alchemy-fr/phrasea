import {describe, expect, it} from 'vitest';
import {collectionSearchQuery} from './collectionSearchQuery';

describe('collectionSearchQuery', () => {
    it('sends the trimmed text without the deleted collections', () => {
        expect(collectionSearchQuery('  foo bar ', false)).toBe('foo bar');
        expect(collectionSearchQuery('   ', false)).toBe('');
    });

    it('adds in:all with the deleted collections', () => {
        expect(collectionSearchQuery(' foo ', true)).toBe('foo in:all');
    });

    it('lists every collection when the text is empty', () => {
        expect(collectionSearchQuery('', true)).toBe('in:all');
        expect(collectionSearchQuery('  ', true)).toBe('in:all');
    });

    it('keeps a scope typed by the user', () => {
        expect(collectionSearchQuery('foo in:all', true)).toBe('foo in:all');
        expect(collectionSearchQuery('in:trash foo', true)).toBe(
            'in:trash foo'
        );
        expect(collectionSearchQuery('in:trash', true)).toBe('in:trash');
    });

    it('does not take a word containing in:all for a scope', () => {
        expect(collectionSearchQuery('join:all', true)).toBe('join:all in:all');
    });
});
