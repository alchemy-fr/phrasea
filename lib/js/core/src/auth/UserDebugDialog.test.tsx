import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import '../test/memoryStorage';
import type {ComponentType, ReactNode} from 'react';
import {act, cleanup, fireEvent, render, screen} from '@testing-library/react';
import {OidcClient, type Tokens} from './oidc';
import {UserDebugDialog} from './UserDebugDialog';

// The Radix tooltip of the copy button needs the provider of the app
vi.mock('@alchemy/ui/ui/overlays', async importOriginal => ({
    ...(await importOriginal<typeof import('@alchemy/ui/ui/overlays')>()),
    Tooltip: ({children}: {children: ReactNode}) => children,
}));

function base64url(input: string): string {
    return btoa(String.fromCharCode(...new TextEncoder().encode(input)))
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/, '');
}

function jwt(claims: Record<string, unknown>): string {
    return [
        base64url(JSON.stringify({alg: 'RS256', typ: 'JWT', kid: 'key-1'})),
        base64url(JSON.stringify(claims)),
        'signature',
    ].join('.');
}

const now = Math.floor(Date.now() / 1000);
const issuer = 'https://keycloak.phrasea.test/realms/phrasea';
const refreshToken = 'the-refresh-token';

function tokensFor(username: string, overrides: Partial<Tokens> = {}): Tokens {
    return {
        accessToken: jwt({
            sub: `${username}-id`,
            preferred_username: username,
            name: 'Zoé Müller',
            iss: issuer,
            azp: 'databox-app',
            aud: ['databox', 'account'],
            iat: now,
            exp: now + 300,
            realm_access: {roles: ['admin', 'tech']},
            groups: ['/editors'],
        }),
        idToken: jwt({sub: `${username}-id`, nonce: 'id-token-nonce'}),
        refreshToken,
        expiresAt: now + 300,
        refreshExpiresAt: now + 1800,
        ...overrides,
    };
}

function createClient(): OidcClient {
    return new OidcClient({
        issuerUrl: issuer,
        clientId: 'databox-app',
        redirectUri: `${window.location.origin}/auth/callback`,
        postLogoutRedirectUri: `${window.location.origin}/`,
        storageKey: 'test.auth',
    });
}

function renderDialog(client: OidcClient, Extra?: ComponentType) {
    return render(
        <UserDebugDialog
            open
            onOpenChange={() => undefined}
            client={client}
            Extra={Extra}
        />
    );
}

const writeText = vi.fn(async (_text: string) => undefined);

beforeEach(() => {
    window.localStorage.clear();
    writeText.mockClear();
    Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: {writeText},
    });
});

afterEach(() => {
    cleanup();
});

describe('UserDebugDialog', () => {
    it('shows the decoded tokens', () => {
        const client = createClient();
        client.adoptTokens(tokensFor('alice'));
        renderDialog(client);

        const summary = screen.getByTestId('user-debug-summary');
        expect(summary.textContent).toContain('alice');
        expect(summary.textContent).toContain('admin, tech');
        expect(summary.textContent).toContain('/editors');
        expect(summary.textContent).toContain(issuer);
        expect(summary.textContent).toContain('databox, account');

        const accessToken = screen.getByTestId('user-debug-access-token');
        expect(accessToken.textContent).toContain(
            '"preferred_username": "alice"'
        );
        expect(accessToken.textContent).toContain('Zoé Müller');
        expect(
            screen.getByTestId('user-debug-access-token-header').textContent
        ).toContain('"kid": "key-1"');
        expect(screen.getByTestId('user-debug-id-token').textContent).toContain(
            'id-token-nonce'
        );
    });

    it('never shows the raw tokens', () => {
        const client = createClient();
        const tokens = tokensFor('alice');
        client.adoptTokens(tokens);
        renderDialog(client);

        const html = document.body.innerHTML;
        expect(html).not.toContain(tokens.accessToken);
        expect(html).not.toContain(tokens.accessToken.split('.')[1]);
        expect(html).not.toContain(tokens.idToken!);
        expect(html).not.toContain(refreshToken);
    });

    it('copies the access token', async () => {
        const client = createClient();
        const tokens = tokensFor('alice');
        client.adoptTokens(tokens);
        renderDialog(client);

        await act(async () => {
            fireEvent.click(screen.getByTestId('user-debug-copy-access-token'));
        });

        expect(writeText).toHaveBeenCalledWith(tokens.accessToken);
    });

    it('shows an unreadable token without failing', () => {
        const client = createClient();
        client.adoptTokens(
            tokensFor('alice', {accessToken: 'not-a-jwt', idToken: undefined})
        );
        renderDialog(client);

        expect(
            screen.getByTestId('user-debug-access-token-error')
        ).toBeTruthy();
        expect(screen.queryByTestId('user-debug-access-token')).toBeNull();
        expect(screen.queryByTestId('user-debug-id-token')).toBeNull();
    });

    it('follows the session', () => {
        const client = createClient();
        client.adoptTokens(tokensFor('alice'));
        renderDialog(client);

        act(() => client.adoptTokens(tokensFor('bob')));

        expect(
            screen.getByTestId('user-debug-access-token').textContent
        ).toContain('"preferred_username": "bob"');
    });

    it('tells when there is no session', () => {
        renderDialog(createClient());

        expect(screen.getByTestId('user-debug-no-session')).toBeTruthy();
    });

    it('renders the section of the application', () => {
        const client = createClient();
        client.adoptTokens(tokensFor('alice'));
        renderDialog(client, () => <div data-testid="app-extra">Extra</div>);

        expect(screen.getByTestId('app-extra').textContent).toBe('Extra');
    });
});
