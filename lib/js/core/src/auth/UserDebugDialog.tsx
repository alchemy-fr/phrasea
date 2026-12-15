'use client';

import {type ComponentType, type ReactNode, useEffect, useReducer} from 'react';
import {useTranslation} from 'react-i18next';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@alchemy/ui/ui/dialog';
import {Alert, Badge} from '@alchemy/ui/ui/misc';
import {CopyButton} from '@alchemy/ui/ui/copy-button';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {
    type AuthUser,
    decodeJwt,
    decodeJwtHeader,
    type OidcClient,
    type Tokens,
} from './oidc';

type Claims = Record<string, unknown>;

type Decoded =
    | {header: Claims; payload: Claims; error?: undefined}
    | {header?: undefined; payload?: undefined; error: string};

function decode(token: string): Decoded {
    try {
        return {header: decodeJwtHeader(token), payload: decodeJwt(token)};
    } catch (e) {
        return {error: e instanceof Error ? e.message : String(e)};
    }
}

function readUser(client: OidcClient): AuthUser | undefined {
    try {
        return client.getUser();
    } catch {
        return undefined;
    }
}

function nowSeconds(): number {
    return Math.floor(Date.now() / 1000);
}

/**
 * Re-renders on every session change. The props of a modal are frozen when
 * it opens: the tokens are read from the client at each render instead.
 */
function useSession(client: OidcClient): {
    tokens: Tokens | undefined;
    user: AuthUser | undefined;
} {
    const [, rerender] = useReducer((n: number) => n + 1, 0);
    useEffect(() => client.subscribe(() => rerender()), [client]);

    return {tokens: client.getTokens(), user: readUser(client)};
}

function asText(value: unknown): string | undefined {
    if (value === undefined || value === null || value === '') {
        return undefined;
    }
    if (Array.isArray(value)) {
        return value.map(String).join(', ');
    }

    return String(value);
}

function Expiry({at}: {at: number}) {
    const {t, i18n} = useTranslation();
    const remaining = at - nowSeconds();

    return (
        <span className="inline-flex flex-wrap items-center gap-2">
            {new Date(at * 1000).toLocaleString(i18n.language)}
            {remaining > 0 ? (
                <span className="text-muted-foreground">
                    {t('user.debug.expires_in', 'in {{minutes}} min', {
                        minutes: Math.ceil(remaining / 60),
                    })}
                </span>
            ) : (
                <Badge variant="destructive">
                    {t('user.debug.expired', 'Expired')}
                </Badge>
            )}
        </span>
    );
}

function DateValue({at}: {at: unknown}) {
    const {i18n} = useTranslation();
    if (typeof at !== 'number') {
        return null;
    }

    return <>{new Date(at * 1000).toLocaleString(i18n.language)}</>;
}

function Section({
    title,
    actions,
    children,
}: {
    title: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="flex flex-col gap-2">
            <div className="flex items-center gap-1">
                <h3 className="text-sm font-semibold">{title}</h3>
                {actions}
            </div>
            {children}
        </section>
    );
}

function Json({value, testId}: {value: Claims; testId?: string}) {
    return (
        <pre
            data-testid={testId}
            className="max-h-[40vh] overflow-auto rounded-md bg-muted p-3 text-xs"
        >
            {JSON.stringify(value, null, 2)}
        </pre>
    );
}

function DecodedToken({token, testId}: {token: string; testId: string}) {
    const {t} = useTranslation();
    const decoded = decode(token);

    if (decoded.error !== undefined) {
        return (
            <Alert variant="destructive" data-testid={`${testId}-error`}>
                {t(
                    'user.debug.unreadable',
                    'This token could not be decoded: {{error}}',
                    {error: decoded.error}
                )}
            </Alert>
        );
    }

    return (
        <>
            <div className="text-xs font-medium text-muted-foreground">
                {t('user.debug.header', 'Header')}
            </div>
            <Json value={decoded.header} testId={`${testId}-header`} />
            <div className="text-xs font-medium text-muted-foreground">
                {t('user.debug.payload', 'Payload')}
            </div>
            <Json value={decoded.payload} testId={testId} />
        </>
    );
}

