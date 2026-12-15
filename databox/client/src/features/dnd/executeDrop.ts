import type {QueryClient} from '@tanstack/react-query';
import {toast} from 'sonner';
import {EntityName} from '@/types/api';
import {iri} from '@/lib/utils/iri';
import {toastError} from '@alchemy/ui/utils/errors';
import {addAssetsToCollection, copyAssets, moveAssets} from '@/lib/api/assets';
import {addToBasket} from '@/lib/api/misc';
import {moveCollection} from '@/lib/api/collections';
import {useBasketStore} from '@/features/baskets/basketStore';
import {invalidateBasket} from '@/features/baskets/basketQueries';
import {
    type CollectionNode,
    useCollectionStore,
} from '@/features/collections/collectionStore';
import {
    type AssetOp,
    type DragPayload,
    type DropOp,
    type DropTarget,
    targetName,
} from './types';
import {EventCategory, track} from '@/lib/analytics/events';

type Translate = (
    key: string,
    defaultValue: string,
    options?: Record<string, unknown>
) => string;

export type DropDeps = {
    t: Translate;
    queryClient: QueryClient;
    /** Reloads the search results, when a list is displayed */
    reloadResults?: () => Promise<void> | void;
    /**
     * Asks the user before a duplication into another workspace or the move
     * of a collection
     */
    confirm: (options: {
        title: string;
        description?: string;
        confirmLabel?: string;
    }) => Promise<boolean>;
};

/**
 * Performs a drop: the API call, the local stores and the toast.
 * Resolves to `false` when nothing was done (cancelled or failed).
 */
export async function executeDrop(
    payload: DragPayload,
    target: DropTarget,
    op: DropOp,
    deps: DropDeps
): Promise<boolean> {
    try {
        let done: boolean;
        if (payload.type === 'collection') {
            done = await dropCollection(payload.collection, target, deps);
        } else if (op === 'move-collection') {
            return false;
        } else {
            done = await dropAssets(payload, target, op, deps);
        }
        if (done) {
            track(EventCategory.DnD, `${payload.type}_to_${target.type}`, {
                name: op,
                value:
                    payload.type === 'collection'
                        ? 1
                        : new Set(payload.assets.map(a => a.id)).size,
            });
        }

        return done;
    } catch (e) {
        toastError(e);

        return false;
    }
}

/**
 * A collection is easily dragged by mistake in the tree: its move is
 * confirmed, the sub-collections and assets going with it.
 */
async function dropCollection(
    collection: CollectionNode,
    target: DropTarget,
    {t, confirm}: DropDeps
): Promise<boolean> {
    const id = collection.id;
    let parentId: string | undefined;
    if (target.type === 'collection') {
        parentId = target.collection.id;
    } else if (target.type !== 'workspace') {
        return false;
    }
    const name =
        collection.displayName ??
        collection.name ??
        t('dnd.untitled', 'untitled');
    const targetLabel = targetName(target) || t('dnd.untitled', 'untitled');
    if (
        !(await confirm({
            title:
                target.type === 'collection'
                    ? t(
                          'collection.move.confirm_title',
                          'Move "{{name}}" into "{{target}}"?',
                          {name, target: targetLabel}
                      )
                    : t(
                          'collection.move.confirm_root_title',
                          'Move "{{name}}" to the root of "{{target}}"?',
                          {name, target: targetLabel}
                      ),
            description: t(
                'collection.move.confirm_description',
                'Its sub-collections and assets move with it.'
            ),
            confirmLabel: t('collection.move.confirm', 'Move'),
        }))
    ) {
        return false;
    }
    await moveCollection(id, parentId);
    useCollectionStore.getState().moveCollection(id, parentId);
    toast.success(t('collection.move.done', 'Collection moved'));

    return true;
}

