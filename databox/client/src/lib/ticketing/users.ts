import 'server-only';
import type {TicketAssignee} from '@/features/ticketing/types';
import type {JiraConfig} from './config';
import {JiraError, readJiraError} from './jira';

/** A user as returned by the JIRA user endpoints (v2 and v3) */
type JiraUser = {
    /** Cloud (v3) */
    accountId?: string;
    accountType?: string;
    /** Server / Data Center (v2) */
    name?: string;
    displayName?: string;
    emailAddress?: string;
    active?: boolean;
};

const foundTtlMs = 60 * 60 * 1000;
const notFoundTtlMs = 10 * 60 * 1000;
const maxCacheEntries = 1_000;

type CacheEntry = {user: TicketAssignee | undefined; expiresAt: number};

/**
 * Lookups by email or by id, per process: the reporter is looked up for
 * every ticket. Errors are not cached.
 */
const cache = new Map<string, CacheEntry>();

export function resetUserCache(): void {
    cache.clear();
}

async function cached(
    key: string,
    load: () => Promise<TicketAssignee | undefined>
): Promise<TicketAssignee | undefined> {
    const now = Date.now();
    const hit = cache.get(key);
    if (hit && hit.expiresAt > now) {
        return hit.user;
    }

    const user = await load();
    if (cache.size >= maxCacheEntries) {
        for (const [k, entry] of cache) {
            if (entry.expiresAt <= now) {
                cache.delete(k);
            }
        }
        if (cache.size >= maxCacheEntries) {
            cache.delete(cache.keys().next().value!);
        }
    }
    cache.set(key, {
        user,
        expiresAt: now + (user ? foundTtlMs : notFoundTtlMs),
    });

    return user;
}

function cacheKey(config: JiraConfig, kind: string, value: string): string {
    return `${config.baseUrl}|${config.apiVersion}|${kind}|${value}`;
}

async function getJson<T>(
    config: JiraConfig,
    path: string,
    params: Record<string, string | undefined>
): Promise<T> {
    const url = new URL(
        `${config.baseUrl}/rest/api/${config.apiVersion}/${path}`
    );
    for (const [name, value] of Object.entries(params)) {
        if (value) {
            url.searchParams.set(name, value);
        }
    }

    const response = await fetch(url, {
        headers: {
            Authorization: config.authorization,
            Accept: 'application/json',
        },
        cache: 'no-store',
    });
    if (!response.ok) {
        throw await readJiraError(response);
    }

    return (await response.json()) as T;
}

/** Active human accounts only (Cloud also lists apps and customers) */
function isPerson(config: JiraConfig, user: JiraUser): boolean {
    return (
        user.active !== false &&
        (config.apiVersion !== '3' || user.accountType === 'atlassian')
    );
}

function toAssignee(
    config: JiraConfig,
    user: JiraUser
): TicketAssignee | undefined {
    const id = config.apiVersion === '3' ? user.accountId : user.name;
    if (!id) {
        return undefined;
    }

    return {
        id,
        displayName: user.displayName || id,
        email: user.emailAddress || undefined,
    };
}

async function searchByEmail(
    config: JiraConfig,
    email: string
): Promise<TicketAssignee | undefined> {
    const users = await getJson<JiraUser[]>(config, 'user/search', {
        [config.apiVersion === '3' ? 'query' : 'username']: email,
        maxResults: '10',
    });
    const candidates = users.filter(u => isPerson(config, u));
    const lower = email.toLowerCase();
    const user =
        candidates.find(u => u.emailAddress?.toLowerCase() === lower) ??
        // JIRA Cloud hides the email of most accounts: a single match of
        // the query is then the user, unless it shows another email.
        (candidates.length === 1 && !candidates[0].emailAddress
            ? candidates[0]
            : undefined);

    return user ? toAssignee(config, user) : undefined;
}

function lookupByEmail(
    config: JiraConfig,
    email: string
): Promise<TicketAssignee | undefined> {
    return cached(cacheKey(config, 'email', email.toLowerCase()), () =>
        searchByEmail(config, email)
    );
}

/**
 * The JIRA account of an email, `undefined` when there is none, when several
 * accounts may match or when the lookup fails.
 */
export async function findJiraUserByEmail(
    config: JiraConfig,
    email: string
): Promise<TicketAssignee | undefined> {
    try {
        return await lookupByEmail(config, email);
    } catch (e) {
        console.error('[ticketing] reporter lookup failed:', e);

        return undefined;
    }
}

/** The users of the project an issue can be assigned to */
export async function searchAssignableUsers(
    config: JiraConfig,
    query: string
): Promise<TicketAssignee[]> {
    const users = await getJson<JiraUser[]>(config, 'user/assignable/search', {
        project: config.projectKey,
        [config.apiVersion === '3' ? 'query' : 'username']: query,
        maxResults: '20',
    });

    return users
        .filter(u => isPerson(config, u))
        .map(u => toAssignee(config, u))
        .filter((u): u is TicketAssignee => !!u);
}

async function loadUserById(
    config: JiraConfig,
    id: string
): Promise<TicketAssignee | undefined> {
    try {
        const user = await getJson<JiraUser>(config, 'user', {
            [config.apiVersion === '3' ? 'accountId' : 'username']: id,
        });

        return toAssignee(config, user);
    } catch (e) {
        if (e instanceof JiraError && e.status === 404) {
            return undefined;
        }
        throw e;
    }
}

/**
 * The configured default assignee (`DATABOX_TICKETING_JIRA_DEFAULT_ASSIGNEE`):
 * an email is looked up like the reporter, a raw JIRA id is kept even when
 * its name cannot be read (JIRA decides whether it is assignable).
 */
export async function resolveDefaultAssignee(
    config: JiraConfig
): Promise<TicketAssignee | undefined> {
    const value = config.defaultAssignee;
    if (!value) {
        return undefined;
    }

    try {
        if (value.includes('@')) {
            return await lookupByEmail(config, value);
        }

        return (
            (await cached(cacheKey(config, 'id', value), () =>
                loadUserById(config, value)
            )) ?? {id: value, displayName: value}
        );
    } catch (e) {
        console.error('[ticketing] default assignee lookup failed:', e);

        return value.includes('@')
            ? undefined
            : {id: value, displayName: value};
    }
}
