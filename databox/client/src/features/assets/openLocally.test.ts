import {describe, expect, it} from 'vitest';
import {buildOpenLocallyUrl} from './openLocally';

describe('buildOpenLocallyUrl', () => {
    it('links the source of the asset', () => {
        expect(
            buildOpenLocallyUrl('https://api-databox.example.com/', 'a-1')
        ).toBe(
            'phrasea://open?server=https%3A%2F%2Fapi-databox.example.com&asset=a-1'
        );
    });

    it('links a rendition', () => {
        const url = new URL(
            buildOpenLocallyUrl('https://api.example.com/v1', 'a 1', 'r&2')
        );
        expect(url.protocol).toBe('phrasea:');
        expect(url.searchParams.get('server')).toBe(
            'https://api.example.com/v1'
        );
        expect(url.searchParams.get('asset')).toBe('a 1');
        expect(url.searchParams.get('rendition')).toBe('r&2');
    });
});
