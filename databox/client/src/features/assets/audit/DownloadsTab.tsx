import {useMemo} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery} from '@tanstack/react-query';
import {type Asset, type AuditLog, AuditLogActorType} from '@/types/api';
import {fetchAllPages} from '@/lib/api/hydra';
import {getRenditionDefinitions} from '@/lib/api/misc';
import {getUserDisplayName} from '@/lib/users';
import {formatDateTime} from '@/lib/utils/format';
import {useImpersonators} from '@/features/audit-log/useImpersonators';
import {EmptyState} from '@alchemy/ui/ui/misc';
import {AuditNote, AuditTabState} from './AuditTabState';
import {LoadMore, Retention} from './HistoryTab';
import {useAssetAudit, useAssetAuditLogs} from './useAssetAudit';

const FILTERS = {actions: ['asset_downloaded']};

/** Who downloaded which renditions of the asset */
export function DownloadsTab({asset}: {asset: Asset}) {
    const {t, i18n} = useTranslation();
    const logs = useAssetAuditLogs(asset.id, FILTERS);
    const audit = useAssetAudit(asset.id).data;
    const retentionDays = audit?.retentionDays;
    const shareNames = useMemo(
        () =>
            Object.fromEntries((audit?.shares ?? []).map(s => [s.id, s.name])),
        [audit?.shares]
    );
    const impersonators = useImpersonators(logs.data?.pages ?? []);
    const workspaceId = asset.workspace.id;
    // The entries hold the rendition definitions by id
    const definitions = useQuery({
        queryKey: ['rendition-definitions', workspaceId, 'all'],
        queryFn: () =>
            fetchAllPages(getRenditionDefinitions({workspaceId}), url =>
                getRenditionDefinitions({url})
            ),
        staleTime: 300_000,
    });
    const names = useMemo(
        () =>
            Object.fromEntries(
                (definitions.data ?? []).map(d => [
                    d.id,
                    d.displayName || d.name,
                ])
            ),
        [definitions.data]
    );

    return (
        <div className="space-y-3 pb-2" data-testid="asset-audit-downloads">
            <AuditTabState query={logs}>
                {({pages}) => {
                    const items = pages.flatMap(p => p.items);

                    return items.length ? (
                        <ul className="divide-y rounded-md border bg-card">
                            {items.map(log => {
                                const data = getDownloadData(log);
                                const files = [
                                    ...data.renditions.map(
                                        id =>
                                            names[id] ??
                                            (definitions.isLoading
                                                ? '…'
                                                : t(
                                                      'asset_audit.downloads.unknown_rendition',
                                                      'Unknown rendition'
                                                  ))
                                    ),
                                    ...data.renditionNames,
                                    ...(data.fileVersion !== undefined
                                        ? [
                                              t(
                                                  'asset_audit.downloads.file_version',
                                                  'Version "{{name}}"',
                                                  {name: data.fileVersion}
                                              ),
                                          ]
                                        : []),
                                ];
                                const shareName = data.shareId
                                    ? shareNames[data.shareId]
                                    : undefined;

                                return (
                                    <li
                                        key={log.id}
                                        data-testid="asset-audit-download"
                                        className="flex flex-wrap gap-x-3 gap-y-1 px-3 py-2 text-sm"
                                    >
                                        <span className="w-40 shrink-0 text-muted-foreground">
                                            {formatDateTime(
                                                log.date,
                                                'medium',
                                                i18n.language
                                            )}
                                        </span>
                                        <span className="font-medium break-all">
                                            {actorLabel(log) ||
                                                (log.actorType ===
                                                AuditLogActorType.Anonymous
                                                    ? t(
                                                          'audit_log.actor_type.anonymous',
                                                          'Anonymous'
                                                      )
                                                    : t(
                                                          'audit_log.actor_type.system',
                                                          'System'
                                                      ))}
                                            {log.impersonatorId ? (
                                                <span className="ml-1.5 text-xs font-normal text-muted-foreground">
                                                    {t(
                                                        'audit_log.via',
                                                        'via {{name}}',
                                                        {
                                                            name: impersonators[
                                                                log
                                                                    .impersonatorId
                                                            ]
                                                                ? getUserDisplayName(
                                                                      impersonators[
                                                                          log
                                                                              .impersonatorId
                                                                      ]
                                                                  )
                                                                : log.impersonatorId,
                                                        }
                                                    )}
                                                </span>
                                            ) : null}
                                        </span>
                                        <span className="min-w-0 flex-1 basis-40 break-words text-muted-foreground">
                                            {files.join(', ')}
                                            {data.shareId ? (
                                                <span className="ml-1.5 text-xs">
                                                    {shareName
                                                        ? t(
                                                              'asset_audit.downloads.via_share',
                                                              'via share link "{{name}}"',
                                                              {name: shareName}
                                                          )
                                                        : t(
                                                              'asset_audit.downloads.via_unknown_share',
                                                              'via a share link'
                                                          )}
                                                </span>
                                            ) : null}
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                    ) : (
                        <EmptyState
                            title={t(
                                'asset_audit.downloads.empty',
                                'No download is recorded for this asset'
                            )}
                        />
                    );
                }}
            </AuditTabState>
            <LoadMore query={logs} />
            <AuditNote>
                <Retention days={retentionDays} />
            </AuditNote>
        </div>
    );
}

function actorLabel(log: AuditLog): string | null | undefined {
    return log.actorType === AuditLogActorType.OAuthClient
        ? log.clientId
        : (log.user?.username ?? log.user?.id);
}

type DownloadData = {
    /** Ids of rendition definitions */
    renditions: string[];
    /** Renditions without a definition, by name */
    renditionNames: string[];
    /** Name of the downloaded version of the source file */
    fileVersion?: string;
    shareId?: string;
};

function getDownloadData(log: AuditLog): DownloadData {
    const data = Array.isArray(log.data) ? {} : log.data;
    const strings = (value: unknown): string[] =>
        Array.isArray(value)
            ? value.filter((v): v is string => typeof v === 'string')
            : [];
    const version = data.fileVersion as {name?: unknown} | null | undefined;

    return {
        renditions: strings(data.renditions),
        renditionNames: strings(data.renditionNames),
        fileVersion:
            version && typeof version === 'object'
                ? typeof version.name === 'string'
                    ? version.name
                    : ''
                : undefined,
        shareId: typeof data.shareId === 'string' ? data.shareId : undefined,
    };
}
