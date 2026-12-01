// @vitest-environment node
import {describe, expect, it} from 'vitest';
import {
    compileKeycloakThemeCss,
    cssUrl,
    keycloakThemeResponse,
    SYSTEM_FONT_STACK,
} from './keycloakTheme';
import {baseThemeColors} from './customTheme';

const FONT_SRC = 'data:font/woff2;base64,AAAA';

function rootBlock(css: string): string {
    return css.match(/^:root\{color-scheme:light;[^}]*\}/m)?.[0] ?? '';
}

function darkBlock(css: string): string {
    return (
        css.match(
            /^@media \(prefers-color-scheme: dark\)\{:root\{[^}]*\}\}/m
        )?.[0] ?? ''
    );
}

describe('compileKeycloakThemeCss', () => {
    it('uses the base Databox palettes without an organisation theme', () => {
        const css = compileKeycloakThemeCss({});
        const light = rootBlock(css);
        const dark = darkBlock(css);
        expect(light).toContain(`--primary:${baseThemeColors.light.primary};`);
        expect(light).toContain(
            `--background:${baseThemeColors.light.background};`
        );
        expect(light).toContain('--radius:0.5rem');
        expect(light).toContain('--font-size:14px');
        expect(light).toContain('--tracking:normal');
        expect(light).toContain(`--font-sans:${SYSTEM_FONT_STACK}`);
        expect(dark).toContain('color-scheme:dark;');
        expect(dark).toContain(`--primary:${baseThemeColors.dark.primary};`);
        expect(dark).toContain(`--card:${baseThemeColors.dark.card};`);
        expect(css).toContain(
            '--pf-global--primary-color--100:var(--primary);'
        );
        expect(css).toContain('.login-pf-page .card-pf{background:var(--card)');
        expect(css).not.toContain('@import');
        expect(css).not.toContain('@font-face');
    });

    it('styles the Account console', () => {
        const css = compileKeycloakThemeCss({});
        expect(css).toContain(
            '--pf-v5-global--primary-color--100:var(--primary);'
        );
        expect(css).toContain(
            '--pf-v5-global--BackgroundColor--dark-100:var(--card);'
        );
        expect(css).toContain(
            '--pf-v5-global--FontFamily--text:var(--font-sans);'
        );
        expect(css).toContain(
            '.pf-v5-c-masthead{--pf-v5-c-masthead--BackgroundColor:var(--card);'
        );
        expect(css).toContain(
            '--pf-v5-c-button--m-primary--Color:var(--primary-foreground);'
        );
    });

    it('completes a partial organisation theme with the base palettes', () => {
        const css = compileKeycloakThemeCss({
            databox: {
                theme: JSON.stringify({
                    name: 'Acme',
                    // Not the default theme of the clients: used all the same
                    default: false,
                    colors: {primary: '#FF6600'},
                    dark: {background: '#101010'},
                    radius: 1,
                    fontSize: 16,
                    letterSpacing: 0.01,
                }),
            },
        });
        const light = rootBlock(css);
        const dark = darkBlock(css);
        expect(light).toContain('--primary:#ff6600;');
        expect(light).toContain(
            `--background:${baseThemeColors.light.background};`
        );
        expect(light).toContain('--radius:1rem');
        expect(light).toContain('--font-size:16px');
        expect(light).toContain('--tracking:0.01em');
        expect(dark).toContain('--background:#101010;');
        expect(dark).toContain(`--primary:${baseThemeColors.dark.primary};`);
        expect(dark).not.toContain('#ff6600');
    });

    it('imports a built-in Google font first', () => {
        const css = compileKeycloakThemeCss({
            databox: {
                theme: {
                    name: 'Acme',
                    colors: {},
                    fontFamily: 'Open Sans',
                },
            },
        });
        expect(css.split('\n')[0]).toBe(
            '@import url("https://fonts.googleapis.com/css2?family=Open%20Sans:wght@400;500;600;700&display=swap");'
        );
        expect(rootBlock(css)).toContain(
            "--font-sans:'Open Sans', Verdana, Geneva, Tahoma, sans-serif"
        );
        expect(css).not.toContain('var(--font-open-sans)');
    });

    it('inlines the faces of an uploaded font', () => {
        const css = compileKeycloakThemeCss({
            databox: {
                theme: {
                    name: 'Acme',
                    colors: {},
                    fontFamily: 'Brand',
                    fonts: [
                        {family: 'Brand', src: FONT_SRC, weight: 'bold'},
                        {family: 'Other', src: FONT_SRC},
                    ],
                },
            },
        });
        expect(css).toContain(
            `@font-face{font-family:'Brand';src:url(${FONT_SRC}) format('woff2');font-weight:bold;`
        );
        expect(css).not.toContain("font-family:'Other'");
        expect(css).not.toContain('@import');
        expect(rootBlock(css)).toContain(
            "--font-sans:'Brand', ui-sans-serif, system-ui, sans-serif"
        );
    });

    it('keeps a plain CSS font list', () => {
        const css = compileKeycloakThemeCss({
            databox: {
                theme: {name: 'Acme', colors: {}, fontFamily: 'Georgia, serif'},
            },
        });
        expect(rootBlock(css)).toContain('--font-sans:Georgia, serif');
    });

    it('falls back to the base palettes on an invalid theme', () => {
        for (const theme of [
            '{oops',
            {name: 'Acme', colors: {primary: 'url(x)'}},
            {name: 'Acme', colors: {}, unknown: true},
        ]) {
            const css = compileKeycloakThemeCss({databox: {theme}});
            expect(rootBlock(css)).toContain(
                `--primary:${baseThemeColors.light.primary};`
            );
        }
    });

    it('draws the logo of the stack configuration, escaped', () => {
        const css = compileKeycloakThemeCss(
            {
                logo: {
                    src: 'https://cdn.example.com/lo"go\\.svg',
                    style: 'margin: 4px; max-height: 32px',
                },
            },
            {logoFallback: '/favicon.svg'}
        );
        expect(css).toContain(
            '#kc-header-wrapper::before{content:"";display:block;height:32px;'
        );
        expect(css).toContain(
            'background:url("https://cdn.example.com/lo\\"go\\\\.svg") center/contain no-repeat'
        );
        expect(css).toContain(
            '.pf-v5-c-masthead__brand img{content:url("https://cdn.example.com/lo\\"go\\\\.svg");height:min(32px,40px);'
        );
        expect(css).not.toContain('favicon.svg');
    });

    it('ignores a logo style that is not a plain length', () => {
        const css = compileKeycloakThemeCss({
            logo: {src: 'https://cdn/logo.png', style: 'height: calc(1px)'},
        });
        expect(css).toContain('display:block;height:48px;');
    });

    it('draws the fallback without a logo in the stack configuration', () => {
        const css = compileKeycloakThemeCss(
            {logo: {src: ''}},
            {logoFallback: '/favicon.svg'}
        );
        expect(css).toContain('height:48px;');
        expect(css).toContain('background:url("/favicon.svg") center/contain');
        expect(css).toContain(
            '.pf-v5-c-masthead__brand img{content:url("/favicon.svg");height:min(48px,40px);'
        );
    });

    it('draws no logo without a fallback', () => {
        const css = compileKeycloakThemeCss(null);
        expect(css).not.toContain('#kc-header-wrapper::before');
        expect(css).not.toContain('.pf-v5-c-masthead__brand img');
    });
});

describe('cssUrl', () => {
    it('escapes what would end the string', () => {
        expect(cssUrl('a"b\\c\nd')).toBe('url("a\\"b\\\\c\\a d")');
    });
});

describe('keycloakThemeResponse', () => {
    it('serves the stylesheet with a short cache', async () => {
        const response = keycloakThemeResponse({});
        expect(response.headers.get('Content-Type')).toBe(
            'text/css; charset=utf-8'
        );
        expect(response.headers.get('Cache-Control')).toBe(
            'public, max-age=300'
        );
        expect(await response.text()).toContain('.login-pf body');
    });
});
