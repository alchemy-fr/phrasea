'use client';

import {useCallback} from 'react';
import {useTranslation} from 'react-i18next';
import {toast} from 'sonner';
import type {AssetDataTemplate} from '@/types/api';
import {getAssetDataTemplate, getAssetDataTemplates} from '@/lib/api/metadata';
import {AsyncCombobox} from '@alchemy/ui/form/AsyncCombobox';

/**
 * Picks a value template among those offered for the workspace (and the
 * collection) and fetches it in full to be applied.
 */
export function AssetDataTemplateCombobox({
    workspaceId,
    collectionId,
    onApply,
    onSelect,
    onError,
    placeholder,
    className,
}: {
    workspaceId: string;
    collectionId?: string;
    onApply: (template: AssetDataTemplate) => void;
    /** Called on selection, before fetching: `false` cancels the application */
    onSelect?: (id: string, label: string | undefined) => boolean | void;
    /** Called when the selected template cannot be fetched */
    onError?: (id: string) => void;
    placeholder?: string;
    className?: string;
}) {
    const {t} = useTranslation();

    // Fetched at each selection: a template picked again must be applied again
    const apply = async (id: string) => {
        try {
            onApply(await getAssetDataTemplate(id));
        } catch (e: any) {
            onError?.(id);
            toast.error(e?.message);
        }
    };

    const load = useCallback(
        async (query: string, signal: AbortSignal, cursor?: string) => {
            const page = await getAssetDataTemplates(
                {
                    workspace: workspaceId,
                    collection: collectionId,
                    query: query || undefined,
                    url: cursor,
                },
                signal
            );

            return {
                options: page.items.map(tpl => ({
                    value: tpl.id,
                    label: tpl.name,
                    item: tpl,
                })),
                next: page.next,
            };
        },
        [workspaceId, collectionId]
    );

    return (
        <AsyncCombobox<AssetDataTemplate>
            queryKey={['asset-data-templates', workspaceId, collectionId]}
            loadPage={load}
            value={undefined}
            onChange={(id, opt) => {
                if (id && onSelect?.(id, opt?.label) !== false) {
                    apply(id);
                }
            }}
            placeholder={
                placeholder ?? t('upload.apply_template', 'Apply a template…')
            }
            className={className}
        />
    );
}
