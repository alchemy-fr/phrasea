// @vitest-environment node
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import type {JiraConfig} from './config';
import {JiraError} from './jira';
import {
    findJiraUserByEmail,
    resetUserCache,
    resolveDefaultAssignee,
    searchAssignableUsers,
} from './users';

const cloud: JiraConfig = {
    baseUrl: 'https://acme.atlassian.net',
    apiVersion: '3',
    projectKey: 'DAM',
    issueType: 'Task',
    bugIssueType: 'Bug',
    labels: [],
    authorization: 'Basic xxx',
};

const server: JiraConfig = {
    ...cloud,
    baseUrl: 'https://jira.acme.com',
    apiVersion: '2',
    authorization: 'Bearer pat',
};

const fetchMock = vi.fn<typeof fetch>();

function json(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {'Content-Type': 'application/json'},
    });
}

function calledUrl(i = 0): URL {
    return new URL(String(fetchMock.mock.calls[i][0]));
}

const jane = {
    accountId: 'acc-jane',
    accountType: 'atlassian',
    displayName: 'Jane Doe',
    emailAddress: 'jane@acme.com',
    active: true,
};

describe('findJiraUserByEmail', () => {
    beforeEach(() => {
        resetUserCache();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        vi.useRealTimers();
    });

    it('picks the account showing the same email (Cloud)', async () => {
        fetchMock.mockResolvedValue(
            json([
                {...jane, accountId: 'acc-other', emailAddress: 'j@acme.com'},
                jane,
            ])
        );

        await expect(
            findJiraUserByEmail(cloud, 'Jane@Acme.com')
        ).resolves.toEqual({
            id: 'acc-jane',
            displayName: 'Jane Doe',
            email: 'jane@acme.com',
        });

        const url = calledUrl();
        expect(url.pathname).toBe('/rest/api/3/user/search');
        expect(url.searchParams.get('query')).toBe('Jane@Acme.com');
        expect(url.searchParams.get('maxResults')).toBe('10');
        expect(fetchMock.mock.calls[0][1]?.headers).toMatchObject({
            Authorization: 'Basic xxx',
        });
    });

    it('takes a single account hiding its email', async () => {
        fetchMock.mockResolvedValue(json([{...jane, emailAddress: undefined}]));

        await expect(
            findJiraUserByEmail(cloud, 'jane@acme.com')
        ).resolves.toMatchObject({id: 'acc-jane'});
    });

    it('gives up on ambiguous, inactive or non human accounts', async () => {
        fetchMock.mockResolvedValueOnce(
            json([
                {...jane, emailAddress: undefined},
                {...jane, accountId: 'acc-2', emailAddress: undefined},
            ])
        );
        await expect(
            findJiraUserByEmail(cloud, 'a@acme.com')
        ).resolves.toBeUndefined();

        fetchMock.mockResolvedValueOnce(json([{...jane, active: false}]));
        await expect(
            findJiraUserByEmail(cloud, 'jane@acme.com')
        ).resolves.toBeUndefined();

        fetchMock.mockResolvedValueOnce(
            json([{...jane, accountType: 'app', emailAddress: undefined}])
        );
        await expect(
            findJiraUserByEmail(cloud, 'b@acme.com')
        ).resolves.toBeUndefined();

        // A single account showing another email is not the user
        fetchMock.mockResolvedValueOnce(
            json([{...jane, emailAddress: 'other@acme.com'}])
        );
        await expect(
            findJiraUserByEmail(cloud, 'c@acme.com')
        ).resolves.toBeUndefined();
    });

    it('uses the username on Server / Data Center', async () => {
        fetchMock.mockResolvedValue(
            json([
                {
                    name: 'jdoe',
                    displayName: 'Jane Doe',
                    emailAddress: 'jane@acme.com',
                    active: true,
                },
            ])
        );

        await expect(
            findJiraUserByEmail(server, 'jane@acme.com')
        ).resolves.toMatchObject({id: 'jdoe'});

        const url = calledUrl();
        expect(url.pathname).toBe('/rest/api/2/user/search');
        expect(url.searchParams.get('username')).toBe('jane@acme.com');
    });

    it('caches a found account for an hour, a missing one for 10 minutes', async () => {
        const start = Date.parse('2026-12-01T10:00:00Z');
        const at = (minutes: number) =>
            vi.setSystemTime(start + minutes * 60 * 1000);
        vi.useFakeTimers({toFake: ['Date']});
        at(0);
        fetchMock.mockImplementation(async input =>
            new URL(String(input)).searchParams.get('query') === 'jane@acme.com'
                ? json([jane])
                : json([])
        );

        await findJiraUserByEmail(cloud, 'jane@acme.com');
        await findJiraUserByEmail(cloud, 'ghost@acme.com');
        at(30);
        await expect(
            findJiraUserByEmail(cloud, 'JANE@acme.com')
        ).resolves.toMatchObject({id: 'acc-jane'});
        await findJiraUserByEmail(cloud, 'ghost@acme.com');
        // The missing one was looked up again, not the found one
        expect(fetchMock).toHaveBeenCalledTimes(3);

        at(61);
        await findJiraUserByEmail(cloud, 'jane@acme.com');
        expect(fetchMock).toHaveBeenCalledTimes(4);
    });

    it('does not cache a failure', async () => {
        fetchMock.mockResolvedValueOnce(
            json({errorMessages: ['Unauthorized']}, 401)
        );
        await expect(
            findJiraUserByEmail(cloud, 'jane@acme.com')
        ).resolves.toBeUndefined();
        expect(console.error).toHaveBeenCalledWith(
            '[ticketing] reporter lookup failed:',
            expect.any(JiraError)
        );

        fetchMock.mockResolvedValueOnce(json([jane]));
        await expect(
            findJiraUserByEmail(cloud, 'jane@acme.com')
        ).resolves.toMatchObject({id: 'acc-jane'});
    });
});

