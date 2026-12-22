'use client';

import {useTranslation} from 'react-i18next';
import Link from 'next/link';
import {ChevronDownIcon, ChevronRightIcon} from 'lucide-react';
import {type AuditLog, AuditLogActorType, type User} from '@/types/api';
import {Badge} from '@alchemy/ui/ui/misc';
import {formatDateTime} from '@/lib/utils/format';
import {getUserDisplayName} from '@/lib/users';
import {AuditLogDetails} from './AuditLogDetails';
import {
    auditLogActionLabel,
    auditLogObjectHref,
    auditLogObjectTypeLabel,
} from './auditLogLabels';

/** An entry of the audit log, with its details once expanded */
export function AuditLogRow({
    log,
    language,
    impersonator,
    expanded,
    onToggle,
    onCorrelation,
}: {
    log: AuditLog;
    language: string;
    impersonator?: User;
    expanded: boolean;
    onToggle: () => void;
    /** Shows the entries of the same action: the correlation is left out without it */
    onCorrelation?: (correlationId: string) => void;
}) {
    const {t} = useTranslation();
    const href =
        log.action !== 'object_deleted'
            ? auditLogObjectHref(log.objectType, log.objectId)
            : undefined;
    const objectLabel = log.objectLabel || log.objectId;

    return (
        <li data-testid="audit-log-row" className="text-sm">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 hover:bg-accent/40">
                <button
                    type="button"
                    data-testid="audit-log-toggle"
                    className="text-muted-foreground hover:text-foreground"
                    aria-expanded={expanded}
                    aria-label={t('audit_log.details.toggle', 'Details')}
                    onClick={onToggle}
                >
                    {expanded ? (
                        <ChevronDownIcon className="size-4" />
                    ) : (
                        <ChevronRightIcon className="size-4" />
                    )}
                </button>
                <span className="w-40 shrink-0 text-xs text-muted-foreground">
                    {formatDateTime(log.date, 'medium', language)}
                </span>
                <span className="flex min-w-0 items-center gap-1.5">
                    {log.actorType === AuditLogActorType.User ? (
                        <span className="truncate font-medium">
                            {log.user?.username ?? log.user?.id}
                        </span>
                    ) : log.actorType === AuditLogActorType.OAuthClient ? (
                        <>
                            <Badge variant="outline">
                                {t(
                                    'audit_log.actor_type.oauth_client',
                                    'OAuth client'
                                )}
                            </Badge>
                            <span className="truncate font-mono text-xs">
                                {log.clientId}
                            </span>
                        </>
                    ) : log.actorType === AuditLogActorType.Anonymous ? (
                        <Badge variant="outline">
                            {t('audit_log.actor_type.anonymous', 'Anonymous')}
                        </Badge>
                    ) : (
                        <Badge variant="muted">
                            {t('audit_log.actor_type.system', 'System')}
                        </Badge>
                    )}
                    {log.impersonatorId ? (
                        <span className="truncate text-xs text-muted-foreground">
                            {t('audit_log.via', 'via {{name}}', {
                                name: impersonator
                                    ? getUserDisplayName(impersonator)
                                    : log.impersonatorId,
                            })}
                        </span>
                    ) : null}
                </span>
                <span data-testid="audit-log-action" className="font-medium">
                    {auditLogActionLabel(log.action, t)}
                </span>
                <span className="flex min-w-0 flex-1 items-center gap-1.5">
                    {log.objectType ? (
                        <Badge variant="secondary">
                            {auditLogObjectTypeLabel(log.objectType, t)}
                        </Badge>
                    ) : null}
                    {objectLabel ? (
                        href ? (
                            <Link
                                href={href}
                                scroll={false}
                                className="truncate hover:underline"
                            >
                                {objectLabel}
                            </Link>
                        ) : (
                            <span className="truncate">{objectLabel}</span>
                        )
                    ) : null}
                </span>
                {log.correlationId && onCorrelation ? (
                    <button
                        type="button"
                        data-testid="audit-log-correlation"
                        className="font-mono text-xs text-muted-foreground hover:text-foreground hover:underline"
                        title={t(
                            'audit_log.correlation_hint',
                            'Show the entries of the same action'
                        )}
                        onClick={() => onCorrelation(log.correlationId!)}
                    >
                        #{log.correlationId.slice(0, 8)}
                    </button>
                ) : null}
            </div>
            {expanded ? <AuditLogDetails log={log} /> : null}
        </li>
    );
}
