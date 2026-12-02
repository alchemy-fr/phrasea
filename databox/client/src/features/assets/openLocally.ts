/** URL scheme handled by the Phrasea desktop app */
export const DESKTOP_APP_SCHEME = 'phrasea';

/**
 * Link launching the desktop app on an asset: its source (the owner only, the
 * app sending the saved changes back) or one of its renditions (read only).
 * It never carries a token: the app signs in by itself against `apiUrl`.
 */
export function buildOpenLocallyUrl(
    apiUrl: string,
    assetId: string,
    renditionId?: string
): string {
    const params = new URLSearchParams({
        server: apiUrl.replace(/\/+$/, ''),
        asset: assetId,
    });
    if (renditionId) {
        params.set('rendition', renditionId);
    }

    return `${DESKTOP_APP_SCHEME}://open?${params.toString()}`;
}
