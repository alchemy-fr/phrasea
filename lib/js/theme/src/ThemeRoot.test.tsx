import {act, cleanup, render} from '@testing-library/react';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {useEffect} from 'react';
import {useTheme} from 'next-themes';
import {ThemeRoot} from './ThemeRoot';
import {useThemeStore} from './themeStore';
import {readThemeCookies} from './themeCookies';

// Node ships its own (broken, file-backed) localStorage that shadows jsdom's
const storage = new Map<string, string>();
for (const target of [window, globalThis]) {
    Object.defineProperty(target, 'localStorage', {
        configurable: true,
        value: {
            getItem: (k: string) => storage.get(k) ?? null,
            setItem: (k: string, v: string) => storage.set(k, `${v}`),
            removeItem: (k: string) => storage.delete(k),
            clear: () => storage.clear(),
        },
    });
}

function clearCookies() {
    for (const part of document.cookie.split(';')) {
        const name = part.split('=')[0].trim();
        if (name) {
            document.cookie = `${name}=; path=/; max-age=0`;
        }
    }
}

/**
 * A cookie jar that tells the cookies of the host from the ones of a parent
 * domain, which jsdom does not set on localhost. Keyed by `<domain>|<name>`,
 * the host ones with an empty domain.
 */
function fakeCookieJar(): Map<string, string> {
    const jar = new Map<string, string>();
    Object.defineProperty(document, 'cookie', {
        configurable: true,
        get: () =>
            [...jar]
                .map(([key, value]) => `${key.split('|')[1]}=${value}`)
                .join('; '),
        set: (raw: string) => {
            const [pair, ...attributes] = raw.split(';').map(s => s.trim());
            const eq = pair.indexOf('=');
            const domain =
                attributes
                    .find(a => a.startsWith('domain='))
                    ?.slice('domain='.length) ?? '';
            const key = `${domain}|${pair.slice(0, eq)}`;
            if (attributes.includes('max-age=0')) {
                jar.delete(key);
            } else {
                jar.set(key, pair.slice(eq + 1));
            }
        },
    });

    return jar;
}

/** The appearance setter of next-themes, as the theme menu calls it */
const probe: {setAppearance: (value: string) => void} = {
    setAppearance: () => undefined,
};

function Probe() {
    const {setTheme} = useTheme();
    useEffect(() => {
        probe.setAppearance = setTheme;
    }, [setTheme]);

    return null;
}

function renderRoot() {
    return render(
        <ThemeRoot>
            <Probe />
        </ThemeRoot>
    );
}

describe('ThemeRoot', () => {
    beforeEach(() => {
        Object.defineProperty(window, 'matchMedia', {
            configurable: true,
            writable: true,
            value: vi.fn(() => ({
                matches: false,
                addListener: () => undefined,
                removeListener: () => undefined,
                addEventListener: () => undefined,
                removeEventListener: () => undefined,
            })),
        });
        localStorage.clear();
        clearCookies();
        useThemeStore.setState({theme: undefined, preview: null});
        document.documentElement.className = '';
        document.documentElement.removeAttribute('data-theme');
    });

    afterEach(() => {
        cleanup();
        delete (document as {cookie?: string}).cookie;
    });

    it('renders the pre-paint script before the one of next-themes', () => {
        const {container} = renderRoot();
        const scripts = container.querySelectorAll('script');
        expect(scripts.length).toBe(2);
        expect(scripts[0].innerHTML).toContain('"themeCookie":"phrasea_theme"');
    });

    it('shares nothing on mount without an explicit choice', () => {
        renderRoot();
        expect(readThemeCookies()).toEqual({});
    });

    it('shares the choices made', () => {
        renderRoot();
        act(() => probe.setAppearance('dark'));
        act(() => useThemeStore.getState().setTheme('ocean'));
        expect(readThemeCookies()).toEqual({
            appearance: 'dark',
            theme: 'ocean',
        });

        // The base palette is shared too, to override the other apps
        act(() => useThemeStore.getState().setTheme('default'));
        expect(readThemeCookies().theme).toBe('default');
    });

    it('shares the choices stored before the cookies existed', () => {
        localStorage.setItem('theme', 'light');
        localStorage.setItem('phrasea.theme', 'mono');
        useThemeStore.setState({theme: 'mono'});
        renderRoot();
        expect(readThemeCookies()).toEqual({
            appearance: 'light',
            theme: 'mono',
        });
    });

    it('replaces the choices limited to the host with shared ones', () => {
        const jar = fakeCookieJar();
        // Written while the parent domain was not configured yet
        jar.set('|phrasea_theme', 'mono');
        jar.set('|phrasea_appearance', 'dark');
        localStorage.setItem('theme', 'dark');
        localStorage.setItem('phrasea.theme', 'mono');
        useThemeStore.setState({theme: 'mono'});
        render(<ThemeRoot cookieDomain="phrasea.local" />);
        expect(Object.fromEntries(jar)).toEqual({
            'phrasea.local|phrasea_theme': 'mono',
            'phrasea.local|phrasea_appearance': 'dark',
        });
    });

    it('keeps the host cookies without a parent domain', () => {
        const jar = fakeCookieJar();
        jar.set('|phrasea_theme', 'mono');
        localStorage.setItem('phrasea.theme', 'mono');
        useThemeStore.setState({theme: 'mono'});
        renderRoot();
        expect(Object.fromEntries(jar)).toEqual({'|phrasea_theme': 'mono'});
    });

    it('does not share a theme reset because this page does not know it', () => {
        document.cookie = 'phrasea_theme=custom; path=/';
        useThemeStore.setState({theme: 'custom'});
        renderRoot();
        expect(useThemeStore.getState().theme).toBe('default');
        expect(readThemeCookies().theme).toBe('custom');
    });

    it('follows the choices made in another app when focused again', () => {
        renderRoot();
        document.cookie = 'phrasea_appearance=dark; path=/';
        document.cookie = 'phrasea_theme=mono; path=/';
        act(() => {
            window.dispatchEvent(new Event('focus'));
        });
        expect(useThemeStore.getState().theme).toBe('mono');
        expect(document.documentElement.getAttribute('data-theme')).toBe(
            'mono'
        );
        expect(document.documentElement.classList.contains('dark')).toBe(true);
        expect(localStorage.getItem('theme')).toBe('dark');
    });
});
