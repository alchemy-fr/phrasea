import {beforeEach, describe, expect, it, vi} from 'vitest';

const get = vi.fn();
const post = vi.fn();

import {
    getAttributeVersions,
    RESTORE_CHUNK_SIZE,
    restoreAttributes,
    restoreAttributesAll,
} from './attributeVersions';

vi.mock('./http', async importOriginal => {
    const actual = await importOriginal<typeof import('./http')>();

    return {
        ...actual,
        api: {
            get: (...args: unknown[]) => get(...args),
            post: (...args: unknown[]) => post(...args),
        },
    };
});

const result = (over: Record<string, unknown> = {}) => ({
    assets: 1,
    changes: 2,
    conflicts: 0,
    notEditable: 0,
    unchanged: 1,
    unavailable: 0,
    next: null,
    truncated: false,
    ...over,
});

describe('getAttributeVersions', () => {
    beforeEach(() => {
        get.mockReset();
        get.mockResolvedValue({
            totalItems: 3,
            member: [{id: 'v1'}],
            view: {next: '/attribute-versions?assetId=a1&page=2'},
        });
    });

    it('lists the versions of an asset', async () => {
        const page = await getAttributeVersions('a1');

        expect(get).toHaveBeenCalledWith('/attribute-versions', {
            params: {assetId: 'a1'},
        });
        expect(page.items.map(i => i.id)).toEqual(['v1']);
        expect(page.next).toBe('/attribute-versions?assetId=a1&page=2');
    });

    it('follows the next link', async () => {
        await getAttributeVersions('a1', '/attribute-versions?page=2');

        expect(get).toHaveBeenCalledWith('/attribute-versions?page=2');
    });
});

describe('restoreAttributes', () => {
    beforeEach(() => {
        post.mockReset();
    });

    it('posts the input', async () => {
        post.mockResolvedValue(result());

        await restoreAttributes({versionIds: ['v1'], dryRun: true});

        expect(post).toHaveBeenCalledWith('/attribute-versions/restore', {
            versionIds: ['v1'],
            dryRun: true,
        });
    });

    it('follows the cursor of an operation and adds up the counts', async () => {
        post.mockResolvedValueOnce(result({next: 'a5'}))
            .mockResolvedValueOnce(result({next: 'a9', conflicts: 1}))
            .mockResolvedValueOnce(result());
        const progress = vi.fn();

        const total = await restoreAttributesAll({operationId: 'op'}, progress);

        expect(post.mock.calls.map(c => c[1])).toEqual([
            {operationId: 'op'},
            {operationId: 'op', cursor: 'a5'},
            {operationId: 'op', cursor: 'a9'},
        ]);
        expect(total).toEqual(
            result({assets: 3, changes: 6, unchanged: 3, conflicts: 1})
        );
        expect(progress).toHaveBeenLastCalledWith(3, 3);
    });

    it('sends the assets of a date by chunks', async () => {
        post.mockResolvedValue(result({truncated: true}));
        const assets = Array.from(
            {length: RESTORE_CHUNK_SIZE + 2},
            (_, i) => `a${i}`
        );

        const total = await restoreAttributesAll({
            date: '2026-01-01T00:00:00.000Z',
            assets,
            dryRun: true,
        });

        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.calls[1][1]).toEqual({
            date: '2026-01-01T00:00:00.000Z',
            assets: assets.slice(RESTORE_CHUNK_SIZE),
            dryRun: true,
        });
        expect(total.changes).toBe(4);
        expect(total.truncated).toBe(true);
    });

    it('makes a single call for versions', async () => {
        post.mockResolvedValue(result({next: 'ignored'}));

        await restoreAttributesAll({versionIds: ['v1']});

        expect(post).toHaveBeenCalledTimes(1);
    });
});
