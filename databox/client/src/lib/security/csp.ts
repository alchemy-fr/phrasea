import {
    mergeCspSources,
    originOf,
    stackCspSources,
    type CspSources,
} from '@alchemy/core/security/csp';

/** Where Mapbox GL loads its styles, tiles and fonts, and sends its events */
const MAPBOX_SOURCES = [
    'https://api.mapbox.com',
    'https://*.tiles.mapbox.com',
    'https://events.mapbox.com',
];

/**
 * Stays enforced while the whole policy is only reported (`CSP_REPORT_ONLY`):
 * a signed-in page framed by another site takes the clicks that site leads
 * the user to.
 */
export const ENFORCED_DIRECTIVES = ['frame-ancestors'];

/** The share pages, the only ones made to be embedded: by any site */
export function isEmbeddablePath(pathname: string): boolean {
    return /^\/s\//.test(pathname);
}

/**
 * The sources of the Content Security Policy of the pages: the services of
 * the stack, the API (and the files it serves), the realtime server
 * (`SOCKUDO_HOST`), Mapbox when a token is set, the dashboard framed as the
 * services menu, and the sites that may embed the pages: the same origin and
 * `ALLOWED_FRAME_ANCESTORS` (space separated), or any site for an
 * `embeddable` page. The photo editor (Toast UI) writes its theme into a
 * `<link rel="stylesheet" href="data:…">`, hence `data:` styles.
 */
export function contentSecuritySources(
    env: Record<string, string | undefined>,
    {embeddable = false}: {embeddable?: boolean} = {}
): CspSources {
    const api = originOf(env.DATABOX_API_URL);
    const mapbox =
        env.MAPBOX_TOKEN && env.MAPBOX_TOKEN !== 'define-me'
            ? MAPBOX_SOURCES
            : [];
    const realtime = env.SOCKUDO_HOST?.trim()
        ? `wss://${env.SOCKUDO_HOST.trim()}`
        : undefined;

    return mergeCspSources(stackCspSources(env), {
        connectSrc: [api, realtime, ...mapbox],
        styleSrc: ['data:'],
        imgSrc: [api],
        mediaSrc: [api],
        frameSrc: [originOf(env.DASHBOARD_CLIENT_URL)],
        frameAncestors: embeddable ? undefined : [env.ALLOWED_FRAME_ANCESTORS],
    });
}
