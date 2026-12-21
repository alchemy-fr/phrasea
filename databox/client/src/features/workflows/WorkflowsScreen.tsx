'use client';

import {useCallback, useMemo} from 'react';
import {useTranslation} from 'react-i18next';
import type {TFunction} from 'i18next';
import Link from 'next/link';
import {usePathname, useRouter, useSearchParams} from 'next/navigation';
import {useInfiniteQuery} from '@tanstack/react-query';
import {
    FolderIcon,
    ImageIcon,
    ListChecksIcon,
    RefreshCwIcon,
    WorkflowIcon,
    XIcon,
} from 'lucide-react';
import {type Workflow, WorkflowStatus} from '@/types/api';
import {getWorkflows} from '@/lib/api/misc';
import {RequireAuth} from '@/lib/auth/RequireAuth';
import {AppRole, useAuth} from '@/lib/auth/AuthProvider';
import {Button} from '@alchemy/ui/ui/button';
import {
    Badge,
    EmptyState,
    Progress,
    Skeleton,
    Tabs,
    TabsList,
    TabsTrigger,
} from '@alchemy/ui/ui/misc';
import {Input, Label} from '@alchemy/ui/ui/input';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {WorkspaceSelect} from '@/components/form/selects';
import {usePageTrail} from '@/components/layout/layoutStore';
import {useWorkspace} from '@/features/collections/collectionStore';
import {formatDateTime} from '@/lib/utils/format';
import {routes} from '@/lib/routes';
import {formatJobDuration} from './jobStatus';
import {
    WorkflowStatusDot,
    workflowStatusBadge,
    workflowTitle,
    workflowTypeLabel,
} from './workflowLabel';
import {
    DEFAULT_WORKFLOW_SORT,
    hasWorkflowFilters,
    readWorkflowFilters,
    toWorkflowApiFilters,
    type WorkflowFilters,
    type WorkflowSort,
    type WorkflowStatusFilter,
    workflowSorts,
    writeWorkflowFilters,
} from './workflowFilters';
import {ScrollablePage} from '@/components/layout/ScrollablePage';

const ALL = '_all';

/** The workflows of the instance (config/workflows of the API) */
const WORKFLOW_TYPES = [
    'asset-ingest',
    'attributes-update',
    'incoming-uploader-file',
] as const;

const REFRESH_INTERVAL = 5000;
/** Refreshing reloads every loaded page: beyond, the user refreshes */
const MAX_REFRESHED_PAGES = 3;

function sortLabel(sort: WorkflowSort, t: TFunction): string {
    switch (sort) {
        case 'started_asc':
            return t('workflow.all.sort.started_asc', 'First started');
        case 'ended_desc':
            return t('workflow.all.sort.ended_desc', 'Last ended');
        case 'ended_asc':
            return t('workflow.all.sort.ended_asc', 'First ended');
        default:
            return t('workflow.all.sort.started_desc', 'Last started');
    }
}

/**
 * Every workflow run of the instance (admins), filtered and sorted from the
 * URL (kept when coming back from a run). It refreshes itself while runs are
 * started, as long as few pages are loaded.
 */
