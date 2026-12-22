import {describe, expect, it} from 'vitest';
import {dispositionFilename} from './assetAudit';

describe('dispositionFilename', () => {
    it('reads the name, encoded or not', () => {
        expect(
            dispositionFilename('attachment; filename=Sunset-history.csv')
        ).toBe('Sunset-history.csv');
        expect(
            dispositionFilename('attachment; filename="My asset-history.csv"')
        ).toBe('My asset-history.csv');
        expect(
            dispositionFilename(
                "attachment; filename=Ete-history.csv; filename*=utf-8''%C3%89t%C3%A9-history.csv"
            )
        ).toBe('Été-history.csv');
        expect(dispositionFilename(null)).toBeUndefined();
    });
});
