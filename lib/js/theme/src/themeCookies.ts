import {isKnownThemeId} from './presets';

/**
 * The theme choices are shared by the clients of the stack, each served on
 * its own sub-domain, through cookies set on their common parent domain
 * (`PHRASEA_COOKIE_DOMAIN`): localStorage is per origin. The cookies are the
 * shared source; the localStorage keys stay what next-themes and the theme
 * store read, filled from the cookies before the first paint.
 */

/** Light / dark / system appearance (next-themes) */
export const APPEARANCE_COOKIE = 'phrasea_appearance';

/** Selected theme id; `default` is written too, so that it overrides the other apps */
export const THEME_COOKIE = 'phrasea_theme';

/** localStorage key of the appearance: the `storageKey` of next-themes */
export const APPEARANCE_STORAGE_KEY = 'theme';

export const APPEARANCES = ['light', 'dark', 'system'];

const maxAge = 365 * 24 * 3600;

export type ThemeCookies = {
    appearance?: string;
    theme?: string;
};

function currentCookies(): string {
    return typeof document === 'undefined' ? '' : document.cookie;
}

/**
 * The shared choices, invalid values left out. Any known theme id is kept,
 * the organisation one (`custom`) included: whether it is defined is up to
 * the page.
 */
export function readThemeCookies(
    cookieString: string = currentCookies()
): ThemeCookies {
    const cookies: ThemeCookies = {};
    for (const part of cookieString.split(';')) {
        const eq = part.indexOf('=');
        if (eq === -1) {
            continue;
        }
        const name = part.slice(0, eq).trim();
        const value = part.slice(eq + 1).trim();
        if (name === APPEARANCE_COOKIE && APPEARANCES.includes(value)) {
            cookies.appearance = value;
        } else if (name === THEME_COOKIE && isKnownThemeId(value, true)) {
            cookies.theme = value;
        }
    }

    return cookies;
}

/**
 * Sets a shared choice for a year. Without `domain` the cookie is limited to
 * the current host: the choice is then not shared with the other apps.
 */
export function writeThemeCookie(
    name: string,
    value: string,
    domain?: string
): void {
    const attributes = [
        `${name}=${encodeURIComponent(value)}`,
        'path=/',
        `max-age=${maxAge}`,
        'samesite=lax',
    ];
    if (domain) {
        attributes.push(`domain=${domain}`);
    }
    if (location.protocol === 'https:') {
        attributes.push('secure');
    }
    document.cookie = attributes.join('; ');
}
