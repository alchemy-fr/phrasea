import {beforeEach, describe, expect, it, vi} from 'vitest';
import {isUuid, resolveEntityId} from './resolvePastedId';

const api = vi.hoisted(() => ({
    getAsset: vi.fn(),
    getCollection: vi.fn(),
    getWorkspace: vi.fn(),
}));

vi.mock('@/lib/api/assets', () => ({getAsset: api.getAsset}));
vi.mock('@/lib/api/collections', () => ({
    getCollection: api.getCollection,
    getWorkspace: api.getWorkspace,
}));

const uuid = '0f2c5a3e-8b1d-4c7a-9e6f-2d4b8a1c3e5f';

describe('isUuid', () => {
    it('accepts a bare UUID whatever its case and surrounding spaces', () => {
        expect(isUuid(uuid)).toBe(true);
        expect(isUuid(uuid.toUpperCase())).toBe(true);
        expect(isUuid(`  ${uuid}\n`)).toBe(true);
    });

    it('refuses anything else', () => {
        expect(isUuid('')).toBe(false);
        expect(isUuid(`chat ${uuid}`)).toBe(false);
        expect(isUuid(`${uuid} chat`)).toBe(false);
        expect(isUuid(`@id:${uuid}`)).toBe(false);
        expect(isUuid(`/assets/${uuid}`)).toBe(false);
        expect(isUuid(uuid.slice(1))).toBe(false);
    });
});

describe('resolveEntityId', () => {
    const notFound = () => Promise.reject(new Error('Not found'));

    beforeEach(() => {
        api.getAsset.mockReset().mockImplementation(notFound);
        api.getCollection.mockReset().mockImplementation(notFound);
        api.getWorkspace.mockReset().mockImplementation(notFound);
    });

    it('resolves an asset', async () => {
        const asset = {id: uuid};
        api.getAsset.mockResolvedValue(asset);
        expect(await resolveEntityId(uuid)).toEqual({type: 'asset', asset});
        expect(api.getAsset).toHaveBeenCalledWith(uuid);
    });

    it('resolves a collection', async () => {
        const collection = {id: uuid};
        api.getCollection.mockResolvedValue(collection);
        expect(await resolveEntityId(uuid)).toEqual({
            type: 'collection',
            collection,
        });
    });

    it('resolves a workspace', async () => {
        const workspace = {id: uuid};
        api.getWorkspace.mockResolvedValue(workspace);
        expect(await resolveEntityId(uuid)).toEqual({
            type: 'workspace',
            workspace,
        });
    });

    it('returns null when nothing matches', async () => {
        expect(await resolveEntityId(uuid)).toBeNull();
        expect(api.getAsset).toHaveBeenCalledWith(uuid);
        expect(api.getCollection).toHaveBeenCalledWith(uuid);
        expect(api.getWorkspace).toHaveBeenCalledWith(uuid);
    });

    it('prefers the asset, then the collection', async () => {
        const asset = {id: uuid, title: 'asset'};
        const collection = {id: uuid, title: 'collection'};
        api.getAsset.mockResolvedValue(asset);
        api.getCollection.mockResolvedValue(collection);
        api.getWorkspace.mockResolvedValue({id: uuid});
        expect(await resolveEntityId(uuid)).toEqual({type: 'asset', asset});

        api.getAsset.mockImplementation(notFound);
        expect(await resolveEntityId(uuid)).toEqual({
            type: 'collection',
            collection,
        });
    });
});
