'use client';

import {useEffect, useRef} from 'react';
import {useTheme} from 'next-themes';
import {
    applyThemeVars,
    themeFontFacesCss,
    themeToCssVars,
    type ClientThemeMeta,
} from './customTheme';
import {CUSTOM_THEME_ID, DEFAULT_THEME_ID, isKnownThemeId} from './presets';
import {useThemeStore} from './themeStore';
import {
    APPEARANCE_COOKIE,
    APPEARANCE_STORAGE_KEY,
    APPEARANCES,
    dropHostThemeCookies,
    readThemeCookies,
    THEME_COOKIE,
    writeThemeCookie,
} from './themeCookies';

const previewFontsId = 'client-theme-preview-fonts';

/** Whether the user chose an appearance: next-themes only stores it once set */
function hasChosenAppearance(): boolean {
    try {
        return localStorage.getItem(APPEARANCE_STORAGE_KEY) !== null;
    } catch {
        return false;
    }
}

/**
 * Applies the selected theme next to next-themes (which handles the light /
 * dark / system appearance with the `dark` class): sets `data-theme` on
 * <html>, applies the draft previewed by a theme editor as inline custom
 * properties for the current appearance, shares the choices with the other
 * apps of the stack (cookies of `cookieDomain`, see ./themeCookies.ts) and
 * follows the ones made there when the page gets the focus back. `meta` is
 * the organisation theme of the page, when one is defined. Renders nothing:
 * see ThemeRoot.
 */
export function ThemeManager({
    meta,
    cookieDomain,
}: {
    meta?: ClientThemeMeta;
    cookieDomain?: string;
}) {
    const {
        theme: appearance,
        setTheme: setAppearance,
        resolvedTheme,
    } = useTheme();
    const theme = useThemeStore(s => s.theme);
    const setTheme = useThemeStore(s => s.setTheme);
    const preview = useThemeStore(s => s.preview);
    // A value set by this page, not chosen by the user: not to be shared
    const autoReset = useRef<string>(undefined);

    // The effective theme: the stored choice, else the organisation default
    const effective =
        theme ?? (meta?.default ? CUSTOM_THEME_ID : DEFAULT_THEME_ID);

    // Declared before the effects writing the cookies, which then find no
    // shared choice equal to the stored one and write it on the parent domain
    useEffect(() => {
        if (cookieDomain) {
            dropHostThemeCookies();
        }
    }, [cookieDomain]);

    useEffect(() => {
        if (!isKnownThemeId(effective, !!meta)) {
            // The organisation theme was removed, or a stale value
            autoReset.current = DEFAULT_THEME_ID;
            setTheme(DEFAULT_THEME_ID);
        }
    }, [effective, meta, setTheme]);

    // Only the explicit choices are shared: before one, next-themes says
    // `system` and the store has no theme, which would override the choice
    // made in another app
    useEffect(() => {
        if (
            appearance &&
            APPEARANCES.includes(appearance) &&
            hasChosenAppearance() &&
            readThemeCookies().appearance !== appearance
        ) {
            writeThemeCookie(APPEARANCE_COOKIE, appearance, cookieDomain);
        }
    }, [appearance, cookieDomain]);

    useEffect(() => {
        if (!theme || !isKnownThemeId(theme, !!meta)) {
            return;
        }
        if (theme === autoReset.current) {
            autoReset.current = undefined;

            return;
        }
        if (readThemeCookies().theme !== theme) {
            writeThemeCookie(THEME_COOKIE, theme, cookieDomain);
        }
    }, [theme, meta, cookieDomain]);

    // A tab left open follows the choice made meanwhile in another app. The
    // callbacks of the theme menu are not called: the application finds the
    // shared choice on its next load.
    useEffect(() => {
        const sync = () => {
            if (document.visibilityState === 'hidden') {
                return;
            }
            const shared = readThemeCookies();
            if (shared.appearance && shared.appearance !== appearance) {
                setAppearance(shared.appearance);
            }
            if (
                shared.theme &&
                isKnownThemeId(shared.theme, !!meta) &&
                shared.theme !==
                    (useThemeStore.getState().theme ?? DEFAULT_THEME_ID)
            ) {
                setTheme(shared.theme);
            }
        };
        window.addEventListener('focus', sync);
        document.addEventListener('visibilitychange', sync);

        return () => {
            window.removeEventListener('focus', sync);
            document.removeEventListener('visibilitychange', sync);
        };
    }, [appearance, setAppearance, meta, setTheme]);

    useEffect(() => {
        const el = document.documentElement;
        if (
            effective === DEFAULT_THEME_ID ||
            !isKnownThemeId(effective, !!meta)
        ) {
            el.removeAttribute('data-theme');
        } else {
            el.setAttribute('data-theme', effective);
        }
    }, [effective, meta]);

    useEffect(() => {
        applyThemeVars(
            document.documentElement,
            preview
                ? themeToCssVars(
                      preview,
                      resolvedTheme === 'dark' ? 'dark' : 'light'
                  )
                : null
        );
    }, [preview, resolvedTheme]);

    // The fonts of the draft are served by no stylesheet yet: the editor
    // previews them from the data URIs it holds
    useEffect(() => {
        const css = preview ? themeFontFacesCss(preview) : '';
        if (!css) {
            document.getElementById(previewFontsId)?.remove();

            return;
        }
        let style = document.getElementById(previewFontsId);
        if (!style) {
            style = document.createElement('style');
            style.id = previewFontsId;
            document.head.appendChild(style);
        }
        style.textContent = css;
    }, [preview]);

    return null;
}
