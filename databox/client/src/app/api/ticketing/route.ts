import {NextResponse} from 'next/server';
import type {CreateTicketResult} from '@/features/ticketing/types';
import {errorResponse, guardTicketingRequest} from '@/lib/ticketing/guard';
import {
    attachScreenshot,
    createJiraIssue,
    JiraError,
} from '@/lib/ticketing/jira';
import {
    parseTicketPayload,
    TicketValidationError,
} from '@/lib/ticketing/payload';
import {consumeRateLimit} from '@/lib/ticketing/rateLimit';
import {
    findJiraUserByEmail,
    resolveDefaultAssignee,
} from '@/lib/ticketing/users';

export const dynamic = 'force-dynamic';

/**
 * Creates a JIRA issue out of a user report, enriched with the page they were
 * on and their (server side verified) session. The user is the reporter when
 * their email matches a JIRA account.
 */
export async function POST(request: Request): Promise<Response> {
    const guard = await guardTicketingRequest(request);
    if (guard instanceof Response) {
        return guard;
    }
    const {jira, session} = guard;

    let payload;
    try {
        payload = parseTicketPayload(await request.json());
    } catch (e) {
        return errorResponse(
            e instanceof TicketValidationError ? e.message : 'Invalid payload',
            400
        );
    }

    const {allowed, retryAfter} = consumeRateLimit(session.userId);
    if (!allowed) {
        return errorResponse(
            'Too many tickets created, please retry later',
            429,
            {headers: {'Retry-After': String(retryAfter)}}
        );
    }

    const reporter = session.email
        ? await findJiraUserByEmail(jira, session.email)
        : undefined;
    const assigneeId =
        payload.assignee === undefined
            ? (await resolveDefaultAssignee(jira))?.id
            : (payload.assignee ?? undefined);

    let issue;
    try {
        issue = await createJiraIssue(jira, payload, session, {
            reporterId: reporter?.id,
            assigneeId,
        });
    } catch (e) {
        console.error('[ticketing] issue creation failed:', e);

        return errorResponse(
            e instanceof JiraError
                ? `JIRA rejected the ticket: ${e.message}`
                : 'Unable to create the ticket',
            502
        );
    }

    // The ticket exists: a failed screenshot upload must not fail the request.
    let screenshotAttached = false;
    if (payload.screenshot) {
        try {
            await attachScreenshot(jira, issue.key, payload.screenshot);
            screenshotAttached = true;
        } catch (e) {
            console.error('[ticketing] screenshot upload failed:', e);
        }
    }

    return NextResponse.json({
        ...issue,
        screenshotAttached,
    } satisfies CreateTicketResult);
}
