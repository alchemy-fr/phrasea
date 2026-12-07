'use client';

import {getAuthClient} from '@/lib/auth/client';
import type {
    CreateTicketPayload,
    CreateTicketResult,
    TicketAssigneeSearchResult,
} from './types';

/**
 * The calls go to our own route handlers, which are the only place holding
 * the JIRA credentials. The reporter is the signed-in user, even while
 * impersonating another one.
 */
async function authHeaders(): Promise<Record<string, string>> {
    const token = await getAuthClient()
        .getAccessToken()
        .catch(() => undefined);

    return token ? {Authorization: `Bearer ${token}`} : {};
}

async function failure(response: Response): Promise<Error> {
    const message = await response
        .json()
        .then((data: {message?: string}) => data?.message)
        .catch(() => undefined);

    return new Error(message ?? `Request failed (${response.status})`);
}

export async function createTicket(
    payload: CreateTicketPayload
): Promise<CreateTicketResult> {
    const response = await fetch('/api/ticketing', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            ...(await authHeaders()),
        },
        body: JSON.stringify(payload),
    });

    if (!response.ok) {
        throw await failure(response);
    }

    return (await response.json()) as CreateTicketResult;
}

/** The JIRA users the ticket can be assigned to, and the default one */
export async function searchAssignees(
    query: string,
    signal?: AbortSignal
): Promise<TicketAssigneeSearchResult> {
    const response = await fetch(
        `/api/ticketing/assignees?q=${encodeURIComponent(query)}`,
        {headers: await authHeaders(), signal}
    );

    if (!response.ok) {
        throw await failure(response);
    }

    return (await response.json()) as TicketAssigneeSearchResult;
}