export function WorkflowsScreen() {
    const {t, i18n} = useTranslation();
    const {hasRole} = useAuth();
    const isAdmin = hasRole(AppRole.DataboxAdmin) || hasRole(AppRole.Admin);
    const router = useRouter();
    const pathname = usePathname();
    const params = useSearchParams();
    const filters = useMemo(
        () => readWorkflowFilters(new URLSearchParams(params.toString())),
        [params]
    );
    const apiFilters = useMemo(() => toWorkflowApiFilters(filters), [filters]);

    const setFilters = useCallback(
        (patch: Partial<WorkflowFilters>) => {
            const query = writeWorkflowFilters({...filters, ...patch});
            router.replace(query ? `${pathname}?${query}` : pathname, {
                scroll: false,
            });
        },
        [filters, pathname, router]
    );

    const runs = useInfiniteQuery({
        queryKey: ['workflows', apiFilters],
        queryFn: ({pageParam}) => getWorkflows({...apiFilters, url: pageParam}),
        initialPageParam: undefined as string | undefined,
        getNextPageParam: last => last.next,
        enabled: isAdmin,
        // Paused while the browser tab is hidden (refetchIntervalInBackground)
        refetchInterval: query => {
            const pages = query.state.data?.pages ?? [];

            return pages.length <= MAX_REFRESHED_PAGES && isLive(filters, pages)
                ? REFRESH_INTERVAL
                : false;
        },
    });
    const pages = runs.data?.pages ?? [];
    const items = pages.flatMap(p => p.items);
    const refreshPaused =
        pages.length > MAX_REFRESHED_PAGES && isLive(filters, pages);

    // Where the user is, shown in the top bar with the way back to the assets
    usePageTrail(t('workflow.all.title', 'Workflows'), routes.workflows());

    const typeOptions = [
        {value: ALL, label: t('workflow.all.filter.all_types', 'All types')},
        ...[
            ...WORKFLOW_TYPES,
            ...(filters.type &&
            !(WORKFLOW_TYPES as readonly string[]).includes(filters.type)
                ? [filters.type]
                : []),
        ].map(type => ({value: type, label: workflowTypeLabel(type, t)})),
    ];
    const sortOptions = workflowSorts.map(sort => ({
        value: sort,
        label: sortLabel(sort, t),
    }));

    return (
        <RequireAuth>
            {!isAdmin ? (
                <EmptyState
                    className="h-full"
                    title={t(
                        'common.forbidden',
                        'You are not allowed to access this page'
                    )}
                />
            ) : (
                <ScrollablePage
                    data-testid="workflows-screen"
                    className="max-w-5xl"
                >
                    <div className="flex flex-wrap items-center gap-3">
                        <WorkflowIcon className="size-5 text-muted-foreground" />
                        <h1 className="flex-1 text-lg font-semibold">
                            {t('workflow.all.title', 'Workflows')}
                        </h1>
                        {hasWorkflowFilters(filters) ? (
                            <Button
                                variant="ghost"
                                size="sm"
                                data-testid="workflows-clear-filters"
                                onClick={() =>
                                    router.replace(pathname, {scroll: false})
                                }
                            >
                                <XIcon />{' '}
                                {t(
                                    'workflow.all.filter.clear',
                                    'Clear filters'
                                )}
                            </Button>
                        ) : null}
                        {refreshPaused ? (
                            <span
                                className="text-xs text-muted-foreground"
                                data-testid="workflows-refresh-paused"
                            >
                                {t(
                                    'workflow.all.refresh_paused',
                                    'Not refreshed automatically beyond {{count}} pages',
                                    {count: MAX_REFRESHED_PAGES}
                                )}
                            </span>
                        ) : null}
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => runs.refetch()}
                        >
                            <RefreshCwIcon /> {t('common.refresh', 'Refresh')}
                        </Button>
                    </div>
                    <Tabs
                        value={filters.status ?? 'all'}
                        onValueChange={value =>
                            setFilters({
                                status:
                                    value === 'all'
                                        ? undefined
                                        : (value as WorkflowStatusFilter),
                            })
                        }
                    >
                        <TabsList>
                            <TabsTrigger value="all">
                                {t('workflow.all.filter_all', 'All')}
                            </TabsTrigger>
                            <TabsTrigger value="started">
                                {t('workflow.status.started', 'Started')}
                            </TabsTrigger>
                            <TabsTrigger value="success">
                                {t('workflow.status.success', 'Success')}
                            </TabsTrigger>
                            <TabsTrigger value="failure">
                                {t('workflow.status.failure', 'Failure')}
                            </TabsTrigger>
                            <TabsTrigger value="cancelled">
                                {t('workflow.status.cancelled', 'Cancelled')}
                            </TabsTrigger>
                        </TabsList>
                    </Tabs>

                    <div
                        className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5"
                        data-testid="workflows-filters"
                    >
                        <div className="space-y-1">
                            <Label htmlFor="workflows-type">
                                {t('workflow.all.filter.type', 'Type')}
                            </Label>
                            <SimpleSelect
                                id="workflows-type"
                                value={filters.type ?? ALL}
                                onValueChange={v =>
                                    setFilters({
                                        type: v === ALL ? undefined : v,
                                    })
                                }
                                options={typeOptions}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="workflows-workspace">
                                {t(
                                    'workflow.all.filter.workspace',
                                    'Workspace'
                                )}
                            </Label>
                            <WorkspaceSelect
                                id="workflows-workspace"
                                value={filters.workspace}
                                onChange={workspace => setFilters({workspace})}
                                placeholder={t(
                                    'workflow.all.filter.all_workspaces',
                                    'All workspaces'
                                )}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="workflows-from">
                                {t('workflow.all.filter.from', 'Started from')}
                            </Label>
                            <Input
                                id="workflows-from"
                                type="date"
                                value={filters.from ?? ''}
                                onChange={e =>
                                    setFilters({
                                        from: e.target.value || undefined,
                                    })
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="workflows-to">
                                {t('workflow.all.filter.to', 'To')}
                            </Label>
                            <Input
                                id="workflows-to"
                                type="date"
                                value={filters.to ?? ''}
                                onChange={e =>
                                    setFilters({
                                        to: e.target.value || undefined,
                                    })
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="workflows-sort">
                                {t('workflow.all.filter.sort', 'Sort')}
                            </Label>
                            <SimpleSelect<WorkflowSort>
                                id="workflows-sort"
                                value={filters.sort ?? DEFAULT_WORKFLOW_SORT}
                                onValueChange={sort => setFilters({sort})}
                                options={sortOptions}
                            />
                        </div>
                    </div>
                    {filters.task ? (
                        <div className="flex items-center gap-2 text-sm">
                            <Badge
                                variant="secondary"
                                data-testid="workflows-task-filter"
                            >
                                <ListChecksIcon />
                                <Link
                                    href={routes.operationTaskDetails(
                                        filters.task
                                    )}
                                    className="hover:underline"
                                >
                                    {t(
                                        'workflow.all.filter.task',
                                        'Started by the task {{id}}',
                                        {id: filters.task.slice(0, 8)}
                                    )}
                                </Link>
                                <button
                                    type="button"
                                    className="ml-1"
                                    aria-label={t('common.remove', 'Remove')}
                                    onClick={() =>
                                        setFilters({task: undefined})
                                    }
                                >
                                    <XIcon />
                                </button>
                            </Badge>
                        </div>
                    ) : null}

                    <ul className="divide-y rounded-md border bg-card">
                        {runs.isLoading
                            ? [...Array(4)].map((_, i) => (
                                  <li key={i} className="p-3">
                                      <Skeleton className="h-10" />
                                  </li>
                              ))
                            : null}
                        {items.map(w => (
                            <WorkflowRow
                                key={w.id}
                                workflow={w}
                                language={i18n.language}
                            />
                        ))}
                        {runs.isSuccess && items.length === 0 ? (
                            <li>
                                <EmptyState
                                    title={t(
                                        'workflow.all.empty',
                                        'No workflow run'
                                    )}
                                />
                            </li>
                        ) : null}
                    </ul>
                    {runs.hasNextPage ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => runs.fetchNextPage()}
                            loading={runs.isFetchingNextPage}
                        >
                            {t('common.load_more', 'Load more')}
                        </Button>
                    ) : null}
                </ScrollablePage>
            )}
        </RequireAuth>
    );
}