function Summary({tokens, user}: {tokens: Tokens; user?: AuthUser}) {
    const {t} = useTranslation();
    const claims = decode(tokens.accessToken).payload ?? {};
    const rows: [string, ReactNode][] = [];
    const add = (label: string, value: ReactNode) => {
        if (value !== undefined && value !== null && value !== '') {
            rows.push([label, value]);
        }
    };

    add('username', user?.username);
    add('sub', asText(claims.sub));
    add('email', user?.email);
    add('name', user?.name);
    for (const claim of ['iss', 'azp', 'aud', 'sid', 'scope']) {
        add(claim, asText(claims[claim]));
    }
    if (user) {
        add('roles', asText(user.roles) ?? '—');
        add('groups', asText(user.groups) ?? '—');
        add('canImpersonate', String(!!user.canImpersonate));
        add('canViewOAuthClients', String(!!user.canViewOAuthClients));
        add('canManageOAuthClients', String(!!user.canManageOAuthClients));
        add('canManageGroups', String(!!user.canManageGroups));
    }
    if (typeof claims.iat === 'number') {
        add('iat', <DateValue at={claims.iat} />);
    }
    if (typeof claims.auth_time === 'number') {
        add('auth_time', <DateValue at={claims.auth_time} />);
    }
    add(
        t('user.debug.access_token_expires', 'Access token expires'),
        <Expiry at={tokens.expiresAt} />
    );
    if (tokens.refreshExpiresAt) {
        add(
            t('user.debug.refresh_token_expires', 'Refresh token expires'),
            <Expiry at={tokens.refreshExpiresAt} />
        );
    }

    return (
        <dl
            data-testid="user-debug-summary"
            className="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm"
        >
            {rows.map(([label, value]) => (
                <div key={label} className="contents">
                    <dt className="font-mono text-xs leading-5 text-muted-foreground">
                        {label}
                    </dt>
                    <dd className="break-words">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

/**
 * What the tokens of the signed-in user say: their decoded claims (without
 * checking the signature), expirations, roles and groups. The tokens
 * themselves are never shown; only the access token can be copied.
 */
export function UserDebugDialog({
    open,
    onOpenChange,
    client,
    Extra,
}: ModalProps & {
    client: OidcClient;
    /** Section of the application, below the tokens */
    Extra?: ComponentType;
}) {
    const {t} = useTranslation();
    const {tokens, user} = useSession(client);
    const copyLabel = t('user.debug.copy_access_token', 'Copy access token');

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent size="lg" data-testid="user-debug-dialog">
                <DialogHeader>
                    <DialogTitle>{t('user.debug', 'Debug user')}</DialogTitle>
                    <DialogDescription>
                        {t(
                            'user.debug.description',
                            'Your tokens, decoded in your browser without checking their signature.'
                        )}
                    </DialogDescription>
                </DialogHeader>
                <DialogBody className="flex flex-col gap-6">
                    {tokens ? (
                        <>
                            <Section title={t('user.debug.summary', 'Summary')}>
                                <Summary tokens={tokens} user={user} />
                            </Section>
                            <Section
                                title={t(
                                    'user.debug.access_token',
                                    'Access token'
                                )}
                                actions={
                                    <CopyButton
                                        value={tokens.accessToken}
                                        label={copyLabel}
                                        aria-label={copyLabel}
                                        data-testid="user-debug-copy-access-token"
                                    />
                                }
                            >
                                <DecodedToken
                                    token={tokens.accessToken}
                                    testId="user-debug-access-token"
                                />
                            </Section>
                            {tokens.idToken ? (
                                <Section
                                    title={t('user.debug.id_token', 'ID token')}
                                >
                                    <DecodedToken
                                        token={tokens.idToken}
                                        testId="user-debug-id-token"
                                    />
                                </Section>
                            ) : null}
                        </>
                    ) : (
                        <p
                            data-testid="user-debug-no-session"
                            className="text-sm text-muted-foreground"
                        >
                            {t(
                                'user.debug.no_session',
                                'You are not signed in.'
                            )}
                        </p>
                    )}
                    {Extra ? (
                        <Section
                            title={t('user.debug.application', 'Application')}
                        >
                            <Extra />
                        </Section>
                    ) : null}
                </DialogBody>
            </DialogContent>
        </Dialog>
    );
}
