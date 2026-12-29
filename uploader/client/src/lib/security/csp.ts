import {
    mergeCspSources,
    originOf,
    stackCspSources,
    type CspSources,
} from '@alchemy/core/security/csp';

/**
 * Stays enforced while the whole policy is only reported (`CSP_REPORT_ONLY`):
 * a signed-in page framed by another site takes the clicks that site leads
 * the user to.
 */
export const ENFORCED_DIRECTIVES = ['frame-ancestors'];

/**
 * The sources of the Content Security Policy of the pages: the services of
 * the stack (the files are uploaded to the bucket), the API, the dashboard
 * framed as the services menu, and the sites that may embed the pages: the
 * same origin and `ALLOWED_FRAME_ANCESTORS` (space separated).
 */
export function contentSecuritySources(
    env: Record<string, string | undefined>
): CspSources {
    const api = originOf(env.UPLOADER_API_URL);

    return mergeCspSources(stackCspSources(env), {
        connectSrc: [api],
        imgSrc: [api],
        frameSrc: [originOf(env.DASHBOARD_CLIENT_URL)],
        frameAncestors: [env.ALLOWED_FRAME_ANCESTORS],
    });
}
