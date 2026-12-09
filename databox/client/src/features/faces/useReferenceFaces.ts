'use client';

import {useQuery} from '@tanstack/react-query';
import type {Asset, FaceBox} from '@/types/api';
import {getAssetsByIds} from '@/lib/api/assets';
import {getAttributesOfDefinition} from '@/lib/api/metadata';
import {assetIdOf, boxOf} from './useFaceRecognition';

/** Base key of the reference faces queries, to invalidate them all */
export const faceReferencesKey = ['face-references'];

/** A face named by a user: the recognition compares the faces with them */
export type ReferenceFace = {
    /** The attribute ID */
    id: string;
    asset: Asset;
    box: FaceBox;
};

/**
 * A few reference faces of a person, the most recent first: the values of
 * the face attribute a user gave to the person, on the assets the user can
 * read.
 */
export function useReferenceFaces({
    definitionId,
    entityId,
    limit,
    enabled = true,
    exclude,
}: {
    /** The face attribute definition */
    definitionId: string | undefined;
    /** The person */
    entityId: string | undefined;
    limit: number;
    enabled?: boolean;
    /** The face being compared (an attribute ID) */
    exclude?: string;
}) {
    return useQuery({
        queryKey: [
            ...faceReferencesKey,
            definitionId,
            entityId,
            limit,
            exclude,
        ],
        enabled: enabled && !!definitionId && !!entityId,
        staleTime: 60_000,
        queryFn: async ({signal}): Promise<ReferenceFace[]> => {
            // Paginated by asset: a page holds every matching value of its assets
            const page = await getAttributesOfDefinition(
                {
                    definition: definitionId!,
                    value: entityId!,
                    origin: 'human',
                    limit,
                },
                signal
            );
            const values = page.items
                .filter(a => a.id !== exclude)
                .flatMap(a => {
                    const box = boxOf(a);
                    const assetId = assetIdOf(a);

                    return box && assetId ? [{id: a.id, assetId, box}] : [];
                })
                .slice(0, limit);
            if (values.length === 0) {
                return [];
            }

            const ids = [...new Set(values.map(v => v.assetId))];
            const assets = await getAssetsByIds(ids, {}, signal);
            const byId = new Map(assets.map(a => [a.id, a]));

            return values.flatMap(({id, assetId, box}) => {
                const asset = byId.get(assetId);

                return asset ? [{id, asset, box}] : [];
            });
        },
    });
}
