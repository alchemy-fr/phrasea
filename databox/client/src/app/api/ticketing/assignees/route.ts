import {NextResponse} from 'next/server';
import {
    assigneeQueryMaxLength,
    type TicketAssigneeSearchResult,
} from '@/features/ticketing/types';
import {errorResponse, guardTicketingRequest} from '@/lib/ticketing/guard';
import {consumeAssigneeSearchRateLimit} from '@/lib/ticketing/rateLimit';
import {
    resolveDefaultAssignee,
    searchAssignableUsers,
} from '@/lib/ticketing/users';

export const dynamic = 'force-dynamic';

/**
 * Searches the JIRA users the ticket can be assigned to (`?q=`). An empty
 * search also returns the configured default assignee, to pre-fill the form.
 */
export async function GET(request: Request): Promise<Response> {
    const guard = await guardTicketingRequest(request);
    if (guard instanceof Response) {
        return guard;
    }
    const {jira, session} = guard;

    const {allowed, retryAfter} = consumeAssigneeSearchRateLimit(
        session.userId
    );
    if (!allowed) {
        return errorResponse('Too many searches, please retry later', 429, {
            headers: {'Retry-After': String(retryAfter)},
        });
    }

    const query = (new URL(request.url).searchParams.get('q') ?? '')
        .trim()
        .slice(0, assigneeQueryMaxLength);

    try {
        const [items, defaultAssignee] = await Promise.all([
            searchAssignableUsers(jira, query),
            query ? undefined : resolveDefaultAssignee(jira),
        ]);

        return NextResponse.json({
            items,
            ...(defaultAssignee ? {default: defaultAssignee} : {}),
        } satisfies TicketAssigneeSearchResult);
    } catch (e) {
        console.error('[ticketing] assignee search failed:', e);

        return errorResponse('Unable to search Jira users', 502);
    }
}