describe('searchAssignableUsers', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('searches the assignable users of the project', async () => {
        fetchMock.mockResolvedValue(
            json([jane, {...jane, accountId: 'acc-bot', accountType: 'app'}])
        );

        await expect(searchAssignableUsers(cloud, 'jan')).resolves.toEqual([
            {id: 'acc-jane', displayName: 'Jane Doe', email: 'jane@acme.com'},
        ]);
        const url = calledUrl();
        expect(url.pathname).toBe('/rest/api/3/user/assignable/search');
        expect(url.searchParams.get('project')).toBe('DAM');
        expect(url.searchParams.get('query')).toBe('jan');
        expect(url.searchParams.get('maxResults')).toBe('20');
    });

    it('uses the username on Server / Data Center', async () => {
        fetchMock.mockResolvedValue(
            json([{name: 'jdoe', displayName: 'Jane Doe'}])
        );

        await expect(searchAssignableUsers(server, 'jan')).resolves.toEqual([
            {id: 'jdoe', displayName: 'Jane Doe', email: undefined},
        ]);
        const url = calledUrl();
        expect(url.pathname).toBe('/rest/api/2/user/assignable/search');
        expect(url.searchParams.get('username')).toBe('jan');
    });

    it('fails on a JIRA error', async () => {
        fetchMock.mockResolvedValue(json({errorMessages: ['Forbidden']}, 403));

        await expect(searchAssignableUsers(cloud, '')).rejects.toBeInstanceOf(
            JiraError
        );
    });
});

describe('resolveDefaultAssignee', () => {
    beforeEach(() => {
        resetUserCache();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('has none when not configured', async () => {
        await expect(resolveDefaultAssignee(cloud)).resolves.toBeUndefined();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('looks an email up', async () => {
        fetchMock.mockResolvedValue(json([jane]));

        await expect(
            resolveDefaultAssignee({...cloud, defaultAssignee: 'jane@acme.com'})
        ).resolves.toMatchObject({id: 'acc-jane'});
        expect(calledUrl().pathname).toBe('/rest/api/3/user/search');
    });

    it('reads the name of a raw id, and keeps the id when it cannot', async () => {
        fetchMock.mockResolvedValueOnce(json(jane));
        await expect(
            resolveDefaultAssignee({...cloud, defaultAssignee: 'acc-jane'})
        ).resolves.toMatchObject({id: 'acc-jane', displayName: 'Jane Doe'});
        expect(calledUrl().pathname).toBe('/rest/api/3/user');
        expect(calledUrl().searchParams.get('accountId')).toBe('acc-jane');

        fetchMock.mockResolvedValueOnce(json({}, 500));
        await expect(
            resolveDefaultAssignee({...server, defaultAssignee: 'jdoe'})
        ).resolves.toEqual({id: 'jdoe', displayName: 'jdoe'});
        expect(calledUrl(1).pathname).toBe('/rest/api/2/user');
        expect(calledUrl(1).searchParams.get('username')).toBe('jdoe');
    });
});
