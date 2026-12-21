import {describe, expect, it} from 'vitest';
import {WorkflowStatus} from '@/types/api';
import {routes} from '@/lib/routes';
import {
    hasWorkflowFilters,
    readWorkflowFilters,
    toWorkflowApiFilters,
    writeWorkflowFilters,
} from './workflowFilters';

describe('readWorkflowFilters', () => {
    it('reads every filter of the URL', () => {
        expect(
            readWorkflowFilters(
                new URLSearchParams(
                    'status=failure&type=asset-ingest&workspace=ws-1&task=t-1&from=2026-01-01&to=2026-01-31&sort=ended_asc'
                )
            )
        ).toEqual({
            status: 'failure',
            type: 'asset-ingest',
            workspace: 'ws-1',
            task: 't-1',
            from: '2026-01-01',
            to: '2026-01-31',
            sort: 'ended_asc',
        });
    });

    it('ignores an unknown status, sort or day', () => {
        expect(
            readWorkflowFilters(
                new URLSearchParams(
                    'status=toString&sort=random&from=yesterday&to=2026-1-1&type= '
                )
            )
        ).toEqual({});
    });

    it('leaves the default sort out', () => {
        expect(
            readWorkflowFilters(new URLSearchParams('sort=started_desc'))
        ).toEqual({});
    });
});

describe('writeWorkflowFilters', () => {
    it('writes the filters set, in a stable order', () => {
        expect(
            writeWorkflowFilters({
                sort: 'started_asc',
                task: 't-1',
                status: 'started',
                workspace: undefined,
            })
        ).toBe('status=started&task=t-1&sort=started_asc');
    });

    it('is empty without filter, the default sort included', () => {
        expect(writeWorkflowFilters({sort: 'started_desc'})).toBe('');
        expect(hasWorkflowFilters({sort: 'started_desc'})).toBe(false);
        expect(hasWorkflowFilters({type: 'asset-ingest'})).toBe(true);
    });

    it('reads back what it writes', () => {
        const filters = {
            status: 'cancelled',
            type: 'attributes-update',
            from: '2026-02-01',
            sort: 'ended_desc',
        } as const;

        expect(
            readWorkflowFilters(
                new URLSearchParams(writeWorkflowFilters(filters))
            )
        ).toEqual(filters);
    });
});

describe('toWorkflowApiFilters', () => {
    it('converts the filters to the API parameters', () => {
        const api = toWorkflowApiFilters({
            status: 'success',
            type: 'asset-ingest',
            workspace: 'ws-1',
            task: 't-1',
            from: '2026-01-01',
            to: '2026-01-31',
            sort: 'ended_asc',
        });

        expect(api).toMatchObject({
            status: WorkflowStatus.Success,
            type: 'asset-ingest',
            workspace: 'ws-1',
            operationTask: 't-1',
            order: {endedAt: 'asc'},
        });
        expect(new Date(api.startedAfter!).getTime()).toBe(
            new Date('2026-01-01T00:00:00').getTime()
        );
        expect(new Date(api.startedBefore!).getTime()).toBe(
            new Date('2026-01-31T23:59:59.999').getTime()
        );
    });

    it('sorts on the start, the last first, by default', () => {
        expect(toWorkflowApiFilters({})).toEqual({
            status: undefined,
            type: undefined,
            workspace: undefined,
            operationTask: undefined,
            startedAfter: undefined,
            startedBefore: undefined,
            order: {startedAt: 'desc'},
        });
    });
});

describe('routes.workflows', () => {
    it('keeps its URL without filter', () => {
        expect(routes.workflows()).toBe('/admin/workflows');
        expect(routes.workflows({})).toBe('/admin/workflows');
    });

    it('carries the filters', () => {
        expect(routes.workflows({task: 't-1', status: 'failure'})).toBe(
            '/admin/workflows?status=failure&task=t-1'
        );
    });
});
