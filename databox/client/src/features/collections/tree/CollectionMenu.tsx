'use client';

import {useTranslation} from 'react-i18next';
import {useRouter} from 'next/navigation';
import {
    type InfiniteData,
    type QueryClient,
    useQueryClient,
} from '@tanstack/react-query';
import {
    BellIcon,
    FileInputIcon,
    FolderPlusIcon,
    ImagePlusIcon,
    PencilIcon,
    PinIcon,
    RotateCcwIcon,
    Trash2Icon,
} from 'lucide-react';
import type {AQLQuery, Collection, Page} from '@/types/api';
import {DropdownMenuItem, DropdownMenuSeparator} from '@alchemy/ui/ui/menu';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {routes} from '@/lib/routes';
import {useAuth} from '@/lib/auth/AuthProvider';
import {BuiltInAttribute, quoteAQL} from '@/features/search/searchState';
import {UploadDialog} from '@/features/upload/UploadDialog';
import {ImportAssetsDialog} from '@/features/import/ImportAssetsDialog';
import {usePinAsSavedSearch} from '@/features/saved-searches/usePinAsSavedSearch';
import {CreateCollectionDialog} from '../CreateCollectionDialog';
import {
    DeleteCollectionDialog,
    PermanentlyDeleteCollectionDialog,
    RestoreCollectionDialog,
} from '../CollectionDialogs';

export const collectionSearchQueryKey = ['collections', 'search'] as const;

export function collectionCondition(id: string): string {
    return `${BuiltInAttribute.Collection} = ${quoteAQL(id)}`;
}

/**
 * The condition filtering on a collection, as `selectCollection` builds it: a
 * story collection is searched through its story asset.
 */
export function collectionFilter(collection: Collection): AQLQuery {
    return collection.storyAsset
        ? {
              id: BuiltInAttribute.Story,
              query: `${BuiltInAttribute.Story} IS ${quoteAQL(collection.storyAsset.id)}`,
          }
        : {
              id: BuiltInAttribute.Collection,
              query: collectionCondition(collection.id),
          };
}

/**
 * Applies a change to a collection in the cached collection search results
 * (`null` removes it), then marks them stale without refetching: the API
 * moves to the trash and deletes asynchronously, so an immediate refetch may
 * still return the previous state.
 */
export function patchCollectionSearchResults(
    queryClient: QueryClient,
    id: string,
    patch: Partial<Collection> | null
): void {
    queryClient.setQueriesData<InfiniteData<Page<Collection>>>(
        {queryKey: collectionSearchQueryKey},
        data =>
            data && {
                ...data,
                pages: data.pages.map(page => {
                    if (!page.items.some(c => c.id === id)) {
                        return page;
                    }
                    if (patch === null) {
                        return {
                            ...page,
                            total: page.total - 1,
                            items: page.items.filter(c => c.id !== id),
                        };
                    }

                    return {
                        ...page,
                        items: page.items.map(c =>
                            c.id === id ? {...c, ...patch} : c
                        ),
                    };
                }),
            }
    );
    void queryClient.invalidateQueries({
        queryKey: collectionSearchQueryKey,
        refetchType: 'none',
    });
}

type Props = {
    collection: Collection;
    /** Tree nodes carry `workspaceId`, search results `workspace.id` */
    workspaceId: string;
    Item: typeof DropdownMenuItem;
    Sep: typeof DropdownMenuSeparator;
    /** Called once the collection is deleted (trash or permanently) or restored */
    onChanged?: () => void;
};

/**
 * The items of the menu of a collection (context menu and ⋮), shared by the
 * tree and the collection search results.
 */
export function CollectionMenuItems({
    collection,
    workspaceId,
    Item,
    Sep,
    onChanged,
}: Props) {
    const {t} = useTranslation();
    const router = useRouter();
    const queryClient = useQueryClient();
    const {openModal} = useModals();
    const {isAuthenticated} = useAuth();
    const pin = usePinAsSavedSearch();

    const changed = (patch: Partial<Collection> | null) => () => {
        patchCollectionSearchResults(queryClient, collection.id, patch);
        onChanged?.();
    };

    return (
        <>
            {isAuthenticated ? (
                <>
                    <Item
                        data-testid="pin-collection"
                        onSelect={() =>
                            pin(
                                collection.displayName ?? collection.name,
                                collectionFilter(collection)
                            )
                        }
                    >
                        <PinIcon /> {t('collections.menu.pin', 'Pin')}
                    </Item>
                    <Sep />
                </>
            ) : null}
            <Item
                onSelect={() =>
                    router.push(
                        routes.collectionManage(collection.id, 'notifications')
                    )
                }
            >
                <BellIcon />{' '}
                {t('collections.menu.notifications', 'Notifications')}
            </Item>
            {collection.capabilities.createAsset ? (
                <Item
                    onSelect={() =>
                        openModal(
                            UploadDialog,
                            {workspaceId, collectionId: collection.id},
                            {key: 'upload', keepOnNavigate: true}
                        )
                    }
                >
                    <ImagePlusIcon />{' '}
                    {t('collections.menu.add_asset', 'Add asset')}
                </Item>
            ) : null}
            {collection.capabilities.createAsset ? (
                <Item
                    data-testid="import-assets-collection"
                    onSelect={() =>
                        openModal(
                            ImportAssetsDialog,
                            {workspaceId, collectionId: collection.id},
                            {key: 'import-assets'}
                        )
                    }
                >
                    <FileInputIcon />{' '}
                    {t('collections.menu.import_assets', 'Import assets…')}
                </Item>
            ) : null}
            {collection.capabilities.createCollection ? (
                <Item
                    onSelect={() =>
                        openModal(CreateCollectionDialog, {
                            workspaceId,
                            parent: collection,
                        })
                    }
                >
                    <FolderPlusIcon />{' '}
                    {t(
                        'collections.menu.add_sub_collection',
                        'Create sub-collection'
                    )}
                </Item>
            ) : null}
            {collection.capabilities.edit ? (
                <Item
                    onSelect={() =>
                        router.push(
                            routes.collectionManage(collection.id, 'edit')
                        )
                    }
                >
                    <PencilIcon /> {t('common.edit', 'Edit')}
                </Item>
            ) : null}
            {collection.capabilities.delete ? (
                <>
                    <Sep />
                    {collection.deleted ? (
                        <>
                            <Item
                                data-testid="collection-restore"
                                onSelect={() =>
                                    openModal(RestoreCollectionDialog, {
                                        collection,
                                        onRestored: changed({deleted: false}),
                                    })
                                }
                            >
                                <RotateCcwIcon />{' '}
                                {t('common.restore', 'Restore')}
                            </Item>
                            <Item
                                variant="destructive"
                                data-testid="collection-delete-permanently"
                                onSelect={() =>
                                    openModal(
                                        PermanentlyDeleteCollectionDialog,
                                        {collection, onDeleted: changed(null)}
                                    )
                                }
                            >
                                <Trash2Icon />{' '}
                                {t(
                                    'asset.actions.delete_permanently',
                                    'Delete permanently'
                                )}
                            </Item>
                        </>
                    ) : (
                        <Item
                            variant="destructive"
                            onSelect={() =>
                                openModal(DeleteCollectionDialog, {
                                    collection,
                                    onDeleted: changed({deleted: true}),
                                })
                            }
                        >
                            <Trash2Icon /> {t('common.delete', 'Delete')}
                        </Item>
                    )}
                </>
            ) : null}
        </>
    );
}
