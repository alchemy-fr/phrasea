/**
 * Rate limits of ticket creation and of the assignee search, per user. In
 * memory and per process (and thus per replica), which is enough to stop an
 * accidental flood of JIRA issues or requests.
 */
import {
    createFixedWindowLimiter,
    type RateLimitResult,
} from '@alchemy/core/server/rateLimit';

export type {RateLimitResult};

export const ticketRateLimit = {
    max: 5,
    windowMs: 10 * 60 * 1000,
};

export const assigneeSearchRateLimit = {
    max: 60,
    windowMs: 60 * 1000,
};

const limiter = createFixedWindowLimiter(ticketRateLimit);
const searchLimiter = createFixedWindowLimiter(assigneeSearchRateLimit);

export function consumeRateLimit(
    key: string,
    now = Date.now()
): RateLimitResult {
    return limiter.consume(key, now);
}

export function consumeAssigneeSearchRateLimit(
    key: string,
    now = Date.now()
): RateLimitResult {
    return searchLimiter.consume(key, now);
}

export function resetRateLimits(): void {
    limiter.reset();
    searchLimiter.reset();
}
