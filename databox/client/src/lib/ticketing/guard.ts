import 'server-only';
import {NextResponse} from 'next/server';
import type {TicketSessionContext} from '@/features/ticketing/types';
import {getServerConfig} from '@/lib/config/server';
import {getJiraConfig, type JiraConfig, TicketingConfigError} from './config';
import {getBearerToken, InvalidTokenError, resolveSession} from './session';

export function errorResponse(
    message: string,
    status: number,
    extra?: ResponseInit
): Response {
    return NextResponse.json({message}, {status, ...extra});
}

export type TicketingRequest = {
    jira: JiraConfig;
    /** Rebuilt from the verified access token */
    session: TicketSessionContext;
};

/**
 * Checks shared by the ticketing route handlers: the module is enabled and
 * configured, and the request carries a token Keycloak accepts. Resolves to
 * the error response to send otherwise.
 */
export async function guardTicketingRequest(
    request: Request
): Promise<TicketingRequest | Response> {
    if (!getServerConfig().ticketing.enabled) {
        return errorResponse('Ticketing is disabled', 404);
    }

    let jira;
    try {
        jira = getJiraConfig();
    } catch (e) {
        if (e instanceof TicketingConfigError) {
            console.error('[ticketing] misconfigured:', e.message);

            return errorResponse('Ticketing is not configured', 503);
        }
        throw e;
    }

    const token = getBearerToken(request);
    if (!token) {
        return errorResponse('Authentication required', 401);
    }

    try {
        return {jira, session: await resolveSession(token)};
    } catch (e) {
        if (e instanceof InvalidTokenError) {
            return errorResponse('Authentication required', 401);
        }
        console.error('[ticketing] unable to verify the session:', e);

        return errorResponse('Unable to verify the session', 502);
    }
}
