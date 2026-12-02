import {describe, expect, it} from 'vitest';
import {
    buildPrepaintScript,
    prepaintOptionsFor,
    prepaintTheme,
} from './themeScript';

function fakeWindow(cookie = '') {
    const store = new Map<string, string>();
    const html = document.createElement('html');

    return {
        html,
        store,
        win: {
            document: {documentElement: html, cookie},
            localStorage: {
                getItem: (k: string) => store.get(k) ?? null,
                setItem: (k: string, v: string) => store.set(k, v),
                removeItem: (k: string) => store.delete(k),
            },
        } as unknown as Window,
    };
}

const presets = ['ocean', 'mono'];
const noCustom = prepaintOptionsFor(undefined, presets);
const withCustom = prepaintOptionsFor(
    {name: 'Acme', default: true, swatch: ['#000000', '#ffffff']},
    presets
);

describe('pre-paint theme script', () => {
    it('sets data-theme from the stored choice', () => {
        const f = fakeWindow();
        f.store.set('phrasea.theme', 'ocean');
        prepaintTheme(f.win, noCustom);
        expect(f.html.getAttribute('data-theme')).toBe('ocean');
    });

    it('leaves the base palette when nothing is stored or the theme is unknown', () => {
        const f = fakeWindow();
        prepaintTheme(f.win, noCustom);
        expect(f.html.hasAttribute('data-theme')).toBe(false);

        const stale = fakeWindow();
        stale.store.set('phrasea.theme', 'midnight');
        prepaintTheme(stale.win, noCustom);
        expect(stale.html.hasAttribute('data-theme')).toBe(false);

        const custom = fakeWindow();
        custom.store.set('phrasea.theme', 'custom');
        prepaintTheme(custom.win, noCustom);
        expect(custom.html.hasAttribute('data-theme')).toBe(false);
    });

    it('applies the organisation theme by default when the user never chose', () => {
        expect(withCustom.defaultTheme).toBe('custom');
        expect(noCustom.defaultTheme).toBe('default');
        const f = fakeWindow();
        prepaintTheme(f.win, withCustom);
        expect(f.html.getAttribute('data-theme')).toBe('custom');

        const chose = fakeWindow();
        chose.store.set('phrasea.theme', 'mono');
        prepaintTheme(chose.win, withCustom);
        expect(chose.html.getAttribute('data-theme')).toBe('mono');
    });

    it('survives a missing storage', () => {
        const f = fakeWindow();
        expect(() =>
            prepaintTheme(
                {document: {documentElement: f.html}} as unknown as Window,
                noCustom
            )
        ).not.toThrow();
    });

    it('copies the choices shared by the apps into the storage', () => {
        const f = fakeWindow(
            'other=1; phrasea_appearance=dark; phrasea_theme=mono'
        );
        f.store.set('phrasea.theme', 'ocean');
        f.store.set('theme', 'light');
        prepaintTheme(f.win, noCustom);
        expect(f.store.get('theme')).toBe('dark');
        expect(f.store.get('phrasea.theme')).toBe('mono');
        expect(f.html.getAttribute('data-theme')).toBe('mono');
    });

    it('removes the stored theme when the shared one is the base palette', () => {
        const f = fakeWindow('phrasea_theme=default');
        f.store.set('phrasea.theme', 'ocean');
        prepaintTheme(f.win, noCustom);
        expect(f.store.has('phrasea.theme')).toBe(false);
        expect(f.html.hasAttribute('data-theme')).toBe(false);

        // As when the user chose it here: the organisation default applies
        const custom = fakeWindow('phrasea_theme=default');
        custom.store.set('phrasea.theme', 'ocean');
        prepaintTheme(custom.win, withCustom);
        expect(custom.html.getAttribute('data-theme')).toBe('custom');
    });

    it('ignores the invalid shared values', () => {
        const f = fakeWindow(
            'phrasea_appearance=sepia; phrasea_theme=midnight'
        );
        f.store.set('phrasea.theme', 'ocean');
        f.store.set('theme', 'light');
        prepaintTheme(f.win, noCustom);
        expect(f.store.get('theme')).toBe('light');
        expect(f.html.getAttribute('data-theme')).toBe('ocean');

        // The organisation theme is not defined on this page
        const custom = fakeWindow('phrasea_theme=custom');
        prepaintTheme(custom.win, noCustom);
        expect(custom.store.has('phrasea.theme')).toBe(false);
        expect(custom.html.hasAttribute('data-theme')).toBe(false);
    });

    it('keeps the stored choices without shared ones', () => {
        const f = fakeWindow('');
        f.store.set('phrasea.theme', 'ocean');
        f.store.set('theme', 'dark');
        prepaintTheme(f.win, noCustom);
        expect(f.store.get('theme')).toBe('dark');
        expect(f.html.getAttribute('data-theme')).toBe('ocean');
    });

    it('serializes to a self-contained script', () => {
        const script = buildPrepaintScript(withCustom);
        expect(script).toContain('"knownThemes":["ocean","mono","custom"]');
        expect(script).not.toMatch(/\bimport\b|require\(/);
        const f = fakeWindow('phrasea_appearance=dark; phrasea_theme=ocean');
        new Function('window', script)(f.win);
        expect(f.html.getAttribute('data-theme')).toBe('ocean');
        expect(f.store.get('theme')).toBe('dark');
    });
});
