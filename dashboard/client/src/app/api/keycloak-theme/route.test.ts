// @vitest-environment node
import {beforeEach, describe, expect, it, vi} from 'vitest';

const mocks = vi.hoisted(() => ({
    getStackConfig: vi.fn(),
}));

vi.mock('@alchemy/core/config/stackConfig', () => ({
    getStackConfig: mocks.getStackConfig,
}));

const {GET, dynamic} = await import('./route');

function request(cookie?: string): Request {
    return new Request(
        'https://dashboard.phrasea.local/api/keycloak-theme',
        cookie ? {headers: {cookie}} : undefined
    );
}

describe('GET /api/keycloak-theme', () => {
    beforeEach(() => {
        mocks.getStackConfig.mockReset();
    });

    it('is computed on every request', () => {
        expect(dynamic).toBe('force-dynamic');
    });

    it('serves the organisation theme of the stack configuration', async () => {
        mocks.getStackConfig.mockResolvedValue({
            databox: {
                theme: JSON.stringify({
                    name: 'Acme',
                    colors: {primary: '#ff6600'},
                }),
            },
        });

        const response = await GET(request());

        expect(response.status).toBe(200);
        expect(response.headers.get('Content-Type')).toBe(
            'text/css; charset=utf-8'
        );
        expect(response.headers.get('Cache-Control')).toBe('private, no-cache');
        expect(response.headers.get('Vary')).toBe('Cookie');
        const css = await response.text();
        expect(css).toContain('--primary:#ff6600;');
        expect(css).toContain('background:url("/images/identity.svg")');
        expect(css).toContain(
            '.pf-v5-c-masthead__brand img{content:url("/images/identity.svg");'
        );
    });

    it('draws the logo of the stack configuration instead of the icon', async () => {
        mocks.getStackConfig.mockResolvedValue({
            logo: {src: 'https://cdn.example.com/logo.svg'},
        });

        const css = await (await GET(request())).text();

        expect(css).toContain('url("https://cdn.example.com/logo.svg")');
        expect(css).not.toContain('identity.svg');
    });

    it('follows the theme and the appearance chosen in the clients', async () => {
        mocks.getStackConfig.mockResolvedValue({
            databox: {
                theme: {name: 'Acme', colors: {primary: '#ff6600'}},
            },
        });

        const css = await (
            await GET(
                request('a=1; phrasea_theme=sunset; phrasea_appearance=dark')
            )
        ).text();

        expect(css).toContain(
            ':root,:root.pf-v5-theme-dark{color-scheme:dark;'
        );
        // The dark palette of the preset, read in @alchemy/theme/styles/themes.css
        expect(css).toContain('--primary:oklch(0.76 0.15 55);');
        expect(css).toContain("--font-nunito:'Nunito'");
        expect(css).not.toContain('#ff6600');
        expect(css).not.toContain('prefers-color-scheme');
    });
});
