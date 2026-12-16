import {beforeEach, describe, expect, it, vi} from 'vitest';

const get = vi.fn();
const post = vi.fn();

vi.mock('./http', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: (...args: unknown[]) => post(...args),
    },
}));

import {
    ASSET_IDS_CHUNK,
    getAssetsByIds,
    runQuarantineBatch,
    searchAssets,
} from './assets';

function idList(count: number): string[] {
    return Array.from({length: count}, (_, i) => `id-${i}`);
}

describe('searchAssets', () => {
    beforeEach(() => {
        get.mockReset();
        get.mockResolvedValue({totalItems: 0, member: []});
    });

    it('refuses the facets unless told to ask for them', async () => {
        const result = await searchAssets({query: 'foo'});

        expect(get.mock.calls[0][1].params).toEqual({
            query: 'foo',
            facets: false,
        });
        expect(result.facets).toEqual({});
    });

    it('asks for the facets of a first page', async () => {
        await searchAssets({query: 'foo', facets: true});

        expect(get.mock.calls[0][1].params).toEqual({
            query: 'foo',
            facets: true,
        });
    });

    it('refuses the facets of a next page, whose URL carries the search', async () => {
        await searchAssets({url: '/assets?query=foo&facets=true&page=2'});
        await searchAssets({url: '/assets?facets=true'});
        await searchAssets({url: '/assets?facets=true&page=3', facets: false});
        await searchAssets({url: '/assets?page=2'});
        await searchAssets({url: '/assets'});
        await searchAssets({url: '/assets?facets=false&page=2', facets: true});

        expect(get.mock.calls.map(c => c[0])).toEqual([
            '/assets?query=foo&page=2&facets=false',
            '/assets?facets=false',
            '/assets?page=3&facets=false',
            '/assets?page=2&facets=false',
            '/assets?facets=false',
            '/assets?page=2&facets=true',
        ]);
    });
});

describe('getAssetsByIds', () => {
    beforeEach(() => {
        get.mockReset();
        get.mockImplementation(
            (_url: string, {params}: {params: {ids: string[]}}) =>
                Promise.resolve({
                    totalItems: params.ids.length,
                    member: params.ids.map(id => ({id})),
                })
        );
    });

    it('splits the ids into requests of at most one chunk', async () => {
        const ids = idList(ASSET_IDS_CHUNK * 2 + 3);

        const assets = await getAssetsByIds(ids);

        expect(get).toHaveBeenCalledTimes(3);
        const sent = get.mock.calls.map(c => c[1].params);
        expect(sent.map(p => p.ids.length)).toEqual([
            ASSET_IDS_CHUNK,
            ASSET_IDS_CHUNK,
            3,
        ]);
        sent.forEach(p => expect(p.limit).toBe(p.ids.length));
        expect(assets.map(a => a.id)).toEqual(ids);
    });

    it('applies the options to every chunk', async () => {
        const signal = new AbortController().signal;

        await getAssetsByIds(
            idList(ASSET_IDS_CHUNK + 1),
            {query: 'foo'},
            signal
        );

        get.mock.calls.forEach(c => {
            expect(c[1].params.query).toBe('foo');
            expect(c[1].signal).toBe(signal);
        });
    });

    it('sends no request without ids', async () => {
        expect(await getAssetsByIds([])).toEqual([]);
        expect(get).not.toHaveBeenCalled();
    });
});

describe('runQuarantineBatch', () => {
    beforeEach(() => {
        post.mockReset();
    });

    const items = (count: number) => idList(count).map(id => ({id}));
    const processed = (ids: {id: string}[]) => ({
        results: ids.map(({id}) => ({id, status: 'processed'})),
        processed: ids.length,
        skipped: 0,
        failed: 0,
    });

    it('keeps the outcome of the slices run before a failing one', async () => {
        post.mockImplementationOnce((_url, body) =>
            Promise.resolve(processed(body.items))
        );
        post.mockRejectedValueOnce(new Error('Bad Gateway'));

        const result = await runQuarantineBatch({
            action: 'bypass',
            items: items(150),
        });

        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.calls[1][1].items).toHaveLength(50);
        expect(result).toMatchObject({processed: 100, skipped: 0, failed: 50});
        expect(result.results).toHaveLength(150);
        expect(result.results[100]).toEqual({
            id: 'id-100',
            status: 'failed',
            reason: 'error',
        });
    });

    it('rejects when every slice failed', async () => {
        post.mockRejectedValue(new Error('Bad Gateway'));

        await expect(
            runQuarantineBatch({action: 'bypass', items: items(3)})
        ).rejects.toThrow('Bad Gateway');
    });
});
