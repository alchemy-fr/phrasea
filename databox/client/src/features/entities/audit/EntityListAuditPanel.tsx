'use client';

import {useMemo, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useMutation, useQuery, useQueryClient} from '@tanstack/react-query';
import type {TFunction} from 'i18next';
import {
    ArrowDownIcon,
    ArrowUpIcon,
    ClipboardCheckIcon,
    MergeIcon,
} from 'lucide-react';
import type {
    EntityListAudit,
    EntityListAuditAlert,
    EntityListAuditDuplicateReason,
    EntityListAuditTerm,
} from '@/types/api';
import {auditEntityList, getEntityListAudit} from '@/lib/api/metadata';
import {formatDateTime} from '@/lib/utils/format';
import {Button} from '@alchemy/ui/ui/button';
import {Alert, Badge, EmptyState, Progress} from '@alchemy/ui/ui/misc';
import {InlineLoader} from '@alchemy/ui/ui/loader';
import {Input} from '@alchemy/ui/ui/input';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {getErrorMessage} from '@alchemy/ui/utils/errors';
import {MergeEntitiesDialog} from '@/features/workspaces/manage/entities/dialogs';
import {
    AUDIT_ALERTS,
    type AuditSort,
    type AuditSortField,
    DEFAULT_AUDIT_SORT,
    selectAuditTerms,
} from './auditTerms';

const PAGE_SIZE = 50;
const ALL_ALERTS = '__all';

export function auditQueryKey(listId: string) {
    return ['entity-list-audit', listId];
}

function alertLabel(t: TFunction, alert: EntityListAuditAlert): string {
    switch (alert) {
        case 'unused':
            return t('entity_list.audit.alert.unused', 'Unused');
        case 'few_examples':
            return t('entity_list.audit.alert.few_examples', 'Few examples');
        case 'low_diversity':
            return t('entity_list.audit.alert.low_diversity', 'Low diversity');
        case 'heterogeneous':
            return t('entity_list.audit.alert.heterogeneous', 'Heterogeneous');
        case 'often_declined':
            return t(
                'entity_list.audit.alert.often_declined',
                'Often declined'
            );
        case 'duplicate':
            return t('entity_list.audit.alert.duplicate', 'Probable duplicate');
    }
}

function reasonLabel(
    t: TFunction,
    reason: EntityListAuditDuplicateReason
): string {
    switch (reason) {
        case 'same_form':
            return t('entity_list.audit.reason.same_form', 'Same spelling');
        case 'one_letter':
            return t('entity_list.audit.reason.one_letter', 'One letter apart');
        case 'synonym':
            return t(
                'entity_list.audit.reason.synonym',
                'Synonym or translation of another value'
            );
    }
}

function percent(value: number | null): string {
    return value === null ? '' : `${Math.round(value * 100)}%`;
}

/**
 * Audit of the approved values of a list for whoever manages them: runs it in
 * the background, then shows its report (a score and alerts per value, the
 * probable duplicates, to merge from here). The report is the user's own,
 * computed with their rights.
 */
export function EntityListAuditPanel({listId}: {listId: string}) {
    const {t, i18n} = useTranslation();
    const queryClient = useQueryClient();
    const [progress, setProgress] = useState<number | null>(null);

    const report = useQuery({
        queryKey: auditQueryKey(listId),
        queryFn: () => getEntityListAudit(listId),
    });

    const run = useMutation({
        mutationFn: () => {
            setProgress(null);

            return auditEntityList(listId, {
                onProgress: (done, total) => setProgress(done / total),
            });
        },
        onSettled: () =>
            queryClient.invalidateQueries({queryKey: auditQueryKey(listId)}),
    });

    return (
        <div className="flex min-h-0 flex-col gap-3" data-testid="entity-audit">
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    size="sm"
                    onClick={() => run.mutate()}
                    disabled={run.isPending}
                    data-testid="entity-audit-run"
                >
                    <ClipboardCheckIcon />{' '}
                    {report.data
                        ? t('entity_list.audit.rerun', 'Audit again')
                        : t('entity_list.audit.run', 'Audit')}
                </Button>
                {report.data ? (
                    <span className="text-xs text-muted-foreground">
                        {t(
                            'entity_list.audit.generated_at',
                            'Report of {{date}}',
                            {
                                date: formatDateTime(
                                    report.data.generatedAt,
                                    'medium',
                                    i18n.language
                                ),
                            }
                        )}
                    </span>
                ) : null}
            </div>

            {run.isPending ? (
                <div className="space-y-1" data-testid="entity-audit-progress">
                    <Progress
                        value={progress === null ? undefined : progress * 100}
                        indeterminate={progress === null}
                    />
                    <p className="text-xs text-muted-foreground">
                        {progress === null
                            ? t(
                                  'entity_list.audit.running',
                                  'Audit in progress…'
                              )
                            : t(
                                  'entity_list.audit.progress',
                                  'Audit in progress… {{percent}}%',
                                  {percent: Math.floor(progress * 100)}
                              )}
                    </p>
                </div>
            ) : null}

            {run.isError ? (
                <Alert
                    variant="destructive"
                    title={t('entity_list.audit.failed', 'The audit failed')}
                    data-testid="entity-audit-error"
                >
                    {getErrorMessage(run.error)}
                </Alert>
            ) : null}

            {report.isPending ? (
                <InlineLoader />
            ) : report.isError ? (
                <Alert variant="destructive">
                    {getErrorMessage(report.error)}
                </Alert>
            ) : report.data ? (
                <AuditReport
                    report={report.data}
                    onMerged={() =>
                        queryClient.invalidateQueries({
                            queryKey: auditQueryKey(listId),
                        })
                    }
                />
            ) : run.isPending ? null : (
                <EmptyState
                    testId="entity-audit-empty"
                    icon={<ClipboardCheckIcon />}
                    title={t(
                        'entity_list.audit.empty',
                        'No audit of this list yet'
                    )}
                    description={t(
                        'entity_list.audit.empty_help',
                        'The audit scores each approved value from its examples, the diversity of their images and the acceptance of its AI suggestions, and finds the probable duplicates.'
                    )}
                />
            )}
        </div>
    );
}

