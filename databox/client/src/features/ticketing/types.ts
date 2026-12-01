/**
 * Shared contracts of the ticketing module (floating "report an issue" button
 * that pushes a ticket to JIRA). Used both by the client widget and by the
 * `/api/ticketing` route handler.
 */

export const ticketKinds = ['bug', 'improvement', 'question'] as const;

export type TicketKind = (typeof ticketKinds)[number];

export type TicketClientError = {
    at: string;
    message: string;
    source?: string;
    stack?: string;
};

/**
 * Snapshot of the page the user was on when the ticket was opened.
 * Collected in the browser (see ./context.ts).
 */
export type TicketPageContext = {
    url: string;
    path: string;
    title?: string;
    referrer?: string;
    /** UI language */
    locale?: string;
    /** Metadata language (user preferences) */
    dataLocale?: string;
    theme?: string;
    timezone?: string;
    viewport?: {width: number; height: number};
    screen?: {width: number; height: number; pixelRatio: number};
    userAgent?: string;
    capturedAt: string;
    /** Last uncaught errors / rejections seen on this page */
    errors?: TicketClientError[];
};

/**
 * Session of the reporter. Never sent by the browser: it is rebuilt on the
 * server from the (verified) access token, so it cannot be forged.
 */
export type TicketSessionContext = {
    userId: string;
    username?: string;
    email?: string;
    name?: string;
    roles?: string[];
    groups?: string[];
    /** Access token expiration, ISO 8601 */
    expiresAt?: string;
    /** Session id (`sid` claim) — matches the Keycloak session */
    sessionId?: string;
    clientId?: string;
    realm?: string;
};

/**
 * A JIRA user the ticket can be assigned to. `id` is the `accountId` on JIRA
 * Cloud (REST v3) and the username on Server / Data Center (REST v2).
 */
export type TicketAssignee = {
    id: string;
    displayName: string;
    email?: string;
};

export type TicketAssigneeSearchResult = {
    items: TicketAssignee[];
    /** The configured default assignee, only returned for an empty search */
    default?: TicketAssignee;
};

export type CreateTicketPayload = {
    kind: TicketKind;
    summary: string;
    description: string;
    page: TicketPageContext;
    /** Optional screenshot, as a `data:image/...;base64,` URL */
    screenshot?: string;
    /**
     * JIRA id of the assignee; `null` leaves the issue to the default
     * assignment of the JIRA project, absent applies the configured default
     * assignee.
     */
    assignee?: string | null;
};

export type CreateTicketResult = {
    key: string;
    url: string;
    screenshotAttached: boolean;
    /** The JIRA reporter is the user, not the service account */
    reporterSet: boolean;
    assigned: boolean;
};

export const summaryMaxLength = 200;
export const descriptionMaxLength = 10_000;
/** Max decoded size of an attached screenshot */
export const screenshotMaxBytes = 5 * 1024 * 1024;
export const assigneeIdMaxLength = 128;
export const assigneeQueryMaxLength = 100;
