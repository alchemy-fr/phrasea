'use client';

import {type PropsWithChildren, useMemo} from 'react';
import {ThemeProvider} from 'next-themes';
import type {ClientThemeMeta} from './customTheme';
import {themePresets} from './presets';
import {buildPrepaintScript, prepaintOptionsFor} from './themeScript';
import {ThemeManager} from './ThemeManager';

const presetIds = themePresets.map(p => p.id);

/**
 * The theme setup shared by the clients: the pre-paint script, then
 * next-themes (light / dark / system appearance, `dark` class) and the theme
 * manager. The pre-paint script copies the choices shared by the apps into
 * localStorage, so it must run before the script of next-themes, which reads
 * them: it is rendered first. `meta` is the organisation theme of the page,
 * when one is defined; `nonce` the one of the Content Security Policy of the
 * response, without which the scripts are blocked; `cookieDomain` the parent
 * domain of the apps, through which the choices are shared.
 */
export function ThemeRoot({
    meta,
    nonce,
    cookieDomain,
    children,
}: PropsWithChildren<{
    meta?: ClientThemeMeta;
    nonce?: string;
    cookieDomain?: string;
}>) {
    const script = useMemo(
        () => buildPrepaintScript(prepaintOptionsFor(meta, presetIds)),
        [meta]
    );

    return (
        <>
            {/* The browser hides the nonce of the elements from the DOM once
                parsed: rendered on the server only, like next-themes does */}
            <script
                nonce={typeof window === 'undefined' ? nonce : ''}
                suppressHydrationWarning
                dangerouslySetInnerHTML={{__html: script}}
            />
            <ThemeProvider
                attribute="class"
                defaultTheme="system"
                enableSystem
                disableTransitionOnChange
                nonce={nonce}
            >
                <ThemeManager meta={meta} cookieDomain={cookieDomain} />
                {children}
            </ThemeProvider>
        </>
    );
}
