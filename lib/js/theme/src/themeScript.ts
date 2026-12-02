import type {ClientThemeMeta} from './customTheme';
import {CUSTOM_THEME_ID, DEFAULT_THEME_ID, THEME_STORAGE_KEY} from './presets';
import {
    APPEARANCE_COOKIE,
    APPEARANCE_STORAGE_KEY,
    APPEARANCES,
    THEME_COOKIE,
} from './themeCookies';

export type PrepaintOptions = {
    storageKey: string;
    defaultTheme: string;
    knownThemes: string[];
    /** The choices shared by the apps (see ./themeCookies.ts) */
    themeCookie: string;
    appearanceCookie: string;
    /** The `storageKey` of next-themes */
    appearanceStorageKey: string;
    appearances: string[];
};

/**
 * Runs before the first paint, before the next-themes script (which handles
 * the light / dark appearance): copies the choices shared by the apps
 * (cookies of the parent domain) into the localStorage keys that next-themes
 * and the theme store read, then sets `data-theme` on <html> from the stored
 * theme choice, so that a reload does not flash the base palette. Written as
 * a plain function so that it can be unit tested and serialized with
 * `toString()`: no closure, ES5 only.
 */
/* eslint-disable no-var */
export function prepaintTheme(win: Window, o: PrepaintOptions): void {
    try {
        var parts = win.document.cookie ? win.document.cookie.split(';') : [];
        var appearance = '';
        var shared = '';
        for (var i = 0; i < parts.length; i++) {
            var eq = parts[i].indexOf('=');
            if (eq === -1) {
                continue;
            }
            var name = parts[i].substring(0, eq).replace(/^\s+|\s+$/g, '');
            var value = parts[i].substring(eq + 1).replace(/^\s+|\s+$/g, '');
            if (name === o.appearanceCookie) {
                appearance = value;
            } else if (name === o.themeCookie) {
                shared = value;
            }
        }
        if (o.appearances.indexOf(appearance) !== -1) {
            win.localStorage.setItem(o.appearanceStorageKey, appearance);
        }
        if (shared === 'default') {
            win.localStorage.removeItem(o.storageKey);
        } else if (o.knownThemes.indexOf(shared) !== -1) {
            win.localStorage.setItem(o.storageKey, shared);
        }

        var theme = win.localStorage.getItem(o.storageKey) || o.defaultTheme;
        if (theme !== 'default' && o.knownThemes.indexOf(theme) !== -1) {
            win.document.documentElement.setAttribute('data-theme', theme);
        }
    } catch {
        // no storage: the base palette it is
    }
}
/* eslint-enable no-var */

/** The options for a page whose organisation theme is `meta` (if any) */
export function prepaintOptionsFor(
    meta: ClientThemeMeta | undefined,
    presetIds: string[]
): PrepaintOptions {
    return {
        storageKey: THEME_STORAGE_KEY,
        defaultTheme: meta?.default ? CUSTOM_THEME_ID : DEFAULT_THEME_ID,
        knownThemes: meta ? [...presetIds, CUSTOM_THEME_ID] : presetIds,
        themeCookie: THEME_COOKIE,
        appearanceCookie: APPEARANCE_COOKIE,
        appearanceStorageKey: APPEARANCE_STORAGE_KEY,
        appearances: APPEARANCES,
    };
}

export function buildPrepaintScript(options: PrepaintOptions): string {
    return `(${prepaintTheme.toString()})(window,${JSON.stringify(options)})`;
}
