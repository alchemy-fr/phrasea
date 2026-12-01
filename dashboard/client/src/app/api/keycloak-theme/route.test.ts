// @vitest-environment node
import {beforeEach, describe, expect, it, vi} from 'vitest';

const mocks = vi.hoisted(() => ({
    getStackConfig: vi.fn(),
}));

vi.mock('@alchemy/core/config/stackConfig', () => ({
    getStackConfig: mocks.getStackConfig,
}));

const {GET, dynamic} = await import('./route');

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

        const response = await GET();

        expect(response.status).toBe(200);
        expect(response.headers.get('Content-Type')).toBe(
            'text/css; charset=utf-8'
        );
        expect(response.headers.get('Cache-Control')).toBe(
            'public, max-age=300'
        );
        const css = await response.text();
        expect(css).toContain('--primary:#ff6600;');
        expect(css).toContain('background:url("/favicon.svg")');
        expect(css).toContain(
            '.pf-v5-c-masthead__brand img{content:url("/favicon.svg");'
        );
    });

    it('draws the logo of the stack configuration instead of the icon', async () => {
        mocks.getStackConfig.mockResolvedValue({
            logo: {src: 'https://cdn.example.com/logo.svg'},
        });

        const css = await (await GET()).text();

        expect(css).toContain('url("https://cdn.example.com/logo.svg")');
        expect(css).not.toContain('favicon.svg');
    });
});
