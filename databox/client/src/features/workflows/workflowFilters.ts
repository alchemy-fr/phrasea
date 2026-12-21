import {WorkflowStatus} from '@/types/api';

export const workflowStatusFilters = {
    started: WorkflowStatus.Started,
    success: WorkflowStatus.Success,
    failure: WorkflowStatus.Failure,
    cancelled: WorkflowStatus.Cancelled,
} as const;

export type WorkflowStatusFilter = keyof typeof workflowStatusFilters;

/** `<field>_<direction>`; the default, `started_desc`, is left out of the URL */
export const workflowSorts = [
    'started_desc',
    'started_asc',
    'ended_desc',
    'ended_asc',
] as const;

export type WorkflowSort = (typeof workflowSorts)[number];

export const DEFAULT_WORKFLOW_SORT: WorkflowSort = 'started_desc';

/** The filters of the list of the workflows, kept in its URL */
export type WorkflowFilters = {
    status?: WorkflowStatusFilter;
    /** Workflow name before its first `:`, e.g. `asset-ingest` */
    type?: string;
    workspace?: string;
    /** The operation task that started the workflows */
    task?: string;
    /** Day of the start (YYYY-MM-DD), from… */
    from?: string;
    /** …to, included */
    to?: string;
    sort?: WorkflowSort;
};

/** The filters as `getWorkflows()` takes them */
export type WorkflowApiFilters = {
    status?: WorkflowStatus;
    type?: string;
    workspace?: string;
    operationTask?: string;
    startedAfter?: string;
    startedBefore?: string;
    order?: {startedAt?: 'asc' | 'desc'; endedAt?: 'asc' | 'desc'};
};

const STRING_PARAMS = ['type', 'workspace', 'task'] as const;
const DAY_PARAMS = ['from', 'to'] as const;
const PARAM_ORDER = [
    'status',
    ...STRING_PARAMS,
    ...DAY_PARAMS,
    'sort',
] as const;

const dayPattern = /^\d{4}-\d{2}-\d{2}$/;

function isStatusFilter(value: string | null): value is WorkflowStatusFilter {
    return !!value && Object.hasOwn(workflowStatusFilters, value);
}

function isSort(value: string | null): value is WorkflowSort {
    return (workflowSorts as readonly string[]).includes(value ?? '');
}

/** The filters of the URL; an unknown status, sort or day is ignored */
export function readWorkflowFilters(params: URLSearchParams): WorkflowFilters {
    const filters: WorkflowFilters = {};

    const status = params.get('status');
    if (isStatusFilter(status)) {
        filters.status = status;
    }
    for (const key of STRING_PARAMS) {
        const value = params.get(key)?.trim();
        if (value) {
            filters[key] = value;
        }
    }
    for (const key of DAY_PARAMS) {
        const value = params.get(key);
        if (value && dayPattern.test(value)) {
            filters[key] = value;
        }
    }
    const sort = params.get('sort');
    if (isSort(sort) && sort !== DEFAULT_WORKFLOW_SORT) {
        filters.sort = sort;
    }

    return filters;
}

/** The query string of the filters (without `?`), empty without any */
export function writeWorkflowFilters(filters: WorkflowFilters): string {
    const params = new URLSearchParams();
    for (const key of PARAM_ORDER) {
        const value = filters[key];
        if (value && !(key === 'sort' && value === DEFAULT_WORKFLOW_SORT)) {
            params.set(key, value);
        }
    }

    return params.toString();
}

export function hasWorkflowFilters(filters: WorkflowFilters): boolean {
    return writeWorkflowFilters(filters) !== '';
}

/** The days are those of the browser, from the first to the last instant */
export function toWorkflowApiFilters({
    status,
    type,
    workspace,
    task,
    from,
    to,
    sort = DEFAULT_WORKFLOW_SORT,
}: WorkflowFilters): WorkflowApiFilters {
    const [field, direction] = sort.split('_') as [
        'started' | 'ended',
        'asc' | 'desc',
    ];

    return {
        status: status ? workflowStatusFilters[status] : undefined,
        type,
        workspace,
        operationTask: task,
        startedAfter: from
            ? new Date(`${from}T00:00:00`).toISOString()
            : undefined,
        startedBefore: to
            ? new Date(`${to}T23:59:59.999`).toISOString()
            : undefined,
        order:
            field === 'ended' ? {endedAt: direction} : {startedAt: direction},
    };
}