/** Runs may change: the started ones are listed or may be */
function isLive(
    filters: WorkflowFilters,
    pages: {items: Workflow[]}[]
): boolean {
    return (
        filters.status === 'started' ||
        pages.some(p => p.items.some(w => w.status === WorkflowStatus.Started))
    );
}

function WorkflowRow({
    workflow: w,
    language,
}: {
    workflow: Workflow;
    language: string;
}) {
    const {t} = useTranslation();
    const workspace = useWorkspace(w.workspaceId ?? undefined);
    const duration = formatJobDuration(w.duration ?? undefined);
    const progress =
        w.status === WorkflowStatus.Started ? w.progress : undefined;

    return (
        <li
            data-testid="workflows-row"
            data-status={w.status}
            className="flex items-center gap-3 px-3 py-2 text-sm hover:bg-accent/40"
        >
            <WorkflowStatusDot status={w.status} />
            <div className="min-w-0 flex-1">
                <Link href={routes.workflow(w.id)} scroll={false}>
                    <span
                        className="block truncate font-medium hover:underline"
                        title={w.name}
                    >
                        {workflowTitle(w, t)}
                    </span>
                </Link>
                <span className="block truncate text-xs text-muted-foreground">
                    {w.startedAt
                        ? formatDateTime(w.startedAt, 'medium', language)
                        : null}
                    {duration ? ` · ${duration}` : null}
                    {w.eventName ? ` · ${w.eventName}` : null}
                </span>
                {progress ? <RowProgress progress={progress} /> : null}
            </div>
            {w.workspaceId ? (
                <span
                    data-testid="workflows-row-workspace"
                    className="hidden max-w-[20ch] min-w-0 items-center gap-1.5 truncate text-muted-foreground md:inline-flex"
                >
                    <FolderIcon className="size-3.5 shrink-0" />
                    <span className="truncate">{workspace?.name ?? '…'}</span>
                </span>
            ) : null}
            {w.assetId ? (
                <Link
                    href={routes.assetView(w.assetId)}
                    scroll={false}
                    className="hidden max-w-[30ch] min-w-0 items-center gap-1.5 truncate text-muted-foreground hover:text-foreground hover:underline sm:inline-flex"
                >
                    <ImageIcon className="size-3.5 shrink-0" />
                    <span className="truncate">
                        {w.assetName || t('nav.asset', 'Asset')}
                    </span>
                </Link>
            ) : null}
            {workflowStatusBadge(w.status, t)}
        </li>
    );
}

/** As the progress card of an asset (AssetWorkflowProgress) */
function RowProgress({
    progress,
}: {
    progress: NonNullable<Workflow['progress']>;
}) {
    const {t} = useTranslation();
    const jobsLabel = t('workflow.progress.jobs', '{{done}}/{{total}} jobs', {
        done: progress.done,
        total: progress.total,
    });
    const percent =
        progress.total > 0
            ? Math.round((progress.done / progress.total) * 100)
            : undefined;

    return (
        <div className="mt-1 space-y-1" data-testid="workflows-row-progress">
            <Progress
                value={percent}
                indeterminate={percent === undefined}
                getValueLabel={() => jobsLabel}
                aria-label={jobsLabel}
                className="max-w-xs"
            />
            <div className="flex gap-2 text-xs text-muted-foreground">
                <span className="shrink-0 tabular-nums">{jobsLabel}</span>
                {progress.running.length > 0 ? (
                    <span className="min-w-0 truncate">
                        {t('workflow.progress.running', 'Running: {{jobs}}', {
                            jobs: progress.running.join(', '),
                        })}
                    </span>
                ) : null}
            </div>
        </div>
    );
}
