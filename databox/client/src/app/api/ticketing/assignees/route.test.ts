// @vitest-environment node
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {resetRateLimits} from '@/lib/ticketing/rateLimit';

const mocks = vi.hoisted(() => ({
    enabled: true,
    resolveSession: vi.fn(),
    searchAssignableUsers: vi.fn(),
    resolveDefaultAssignee: vi.fn(),
}));

vi.mock('@/lib/config/server', () => ({
    getServerConfig: () => ({ticketing: {enabled: mocks.enabled}}),
}));

vi.mock('@/lib/ticketing/session', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/ticketing/session')>()),
    resolveSession: mocks.resolveSession,
}));

vi.mock('@/lib/ticketing/users', () => ({
    searchAssignableUsers: mocks.searchAssignableUsers,
    resolveDefaultAssignee: mocks.resolveDefaultAssignee,
}));

const {GET} = await import('./route');

const jane = {id: 'acc-jane', displayName: 'Jane Doe'};
const lead = {id: 'acc-lead', displayName: 'Lead'};

function get(query: string, token: string | null = 'token'): Request {
    return new Request(
        `https://databox.example.com/api/ticketing/assignees?q=${encodeURIComponent(query)}`,
        {headers: token ? {Authorization: `Bearer ${token}`} : {}}
    );
}

describe('GET /api/ticketing/assignees', () => {
    beforeEach(() => {
        resetRateLimits();
        mocks.enabled = true;
        mocks.resolveSession.mockReset().mockResolvedValue({userId: 'u-1'});
        mocks.searchAssignableUsers.mockReset().mockResolvedValue([jane]);
        mocks.resolveDefaultAssignee.mockReset().mockResolvedValue(lead);
        vi.stubEnv('DATABOX_TICKETING_JIRA_URL', 'https://jira.example.com');
        vi.stubEnv('DATABOX_TICKETING_JIRA_API_TOKEN', 'secret');
        vi.stubEnv('DATABOX_TICKETING_JIRA_PROJECT_KEY', 'DAM');
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
    });

    afterEach(() => {
        vi.unstubAllEnvs();
        vi.restoreAllMocks();
    });

    it('is not exposed when the module is disabled', async () => {
        mocks.enabled = false;

        expect((await GET(get(''))).status).toBe(404);
        expect(mocks.searchAssignableUsers).not.toHaveBeenCalled();
    });

    it('fails when JIRA is not configured', async () => {
        vi.stubEnv('DATABOX_TICKETING_JIRA_PROJECT_KEY', '');

        expect((await GET(get(''))).status).toBe(503);
    });

    it('requires a valid access token', async () => {
        expect((await GET(get('', null))).status).toBe(401);

        const {InvalidTokenError} = await import('@/lib/ticketing/session');
        mocks.resolveSession.mockRejectedValue(new InvalidTokenError());
        expect((await GET(get(''))).status).toBe(401);
        expect(mocks.searchAssignableUsers).not.toHaveBeenCalled();
    });

    it('returns the default assignee with an empty search only', async () => {
        const all = await GET(get('  '));
        expect(all.status).toBe(200);
        await expect(all.json()).resolves.toEqual({
            items: [jane],
            default: lead,
        });
        expect(mocks.searchAssignableUsers).toHaveBeenLastCalledWith(
            expect.objectContaining({projectKey: 'DAM'}),
            ''
        );

        const some = await GET(get(' jan '));
        await expect(some.json()).resolves.toEqual({items: [jane]});
        expect(mocks.searchAssignableUsers).toHaveBeenLastCalledWith(
            expect.anything(),
            'jan'
        );
        expect(mocks.resolveDefaultAssignee).toHaveBeenCalledTimes(1);
    });

    it('caps the search', async () => {
        await GET(get('x'.repeat(500)));

        expect(mocks.searchAssignableUsers.mock.calls[0][1]).toHaveLength(100);
    });

    it('reports a JIRA failure', async () => {
        mocks.searchAssignableUsers.mockRejectedValue(new Error('down'));
        const response = await GET(get('jan'));

        expect(response.status).toBe(502);
        await expect(response.json()).resolves.toEqual({
            message: 'Unable to search Jira users',
        });
    });

    it('rate limits a flooding user', async () => {
        for (let i = 0; i < 60; i++) {
            expect((await GET(get('jan'))).status).toBe(200);
        }
        const response = await GET(get('jan'));

        expect(response.status).toBe(429);
        expect(response.headers.get('Retry-After')).toBeTruthy();
        expect(mocks.searchAssignableUsers).toHaveBeenCalledTimes(60);
    });
});
