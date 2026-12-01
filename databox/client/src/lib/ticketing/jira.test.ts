// @vitest-environment node
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import type {TicketPageContext} from '@/features/ticketing/types';
import type {JiraConfig} from './config';
import {createJiraIssue, JiraError} from './jira';

const cloud: JiraConfig = {
    baseUrl: 'https://acme.atlassian.net',
    apiVersion: '3',
    projectKey: 'DAM',
    issueType: 'Task',
    bugIssueType: 'Bug',
    labels: ['databox'],
    authorization: 'Basic xxx',
};

const server: JiraConfig = {...cloud, apiVersion: '2'};

const page: TicketPageContext = {
    url: 'https://databox.example.com/assets',
    path: '/assets',
    capturedAt: '2026-12-01T08:00:00.000Z',
};

const payload = {
    kind: 'bug' as const,
    summary: 'Search is broken',
    description: 'It returns nothing',
    page,
};

const session = {
    userId: 'u-1',
    username: 'jdoe',
    name: 'Jane Doe',
    email: 'jane@acme.com',
};

const fetchMock = vi.fn<typeof fetch>();

function json(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {'Content-Type': 'application/json'},
    });
}

function sentFields(i: number): Record<string, any> {
    return JSON.parse(String(fetchMock.mock.calls[i][1]?.body)).fields;
}

describe('createJiraIssue', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        vi.spyOn(console, 'warn').mockImplementation(() => undefined);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('sets the reporter and the assignee by accountId on Cloud', async () => {
        fetchMock.mockResolvedValue(json({key: 'DAM-1'}, 201));

        await expect(
            createJiraIssue(cloud, payload, session, {
                reporterId: 'acc-jane',
                assigneeId: 'acc-lead',
            })
        ).resolves.toEqual({
            key: 'DAM-1',
            url: 'https://acme.atlassian.net/browse/DAM-1',
            reporterSet: true,
            assigned: true,
        });

        const fields = sentFields(0);
        expect(fields.reporter).toEqual({accountId: 'acc-jane'});
        expect(fields.assignee).toEqual({accountId: 'acc-lead'});
        expect(JSON.stringify(fields.description)).not.toContain('Reported by');
    });

    it('sets them by username on Server / Data Center', async () => {
        fetchMock.mockResolvedValue(json({key: 'DAM-1'}, 201));

        await createJiraIssue(server, payload, session, {
            reporterId: 'jdoe',
            assigneeId: 'lead',
        });

        const fields = sentFields(0);
        expect(fields.reporter).toEqual({name: 'jdoe'});
        expect(fields.assignee).toEqual({name: 'lead'});
    });

    it('names the user in the description without a JIRA reporter', async () => {
        fetchMock.mockResolvedValue(json({key: 'DAM-1'}, 201));

        await expect(
            createJiraIssue(server, payload, session)
        ).resolves.toMatchObject({reporterSet: false, assigned: false});

        const fields = sentFields(0);
        expect(fields).not.toHaveProperty('reporter');
        expect(fields).not.toHaveProperty('assignee');
        expect(fields.description).toMatch(
            /^Reported by Jane Doe <jane@acme.com>/
        );
    });

    it('retries without a refused reporter', async () => {
        fetchMock
            .mockResolvedValueOnce(
                json(
                    {
                        errors: {
                            reporter:
                                'Field cannot be set. It is not on the appropriate screen.',
                        },
                    },
                    400
                )
            )
            .mockResolvedValueOnce(json({key: 'DAM-2'}, 201));

        await expect(
            createJiraIssue(cloud, payload, session, {
                reporterId: 'acc-jane',
                assigneeId: 'acc-lead',
            })
        ).resolves.toMatchObject({
            key: 'DAM-2',
            reporterSet: false,
            assigned: true,
        });

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const retried = sentFields(1);
        expect(retried).not.toHaveProperty('reporter');
        expect(retried.assignee).toEqual({accountId: 'acc-lead'});
        expect(retried.description.content[0]).toEqual({
            type: 'paragraph',
            content: [
                {type: 'text', text: 'Reported by Jane Doe <jane@acme.com>'},
            ],
        });
    });

    it('retries without a refused assignee', async () => {
        fetchMock
            .mockResolvedValueOnce(
                json(
                    {errors: {assignee: 'User cannot be assigned issues.'}},
                    400
                )
            )
            .mockResolvedValueOnce(json({key: 'DAM-3'}, 201));

        await expect(
            createJiraIssue(cloud, payload, session, {
                reporterId: 'acc-jane',
                assigneeId: 'acc-nobody',
            })
        ).resolves.toMatchObject({reporterSet: true, assigned: false});

        const retried = sentFields(1);
        expect(retried.reporter).toEqual({accountId: 'acc-jane'});
        expect(retried).not.toHaveProperty('assignee');
    });

    it('fails on any other refusal, without retrying', async () => {
        fetchMock.mockResolvedValue(
            json({errors: {summary: 'Summary is required'}}, 400)
        );

        const error = await createJiraIssue(cloud, payload, session, {
            reporterId: 'acc-jane',
        }).catch(e => e);

        expect(error).toBeInstanceOf(JiraError);
        expect(error.status).toBe(400);
        expect(error.message).toBe('summary: Summary is required');
        expect(error.fieldErrors).toEqual({summary: 'Summary is required'});
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});
