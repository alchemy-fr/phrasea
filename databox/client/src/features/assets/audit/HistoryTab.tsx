import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import Link from 'next/link';
import {useMutation} from '@tanstack/react-query';
import {DownloadIcon, ExternalLinkIcon} from 'lucide-react';
import type {Asset} from '@/types/api';
import {exportAssetAuditLogs} from '@/lib/api/assetAudit';
import {AppRole, useAuth} from '@/lib/auth/AuthProvider';
import {routes} from '@/lib/routes';
import {AuditLogRow} from '@/features/audit-log/AuditLogRow';
import {
    AUDIT_LOG_ACTIONS,
    auditLogActionLabel,
} from '@/features/audit-log/auditLogLabels';
import {useImpersonators} from '@/features/audit-log/useImpersonators';
import {AsyncCombobox} from '@alchemy/ui/form/AsyncCombobox';
import {Button} from '@alchemy/ui/ui/button';
import {EmptyState} from '@alchemy/ui/ui/misc';
import {Label} from '@alchemy/ui/ui/input';
import {downloadUrl} from '@alchemy/ui/utils/misc';
import {toastError} from '@alchemy/ui/utils/errors';
import {AuditNote, AuditTabState} from './AuditTabState';
import {useAssetAudit, useAssetAuditLogs} from './useAssetAudit';

/** Logged on the other objects only, never on an asset nor on a share */
const OTHER_ACTIONS =
    /^(collection|basket|profile|automation|workspace|workflow)_/;
const ACTIONS = Object.keys(AUDIT_LOG_ACTIONS).filter(
    key => !OTHER_ACTIONS.test(key)
);

/** What happened to the asset and to its share links */
export function HistoryTab({asset}: {asset: Asset}) {
    const {t, i18n} = useTranslation();
    const {hasRole} = useAuth();
    const isAdmin = hasRole(AppRole.DataboxAdmin) || hasRole(AppRole.Admin);
    const [actions, setActions] = useState<string[]>([]);
    const [expanded, setExpanded] = useState<Record<string, boolean>>({});
    const logs = useAssetAuditLogs(asset.id, {actions});
    const retentionDays = useAssetAudit(asset.id).data?.retentionDays;
    const impersonators = useImpersonators(logs.data?.pages ?? []);
    const exportLogs = useMutation({
        mutationFn: () => exportAssetAuditLogs(asset.id, {actions}),
        onSuccess: ({blob, filename}) => {
            const url = URL.createObjectURL(blob);
            downloadUrl(url, filename);
            setTimeout(() => URL.revokeObjectURL(url), 60_000);
        },
        onError: (e: unknown) => toastError(e),
    });

    return (
        <div className="space-y-3 pb-2" data-testid="asset-audit-history">
            <div className="flex flex-wrap items-end gap-2">
                <div className="min-w-0 flex-1 basis-56 space-y-1">
                    <Label htmlFor="asset-audit-action">
                        {t('audit_log.filter.action', 'Action')}
                    </Label>
                    <AsyncCombobox
                        id="asset-audit-action"
                        multiple
                        queryKey={['asset-audit-actions', i18n.language]}
                        loadOptions={async query =>
                            ACTIONS.map(value => ({
                                value,
                                label: auditLogActionLabel(value, t),
                            })).filter(o =>
                                o.label
                                    .toLowerCase()
                                    .includes(query.toLowerCase())
                            )
                        }
                        resolveValues={async values =>
                            values.map(value => ({
                                value,
                                label: auditLogActionLabel(value, t),
                            }))
                        }
                        value={actions}
                        onChange={setActions}
                        placeholder={t(
                            'audit_log.filter.all_actions',
                            'All actions'
                        )}
                    />
                </div>
                <Button
                    variant="outline"
                    data-testid="asset-audit-export"
                    loading={exportLogs.isPending}
                    onClick={() => exportLogs.mutate()}
                >
                    <DownloadIcon />{' '}
                    {t('asset_audit.history.export', 'Export as CSV')}
                </Button>
                {isAdmin ? (
                    <Button variant="ghost" asChild>
                        <Link
                            href={`${routes.auditLog()}?objectId=${asset.id}`}
                        >
                            <ExternalLinkIcon />{' '}
                            {t(
                                'asset_audit.history.full_log',
                                'Open in the audit log'
                            )}
                        </Link>
                    </Button>
                ) : null}
            </div>
            <AuditTabState query={logs}>
                {({pages}) => {
                    const items = pages.flatMap(p => p.items);

                    return items.length ? (
                        <ul className="divide-y rounded-md border bg-card">
                            {items.map(log => (
                                <AuditLogRow
                                    key={log.id}
                                    log={log}
                                    language={i18n.language}
                                    impersonator={
                                        log.impersonatorId
                                            ? impersonators[log.impersonatorId]
                                            : undefined
                                    }
                                    expanded={!!expanded[log.id]}
                                    onToggle={() =>
                                        setExpanded(e => ({
                                            ...e,
                                            [log.id]: !e[log.id],
                                        }))
                                    }
                                />
                            ))}
                        </ul>
                    ) : actions.length ? (
                        <EmptyState
                            title={t('audit_log.empty', 'No entry matches')}
                            action={
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setActions([])}
                                >
                                    {t(
                                        'audit_log.filter.clear',
                                        'Clear filters'
                                    )}
                                </Button>
                            }
                        />
                    ) : (
                        <EmptyState
                            title={t(
                                'asset_audit.history.empty',
                                'Nothing is recorded for this asset'
                            )}
                        />
                    );
                }}
            </AuditTabState>
            <LoadMore query={logs} />
            <AuditNote>
                {t(
                    'asset_audit.history.note',
                    'The entries of the asset and of the share links you can manage. The baskets are not included.'
                )}{' '}
                <Retention days={retentionDays} />
            </AuditNote>
        </div>
    );
}

export function LoadMore({
    query,
}: {
    query: {
        hasNextPage: boolean;
        isFetchingNextPage: boolean;
        fetchNextPage: () => unknown;
    };
}) {
    const {t} = useTranslation();

    return query.hasNextPage ? (
        <Button
            variant="ghost"
            size="sm"
            loading={query.isFetchingNextPage}
            onClick={() => query.fetchNextPage()}
        >
            {t('common.load_more', 'Load more')}
        </Button>
    ) : null;
}

/** How long the entries are kept, nothing until it is known */
export function Retention({days}: {days: number | undefined}) {
    const {t} = useTranslation();

    if (days === undefined) {
        return null;
    }

    return days === 0
        ? t('asset_audit.history.unlimited', 'They are kept without limit.')
        : t('asset_audit.history.retention', {
              count: days,
              defaultValue_one: 'They are kept for {{count}} day.',
              defaultValue_other: 'They are kept for {{count}} days.',
          });
}
