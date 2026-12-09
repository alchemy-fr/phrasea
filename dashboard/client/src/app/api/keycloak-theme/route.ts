import fs from 'node:fs/promises';
import path from 'node:path';
import {getStackConfig} from '@alchemy/core/config/stackConfig';
import {keycloakThemeResponse} from '@alchemy/theme/keycloakTheme';
import {readThemeCookies} from '@alchemy/theme/themeCookies';

/**
 * The stylesheet of the Keycloak login pages and Account console, imported by
 * the Keycloak image (`KC_THEME_CSS_URL`): the look of Databox with the
 * organisation theme and logo, or the theme and appearance chosen in the
 * clients, whose cookies the browser sends when `PHRASEA_COOKIE_DOMAIN`
 * covers the domain of Keycloak.
 */
export const dynamic = 'force-dynamic';

/**
 * The palettes of the presets, read from @alchemy/theme. Relative to the
 * client folder, the working directory of `next dev` and of the standalone
 * server, which gets the file through `outputFileTracingIncludes`.
 */
const THEMES_CSS = '../../lib/js/theme/styles/themes.css';

let themesCss: Promise<string> | undefined;

function readThemesCss(): Promise<string> {
    themesCss ??= fs
        .readFile(
            /* turbopackIgnore: true */ path.join(process.cwd(), THEMES_CSS),
            'utf8'
        )
        .catch(e => {
            // The presets are then left out, the rest of the theme applies
            console.error('Cannot read the theme presets', e);

            return '';
        });

    return themesCss;
}

export async function GET(request: Request): Promise<Response> {
    const [stackConfig, presets] = await Promise.all([
        getStackConfig(),
        readThemesCss(),
    ]);

    return keycloakThemeResponse(stackConfig, {
        // Relative: resolved against the stylesheet, so against this client
        logoFallback: '/images/identity.svg',
        shared: readThemeCookies(request.headers.get('cookie') ?? ''),
        themesCss: presets,
    });
}
