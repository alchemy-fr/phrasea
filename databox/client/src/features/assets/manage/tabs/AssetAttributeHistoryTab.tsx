'use client';

import {useMemo} from 'react';
import {useTranslation} from 'react-i18next';
import {useInfiniteQuery} from '@tanstack/react-query';
import {Undo2Icon} from 'lucide-react';
import type {AssetTabProps} from '../types';
import {type AttributeVersion, AuditLogActorType} from '@/types/api';
import {getAttributeVersions} from '@/lib/api/attributeVersions';
import {Button} from '@alchemy/ui/ui/button';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {formatDateTime} from '@/lib/utils/format';
import {AttributeVersionValues} from '@/features/attributes/versions/AttributeVersionValues';
import {RestoreAttributesDialog} from '@/features/attributes/versions/RestoreAttributesDialog';

/** Consecutive versions of a single write (same operation) */
type VersionGroup = {key: string; versions: AttributeVersion[]};

export function groupVersions(versions: AttributeVersion[]): VersionGroup[] {
    const groups: VersionGroup[] = [];
    for (const version of versions) {
        const last = groups[groups.length - 1];
        if (
            last &&
            version.operationId &&
            last.versions[0].operationId === version.operationId
        ) {
            last.versions.push(version);
        } else {
            groups.push({key: version.id, versions: [version]});
        }
    }

    return groups;
}

function useActorLabel() {
    const {t} = useTranslation();

    return (version: AttributeVersion): string => {
        if (version.userName || version.userId) {
            return (version.userName ?? version.userId)!;
        }
        if (version.clientId) {
            return version.clientId;
        }
        switch (version.actorType) {
            case AuditLogActorType.System:
                return t('asset.attribute_history.actor.system', 'System');
            case AuditLogActorType.Anonymous:
                return t(
                    'asset.attribute_history.actor.anonymous',
                    'Anonymous'
                );
            default:
                return '';
        }
    };
}

/**
 * The changes of the attribute values of the asset, the last one first, to
 * the editors of its attributes: each change, or every change of a write, can
 * be undone.
 */
export function AssetAttributeHistoryTab({asset}: AssetTabProps) {
    const {t, i18n} = useTranslation();
    const {openModal} = useModals();
    const actorLabel = useActorLabel();
    const versions = useInfiniteQuery({
        queryKey: ['attribute-versions', asset.id],
        queryFn: ({pageParam}) => getAttributeVersions(asset.id, pageParam),
        initialPageParam: undefined as string | undefined,
        getNextPageParam: last => last.next,
    });
    const groups = useMemo(
        () => groupVersions(versions.data?.pages.flatMap(p => p.items) ?? []),
        [versions.data]
    );

    if (versions.isLoading) {
        return <Skeleton className="h-24" />;
    }
    if (groups.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t(
                    'asset.attribute_history.empty',
                    'No change of the attributes recorded yet'
                )}
            </p>
        );
    }

    const undo = (versionIds: string[], title: string) =>
        openModal(RestoreAttributesDialog, {versionIds, title});

    return (
        <div className="space-y-3" data-testid="attribute-history">
            {groups.map(({key, versions: items}) => {
                const first = items[0];
                const restorable = items.filter(v => v.restorable);

                return (
                    <div
                        key={key}
                        className="space-y-2 rounded-md border p-3"
                        data-testid="attribute-history-group"
                    >
                        <div className="flex items-center gap-2">
                            <div className="min-w-0 flex-1 text-xs text-muted-foreground">
                                {formatDateTime(
                                    first.createdAt,
                                    'medium',
                                    i18n.language
                                )}
                                {actorLabel(first)
                                    ? ` · ${actorLabel(first)}`
                                    : null}
                            </div>
                            {items.length > 1 && restorable.length > 0 ? (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        undo(
                                            restorable.map(v => v.id),
                                            t(
                                                'asset.attribute_history.undo_all_title',
                                                'Undo these changes'
                                            )
                                        )
                                    }
                                >
                                    <Undo2Icon />
                                    {t(
                                        'asset.attribute_history.undo_all',
                                        'Undo all'
                                    )}
                                </Button>
                            ) : null}
                        </div>
                        {items.map(v => (
                            <div
                                key={v.id}
                                className="space-y-1"
                                data-testid="attribute-history-version"
                            >
                                <div className="flex items-center gap-2">
                                    <div className="min-w-0 flex-1 truncate text-sm font-medium">
                                        {[v.definitionName, v.locale]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </div>
                                    {v.restorable ? (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            data-testid="attribute-history-undo"
                                            onClick={() =>
                                                undo(
                                                    [v.id],
                                                    t(
                                                        'asset.attribute_history.undo_title',
                                                        'Undo the change of "{{name}}"',
                                                        {
                                                            name:
                                                                v.definitionName ??
                                                                '',
                                                        }
                                                    )
                                                )
                                            }
                                        >
                                            <Undo2Icon />
                                            {t(
                                                'asset.attribute_history.undo',
                                                'Undo'
                                            )}
                                        </Button>
                                    ) : null}
                                </div>
                                <AttributeVersionValues version={v} />
                            </div>
                        ))}
                    </div>
                );
            })}
            {versions.hasNextPage ? (
                <Button
                    variant="outline"
                    size="sm"
                    className="w-full"
                    disabled={versions.isFetchingNextPage}
                    onClick={() => void versions.fetchNextPage()}
                >
                    {t('common.load_more', 'Load more')}
                </Button>
            ) : null}
        </div>
    );
}
