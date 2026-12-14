import type {ApiFile, Asset} from '@/types/api';

type WithRenditions = Pick<Asset, 'source'> &
    Partial<Pick<Asset, 'main' | 'preview' | 'thumbnail'>>;

/**
 * The source file of the asset, given only to the users who can read the
 * rendition used as source: undefined when the asset has no file or when it
 * is not readable.
 */
export function getSourceFile(
    asset: Pick<Asset, 'source'> | null | undefined
): ApiFile | undefined {
    return asset?.source?.file ?? undefined;
}

/**
 * A file known for the asset (its source, else its main, preview or thumbnail
 * file): enough for a file type icon or to tell that the asset has a file.
 */
export function getKnownFile(
    asset: WithRenditions | null | undefined
): ApiFile | undefined {
    if (!asset) {
        return undefined;
    }

    return (
        asset.source?.file ??
        asset.main?.file ??
        asset.preview?.file ??
        asset.thumbnail?.file ??
        undefined
    );
}
