import 'server-only';
import type {
    CreateTicketPayload,
    TicketKind,
    TicketSessionContext,
} from '@/features/ticketing/types';
import type {JiraConfig} from './config';
import {
    buildAdfDescription,
    buildWikiDescription,
    reporterLabel,
} from './description';

export class JiraError extends Error {
    constructor(
        message: string,
        public readonly status: number,
        /** Messages of the refused fields, by field name */
        public readonly fieldErrors: Record<string, string> = {}
    ) {
        super(message);
        this.name = 'JiraError';
    }
}

export type CreatedIssue = {
    key: string;
    url: string;
    /** The reporter given in the options was accepted */
    reporterSet: boolean;
    /** The assignee given in the options was accepted */
    assigned: boolean;
};

export type CreateIssueOptions = {
    /** JIRA id of the reporter: the service account when absent */
    reporterId?: string;
    /** JIRA id of the assignee: the project's default assignment when absent */
    assigneeId?: string;
};

function issueTypeFor(config: JiraConfig, kind: TicketKind): string {
    return kind === 'bug' ? config.bugIssueType : config.issueType;
}

function labelsFor(config: JiraConfig, kind: TicketKind): string[] {
    return [...new Set([...config.labels, `databox-${kind}`])];
}

/** A user field of an issue: by accountId on Cloud, by username on Server / DC */
export function userRef(
    config: JiraConfig,
    id: string
): {accountId: string} | {name: string} {
    return config.apiVersion === '3' ? {accountId: id} : {name: id};
}

export async function readJiraError(response: Response): Promise<JiraError> {
    const body = await response.text();
    try {
        const data = JSON.parse(body) as {
            errorMessages?: string[];
            errors?: Record<string, string>;
        };
        const fieldErrors = data.errors ?? {};
        const messages = [
            ...(data.errorMessages ?? []),
            ...Object.entries(fieldErrors).map(
                ([field, message]) => `${field}: ${message}`
            ),
        ];
        if (messages.length > 0) {
            return new JiraError(
                messages.join(' — '),
                response.status,
                fieldErrors
            );
        }
    } catch {
        // not JSON
    }

    return new JiraError(
        body.slice(0, 500) || response.statusText,
        response.status
    );
}

/**
 * Creates the issue. When JIRA refuses the reporter or the assignee (missing
 * "Modify Reporter" / "Assign Issues" permission, field not on the create
 * screen, user not assignable…), the issue is created again once without
 * them: a report is never lost because of these fields. Without the user as
 * reporter, the description starts with a "Reported by" line.
 */
export async function createJiraIssue(
    config: JiraConfig,
    payload: Pick<CreateTicketPayload, 'kind' | 'summary' | 'description'> & {
        page: CreateTicketPayload['page'];
    },
    session: TicketSessionContext,
    {reporterId, assigneeId}: CreateIssueOptions = {}
): Promise<CreatedIssue> {
    const post = (reporter?: string, assignee?: string) => {
        const input = {
            description: payload.description,
            page: payload.page,
            session,
            reportedBy: reporter ? undefined : reporterLabel(session),
        };

        return fetch(`${config.baseUrl}/rest/api/${config.apiVersion}/issue`, {
            method: 'POST',
            headers: {
                'Authorization': config.authorization,
                'Content-Type': 'application/json',
                'Accept': 'application/json',
            },
            cache: 'no-store',
            body: JSON.stringify({
                fields: {
                    project: {key: config.projectKey},
                    issuetype: {name: issueTypeFor(config, payload.kind)},
                    summary: payload.summary,
                    labels: labelsFor(config, payload.kind),
                    description:
                        config.apiVersion === '3'
                            ? buildAdfDescription(input)
                            : buildWikiDescription(input),
                    ...(reporter ? {reporter: userRef(config, reporter)} : {}),
                    ...(assignee ? {assignee: userRef(config, assignee)} : {}),
                },
            }),
        });
    };

    let reporter = reporterId;
    let assignee = assigneeId;
    let response = await post(reporter, assignee);

    if (response.status === 400 && (reporter || assignee)) {
        const error = await readJiraError(response);
        const refused = Object.keys(error.fieldErrors);
        const reporterRefused = !!reporter && refused.includes('reporter');
        const assigneeRefused = !!assignee && refused.includes('assignee');
        if (!reporterRefused && !assigneeRefused) {
            throw error;
        }
        console.warn(
            '[ticketing] JIRA refused the reporter or the assignee, retrying without:',
            error.message
        );
        if (reporterRefused) {
            reporter = undefined;
        }
        if (assigneeRefused) {
            assignee = undefined;
        }
        response = await post(reporter, assignee);
    }

    if (!response.ok) {
        throw await readJiraError(response);
    }

    const {key} = (await response.json()) as {key: string};

    return {
        key,
        url: `${config.baseUrl}/browse/${key}`,
        reporterSet: !!reporter,
        assigned: !!assignee,
    };
}

/**
 * Attaches the screenshot (a `data:` URL) to an existing issue.
 */
export async function attachScreenshot(
    config: JiraConfig,
    issueKey: string,
    dataUrl: string
): Promise<void> {
    const match = /^data:(image\/(png|jpeg|webp));base64,(.+)$/s.exec(dataUrl);
    if (!match) {
        throw new JiraError('Unsupported screenshot format', 400);
    }
    const [, mimeType, extension, base64] = match;
    const blob = new Blob([Buffer.from(base64, 'base64')], {type: mimeType});

    const form = new FormData();
    form.append(
        'file',
        blob,
        `screenshot-${Date.now()}.${extension === 'jpeg' ? 'jpg' : extension}`
    );

    const response = await fetch(
        `${config.baseUrl}/rest/api/${config.apiVersion}/issue/${encodeURIComponent(
            issueKey
        )}/attachments`,
        {
            method: 'POST',
            headers: {
                'Authorization': config.authorization,
                'Accept': 'application/json',
                // Required by JIRA's XSRF check on attachment uploads
                'X-Atlassian-Token': 'no-check',
            },
            cache: 'no-store',
            body: form,
        }
    );

    if (!response.ok) {
        throw await readJiraError(response);
    }
}