async function dropAssets(
    payload: Extract<DragPayload, {type: 'assets'}>,
    target: DropTarget,
    op: AssetOp,
    deps: DropDeps
): Promise<boolean> {
    const {t, queryClient, reloadResults} = deps;
    // The same asset twice when both of its basket items are dragged
    const ids = [...new Set(payload.assets.map(a => a.id))];
    const count = ids.length;
    const name = targetName(target) || t('dnd.untitled', 'untitled');

    switch (target.type) {
        case 'basket': {
            const basket = await addToBasket(target.basket.id, ids);
            useBasketStore.getState().upsert(basket);
            invalidateBasket(queryClient, basket.id);
            toast.success(
                t('basket.added', '{{count}} items added to basket', {
                    count,
                })
            );

            return true;
        }
        case 'workspace': {
            const destination = iri(EntityName.Workspace, target.workspace.id);
            if (op === 'move') {
                await moveAssets(ids, destination);
                toast.success(
                    t(
                        'asset.move.started',
                        'Moving {{count}} assets to {{name}}…',
                        {
                            count,
                            name,
                        }
                    )
                );
                await reloadResults?.();

                return true;
            }
            if (!(await confirmDuplication(payload, target, deps))) {
                return false;
            }
            await copyAssets(ids, destination, false, {
                withAttributes: true,
            });
            toast.success(
                t(
                    'asset.copy.started',
                    'Copying {{count}} assets to {{name}}…',
                    {
                        count,
                        name,
                    }
                )
            );

            return true;
        }
        case 'collection':
        case 'story': {
            const collectionId =
                target.type === 'collection'
                    ? target.collection.id
                    : target.story.storyCollection?.id;
            if (!collectionId) {
                return false;
            }
            const destination = iri(EntityName.Collection, collectionId);

            if (op === 'add') {
                // A story is addressed by its asset: the API resolves its collection
                await addAssetsToCollection(
                    ids,
                    target.type === 'story'
                        ? iri(EntityName.Asset, target.story.id)
                        : destination
                );
                toast.success(
                    target.type === 'story'
                        ? t(
                              'story.assets_added',
                              '{{count}} assets added to story {{name}}',
                              {count, name}
                          )
                        : t(
                              'collection.assets_added',
                              '{{count}} assets added to {{name}}',
                              {count, name}
                          )
                );
            } else if (op === 'move') {
                await moveAssets(ids, destination);
                toast.success(
                    t(
                        'asset.move.started',
                        'Moving {{count}} assets to {{name}}…',
                        {
                            count,
                            name,
                        }
                    )
                );
            } else {
                if (!(await confirmDuplication(payload, target, deps))) {
                    return false;
                }
                await copyAssets(ids, destination, false, {
                    withAttributes: true,
                });
                toast.success(
                    t(
                        'asset.copy.started',
                        'Copying {{count}} assets to {{name}}…',
                        {
                            count,
                            name,
                        }
                    )
                );
            }
            if (target.type === 'story') {
                void queryClient.invalidateQueries({
                    queryKey: ['story-assets', target.story.id],
                });
                // Refetched on the next hover (see `StoryThumb`): the index
                // does not list the new items yet.
                void queryClient.invalidateQueries({
                    queryKey: ['story-thumbnails', target.story.id],
                    refetchType: 'none',
                });
            }
            await reloadResults?.();

            return true;
        }
        default:
            return false;
    }
}

/**
 * Duplicating into another workspace creates new files: it is confirmed,
 * since any drop there turns into a duplication.
 */
async function confirmDuplication(
    payload: Extract<DragPayload, {type: 'assets'}>,
    target: DropTarget,
    {t, confirm}: DropDeps
): Promise<boolean> {
    const workspaceId =
        target.type === 'workspace'
            ? target.workspace.id
            : target.type === 'collection'
              ? (target.collection.workspaceId ??
                target.collection.workspace?.id)
              : undefined;
    const crossWorkspace = payload.assets.some(
        a => a.workspace?.id !== workspaceId
    );
    if (!crossWorkspace) {
        return true;
    }

    return confirm({
        title: t(
            'asset.copy.confirm_workspace',
            'Duplicate {{count}} assets into "{{name}}"?',
            {
                count: payload.assets.length,
                name: targetName(target) || t('dnd.untitled', 'untitled'),
            }
        ),
        description: t(
            'asset.copy.cross_workspace',
            'Assets cannot be moved or linked across workspaces: they will be duplicated.'
        ),
    });
}
