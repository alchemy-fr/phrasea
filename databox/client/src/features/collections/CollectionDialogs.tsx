'use client';

import {useTranslation} from 'react-i18next';
import {toast} from 'sonner';
import type {Collection} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {ConfirmDialog} from '@alchemy/ui/ui/confirm';
import {deleteCollections, restoreCollections} from '@/lib/api/collections';
import {useCollectionStore} from './collectionStore';
import {CollectionEvent, EventCategory, track} from '@/lib/analytics/events';

export function DeleteCollectionDialog({
    collection,
    onDeleted,
    ...modal
}: ModalProps & {collection: Collection; onDeleted?: () => void}) {
    const {t} = useTranslation();
    const patch = useCollectionStore(s => s.patchCollections);

    return (
        <ConfirmDialog
            {...modal}
            destructive
            title={t(
                'collections.delete.title',
                'Delete collection "{{name}}"?',
                {name: collection.displayName ?? collection.name}
            )}
            description={t(
                'collections.delete.description',
                'The collection and its assets will be moved to the trash.'
            )}
            textToType={collection.displayName ?? collection.name}
            confirmLabel={t('common.delete', 'Delete')}
            onConfirm={async () => {
                await deleteCollections([collection.id]);
                track(EventCategory.Collection, CollectionEvent.Delete);
                patch([collection.id], {deleted: true});
                toast.success(
                    t('collections.deleted', 'Collection moved to trash')
                );
                onDeleted?.();
            }}
        />
    );
}

export function RestoreCollectionDialog({
    collection,
    onRestored,
    ...modal
}: ModalProps & {collection: Collection; onRestored?: () => void}) {
    const {t} = useTranslation();
    const patch = useCollectionStore(s => s.patchCollections);

    return (
        <ConfirmDialog
            {...modal}
            title={t(
                'collections.restore.title',
                'Restore collection "{{name}}"?',
                {name: collection.displayName ?? collection.name}
            )}
            confirmLabel={t('common.restore', 'Restore')}
            onConfirm={async () => {
                await restoreCollections([collection.id]);
                track(EventCategory.Collection, CollectionEvent.Restore);
                patch([collection.id], {deleted: false});
                toast.success(t('collections.restored', 'Collection restored'));
                onRestored?.();
            }}
        />
    );
}

export function PermanentlyDeleteCollectionDialog({
    collection,
    onDeleted,
    ...modal
}: ModalProps & {collection: Collection; onDeleted?: () => void}) {
    const {t} = useTranslation();
    const remove = useCollectionStore(s => s.removeCollection);

    return (
        <ConfirmDialog
            {...modal}
            destructive
            title={t(
                'collections.delete_permanently.title',
                'Permanently delete collection "{{name}}"?',
                {name: collection.displayName ?? collection.name}
            )}
            description={t(
                'collections.delete_permanently.description',
                'The collection, its sub-collections and the assets it holds will be permanently deleted. This cannot be undone.'
            )}
            textToType={collection.displayName ?? collection.name}
            confirmLabel={t(
                'asset.actions.delete_permanently',
                'Delete permanently'
            )}
            onConfirm={async () => {
                await deleteCollections([collection.id], {hardDelete: true});
                track(EventCategory.Collection, CollectionEvent.Delete, {
                    name: 'permanent',
                });
                remove(collection.id);
                toast.success(
                    t(
                        'collections.deleted_permanently',
                        'Collection permanently deleted'
                    )
                );
                onDeleted?.();
            }}
        />
    );
}