function AuditReport({
    report,
    onMerged,
}: {
    report: EntityListAudit;
    onMerged: () => void;
}) {
    const {t, i18n} = useTranslation();
    const [alert, setAlert] = useState<EntityListAuditAlert | null>(null);
    const [query, setQuery] = useState('');
    const [sort, setSort] = useState<AuditSort>(DEFAULT_AUDIT_SORT);
    const [page, setPage] = useState(0);

    const terms = useMemo(
        () =>
            selectAuditTerms(report.terms, {alert, query, sort}, i18n.language),
        [report.terms, alert, query, sort, i18n.language]
    );
    const pageCount = Math.max(1, Math.ceil(terms.length / PAGE_SIZE));
    const currentPage = Math.min(page, pageCount - 1);
    const pageTerms = terms.slice(
        currentPage * PAGE_SIZE,
        (currentPage + 1) * PAGE_SIZE
    );

    const filterOn = (a: EntityListAuditAlert | null) => {
        setAlert(a);
        setPage(0);
    };
    const sortOn = (field: AuditSortField) => {
        setSort(s =>
            s.field === field
                ? {field, desc: !s.desc}
                : {field, desc: field !== 'value' && field !== 'score'}
        );
        setPage(0);
    };

    const {thresholds: th} = report;

    return (
        <div className="flex min-h-0 flex-col gap-3">
            <p className="text-xs text-muted-foreground">
                {t(
                    'entity_list.audit.scope',
                    'Counted on the assets and attributes you can read, even as an administrator (attributes of the list read: {{definitions}}). This report is only visible to you.',
                    {definitions: report.definitionCount}
                )}
            </p>

            <div
                className="flex flex-wrap gap-2"
                data-testid="entity-audit-summary"
            >
                {AUDIT_ALERTS.map(a => (
                    <button
                        key={a}
                        type="button"
                        onClick={() => filterOn(alert === a ? null : a)}
                        aria-pressed={alert === a}
                        data-testid={`entity-audit-summary-${a}`}
                    >
                        <Badge
                            variant={
                                alert === a
                                    ? 'default'
                                    : report.summary[a]
                                      ? 'warning'
                                      : 'muted'
                            }
                        >
                            {alertLabel(t, a)} · {report.summary[a] ?? 0}
                        </Badge>
                    </button>
                ))}
            </div>

            <details className="text-xs text-muted-foreground">
                <summary className="cursor-pointer">
                    {t(
                        'entity_list.audit.formula',
                        'How is the score computed?'
                    )}
                </summary>
                <p className="mt-1">
                    {t(
                        'entity_list.audit.formula_help',
                        'Score = 100 × ({{we}} × examples + {{wd}} × diversity + {{wa}} × acceptance). Examples: validated values (written or accepted by a person), full from {{target}}. Diversity: mean similarity of the images of {{sample}} of them, from {{min}} examples ({{noDiv}} or more: none, {{fullDiv}} or less: full). Acceptance: AI values accepted out of the decided ones, from {{decisions}} decisions. A measure missing hands its weight over to the others.',
                        {
                            we: th.weightExamples,
                            wd: th.weightDiversity,
                            wa: th.weightAcceptance,
                            target: th.examplesTarget,
                            sample: th.sampleSize,
                            min: th.minExamples,
                            noDiv: th.similarityNoDiversity,
                            fullDiv: th.similarityFullDiversity,
                            decisions: th.minDecisions,
                        }
                    )}
                </p>
                <p className="mt-1">
                    {t(
                        'entity_list.audit.alerts_help',
                        'Alerts: unused (no value), few examples (fewer than {{min}}), low diversity (similarity above {{noDiv}}), heterogeneous (below {{hetero}}), often declined (acceptance below {{low}}%), probable duplicate.',
                        {
                            min: th.minExamples,
                            noDiv: th.similarityNoDiversity,
                            hetero: th.similarityHeterogeneous,
                            low: Math.round(th.acceptanceLow * 100),
                        }
                    )}
                </p>
            </details>

            {!report.diversityMeasured ? (
                <p
                    className="text-xs text-muted-foreground"
                    data-testid="entity-audit-no-diversity"
                >
                    {t(
                        'entity_list.audit.no_diversity',
                        'Diversity not measured: no image similarity integration, or too few examples with images.'
                    )}
                </p>
            ) : null}

            <div className="flex flex-wrap items-center gap-2">
                <Input
                    className="h-8 max-w-xs"
                    value={query}
                    onChange={e => {
                        setQuery(e.target.value);
                        setPage(0);
                    }}
                    placeholder={t('entity_list.audit.search', 'Search…')}
                    aria-label={t(
                        'entity_list.audit.search_label',
                        'Search a value'
                    )}
                    data-testid="entity-audit-search"
                />
                <SimpleSelect
                    aria-label={t('entity_list.audit.alert_filter', 'Alerts')}
                    size="sm"
                    value={alert ?? ALL_ALERTS}
                    onValueChange={v =>
                        filterOn(
                            v === ALL_ALERTS
                                ? null
                                : (v as EntityListAuditAlert)
                        )
                    }
                    options={[
                        {
                            value: ALL_ALERTS,
                            label: t(
                                'entity_list.audit.all_alerts',
                                'All values'
                            ),
                        },
                        ...AUDIT_ALERTS.map(a => ({
                            value: a,
                            label: alertLabel(t, a),
                        })),
                    ]}
                />
                <span className="text-xs text-muted-foreground">
                    {t('entity_list.audit.count', '{{count}} values', {
                        count: terms.length,
                    })}
                </span>
            </div>

            <div className="min-h-0 overflow-auto rounded-md border">
                <table
                    className="w-full text-sm"
                    data-testid="entity-audit-table"
                >
                    <thead className="sticky top-0 bg-muted text-xs text-muted-foreground">
                        <tr>
                            {(
                                [
                                    [
                                        'value',
                                        t(
                                            'entity_list.audit.col.value',
                                            'Value'
                                        ),
                                    ],
                                    [
                                        'score',
                                        t(
                                            'entity_list.audit.col.score',
                                            'Score'
                                        ),
                                    ],
                                    [
                                        'examples',
                                        t(
                                            'entity_list.audit.col.examples',
                                            'Examples'
                                        ),
                                    ],
                                    [
                                        'diversity',
                                        t(
                                            'entity_list.audit.col.diversity',
                                            'Diversity'
                                        ),
                                    ],
                                    [
                                        'acceptance',
                                        t(
                                            'entity_list.audit.col.acceptance',
                                            'Acceptance'
                                        ),
                                    ],
                                    [
                                        'declined',
                                        t(
                                            'entity_list.audit.col.declined',
                                            'Declined'
                                        ),
                                    ],
                                ] as [AuditSortField, string][]
                            ).map(([field, label]) => (
                                <th
                                    key={field}
                                    className="px-2 py-1 text-left font-medium"
                                    aria-sort={
                                        sort.field === field
                                            ? sort.desc
                                                ? 'descending'
                                                : 'ascending'
                                            : 'none'
                                    }
                                >
                                    <button
                                        type="button"
                                        className="inline-flex items-center gap-1"
                                        onClick={() => sortOn(field)}
                                        data-testid={`entity-audit-sort-${field}`}
                                    >
                                        {label}
                                        {sort.field === field ? (
                                            sort.desc ? (
                                                <ArrowDownIcon className="size-3" />
                                            ) : (
                                                <ArrowUpIcon className="size-3" />
                                            )
                                        ) : null}
                                    </button>
                                </th>
                            ))}
                            <th className="px-2 py-1 text-left font-medium">
                                {t('entity_list.audit.col.alerts', 'Alerts')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {pageTerms.map(term => (
                            <AuditRow key={term.id} term={term} />
                        ))}
                    </tbody>
                </table>
                {terms.length === 0 ? (
                    <p className="p-3 text-center text-sm text-muted-foreground">
                        {t('entity_list.audit.no_match', 'No value matches')}
                    </p>
                ) : null}
            </div>

            {pageCount > 1 ? (
                <div className="flex items-center justify-end gap-2 text-xs">
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={currentPage === 0}
                        onClick={() => setPage(currentPage - 1)}
                    >
                        {t('entity_list.audit.previous', 'Previous')}
                    </Button>
                    <span>
                        {t(
                            'entity_list.audit.page',
                            'Page {{page}} of {{total}}',
                            {
                                page: currentPage + 1,
                                total: pageCount,
                            }
                        )}
                    </span>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={currentPage >= pageCount - 1}
                        onClick={() => setPage(currentPage + 1)}
                        data-testid="entity-audit-next"
                    >
                        {t('entity_list.audit.next', 'Next')}
                    </Button>
                </div>
            ) : null}

            <DuplicateGroups report={report} onMerged={onMerged} />
        </div>
    );
}

function AuditRow({term}: {term: EntityListAuditTerm}) {
    const {t} = useTranslation();
    const notMeasured = (
        <span className="text-muted-foreground">
            {t('entity_list.audit.not_measured', 'not measured')}
        </span>
    );

    return (
        <tr className="border-t" data-testid="entity-audit-row">
            <td className="px-2 py-1">
                <span className={term.removed ? 'line-through' : undefined}>
                    {term.value}
                </span>
                {term.path.length > 0 ? (
                    <span className="ml-1 text-xs text-muted-foreground">
                        {term.path.join(' / ')}
                    </span>
                ) : null}
                {term.removed ? (
                    <Badge variant="muted" className="ml-1">
                        {t(
                            'entity_list.audit.removed',
                            'Removed since the report'
                        )}
                    </Badge>
                ) : null}
            </td>
            <td className="px-2 py-1 font-medium tabular-nums">{term.score}</td>
            <td className="px-2 py-1 tabular-nums">{term.examples}</td>
            <td className="px-2 py-1 tabular-nums">
                {term.diversity === null
                    ? notMeasured
                    : percent(term.diversity)}
            </td>
            <td className="px-2 py-1 tabular-nums">
                {term.acceptance === null
                    ? notMeasured
                    : percent(term.acceptance)}
            </td>
            <td className="px-2 py-1 tabular-nums">{term.declined}</td>
            <td className="px-2 py-1">
                <span className="flex flex-wrap gap-1">
                    {term.alerts.map(a => (
                        <Badge key={a} variant="warning">
                            {alertLabel(t, a)}
                        </Badge>
                    ))}
                </span>
            </td>
        </tr>
    );
}

function DuplicateGroups({
    report,
    onMerged,
}: {
    report: EntityListAudit;
    onMerged: () => void;
}) {
    const {t} = useTranslation();
    const {openModal} = useModals();
    const byId = useMemo(
        () => new Map(report.terms.map(term => [term.id, term])),
        [report.terms]
    );

    if (report.duplicates.length === 0) {
        return null;
    }

    return (
        <section className="space-y-2" data-testid="entity-audit-duplicates">
            <h3 className="text-sm font-medium">
                {t('entity_list.audit.duplicates', 'Probable duplicates')}
            </h3>
            <ul className="space-y-1">
                {report.duplicates.map(group => {
                    const members = group.ids
                        .map(id => byId.get(id))
                        .filter((m): m is EntityListAuditTerm => !!m);
                    const mergeable = members.filter(m => !m.removed);

                    return (
                        <li
                            key={group.ids.join(',')}
                            className="flex flex-wrap items-center gap-2 rounded-md border px-2 py-1 text-sm"
                            data-testid="entity-audit-duplicate"
                        >
                            {members.map(m => (
                                <span
                                    key={m.id}
                                    className={
                                        m.removed
                                            ? 'text-muted-foreground line-through'
                                            : undefined
                                    }
                                >
                                    {m.value}
                                </span>
                            ))}
                            <span className="text-xs text-muted-foreground">
                                {group.reasons
                                    .map(r => reasonLabel(t, r))
                                    .join(', ')}
                            </span>
                            <Button
                                size="sm"
                                variant="outline"
                                className="ml-auto"
                                disabled={mergeable.length < 2}
                                onClick={() =>
                                    openModal(MergeEntitiesDialog, {
                                        entities: mergeable.map(m => ({
                                            id: m.id,
                                            value: m.value,
                                        })),
                                        onMerged,
                                    })
                                }
                                data-testid="entity-audit-merge"
                            >
                                <MergeIcon /> {t('entity.merge', 'Merge')}
                            </Button>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
