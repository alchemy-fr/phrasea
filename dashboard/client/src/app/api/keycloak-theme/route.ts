import {getStackConfig} from '@alchemy/core/config/stackConfig';
import {keycloakThemeResponse} from '@alchemy/theme/keycloakTheme';

/**
 * The stylesheet of the Keycloak login pages and Account console, imported by
 * the Keycloak image (`KC_THEME_CSS_URL`): the look of Databox with the
 * organisation theme and logo.
 */
export const dynamic = 'force-dynamic';

export async function GET(): Promise<Response> {
    // Relative: resolved against the stylesheet, so against this client
    return keycloakThemeResponse(await getStackConfig(), {
        logoFallback: '/favicon.svg',
    });
}
