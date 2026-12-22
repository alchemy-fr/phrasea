import {describe, expect, it} from 'vitest';
import {bucketPath, collectionName} from './buckets';

describe('bucketPath', () => {
    it('gives the parents of a collection', () => {
        const bucket = {
            key: {value: '1', label: 'A / B / C', item: {name: 'C'}},
            doc_count: 1,
        };

        expect(collectionName(bucket)).toBe('C');
        expect(bucketPath(bucket)).toBe('A / B');
    });

    it('is empty at the top', () => {
        expect(
            bucketPath({
                key: {value: '1', label: 'A / B', item: {name: 'A / B'}},
                doc_count: 1,
            })
        ).toBeUndefined();
        expect(
            bucketPath({
                key: {value: '1', label: 'Monde', item: {path: []}},
                doc_count: 1,
            })
        ).toBeUndefined();
        expect(bucketPath({key: 'a / b', doc_count: 1})).toBeUndefined();
    });

    it('gives the parents of an entity', () => {
        expect(
            bucketPath({
                key: {
                    value: '1',
                    label: 'Paris',
                    item: {path: ['France', 'Île-de-France']},
                },
                doc_count: 1,
            })
        ).toBe('France / Île-de-France');
    });
});
