'use client';

import {ReactNode, useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {
    InfiniteData,
    useInfiniteQuery,
    useQueryClient,
} from '@tanstack/react-query';
import {
    ArrowLeftToLineIcon,
    ArrowRightToLineIcon,
    ImageIcon,
    LayersIcon,
    MoreHorizontalIcon,
    UnlinkIcon,
} from 'lucide-react';
import {
    closestCenter,
    DndContext,
    DragEndEvent,
    PointerSensor,
    useSensor,
    useSensors,
} from '@dnd-kit/core';
import {
    arrayMove,
    horizontalListSortingStrategy,
    SortableContext,
} from '@dnd-kit/sortable';
import {toast} from 'sonner';
import type {Asset} from '@/types/api';
import {EntityName} from '@/types/api';
import {
    removeAssetFromCollection,
    searchAssets,
    SearchAssetsResult,
    setAssetPosition,
    setStoryCover,
} from '@/lib/api/assets';
import {useAssetStore, useLiveAsset} from '@/features/assets/assetStore';
import {AssetThumb} from '@/features/assets/list/AssetThumb';
import {AssetMenuItems} from '@/features/assets/list/AssetContextMenu';
import {PreviewProvider} from '@/features/assets/list/preview/PreviewProvider';
import {useShiftHoverPreview} from '@/features/assets/list/preview/useShiftHoverPreview';
import {useDisplayPreferences} from '@/features/preferences/store';
import {Button} from '@alchemy/ui/ui/button';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuTrigger,
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@alchemy/ui/ui/menu';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {
    overlayRow,
    SortableOverlay,
    sortableMeasuring,
    SortableRow,
    useSortableRow,
} from '@alchemy/ui/ui/sortable';
import {iri} from '@/lib/utils/iri';
import {toastError} from '@alchemy/ui/utils/errors';
import {cn} from '@alchemy/ui/utils/cn';
import {EventCategory, StoryEvent, track} from '@/lib/analytics/events';
import {getKnownFile, getSourceFile} from '@/features/assets/assetFiles';

/**
 * Assets contained in a story, in their stored order. Shared by the carousel
 * and the viewer (which falls back to the first item when the story itself
 * has no rendition): same query key, one request.
 */
export function useStoryAssets(storyId?: string) {
    const query = useInfiniteQuery({
        queryKey: storyAssetsKey(storyId),
        queryFn: ({pageParam}) =>
            searchAssets({
                url: pageParam,
                story: storyId!,
                order: {'@position': 'asc'},
                limit: 30,
            }),
        initialPageParam: undefined as string | undefined,
        getNextPageParam: last => last.next,
        enabled: !!storyId,
    });
    const pages = query.data?.pages;
    const items = useMemo(() => pages?.flatMap(p => p.items) ?? [], [pages]);

    return {...query, items, total: pages?.[0]?.total ?? 0};
}

/**
 * Loads the next pages of a story until one holds this item: opened by a
 * link, an item beyond the first page would have no previous / next item nor
 * place in the carousel otherwise.
 */
export function useStoryPagesUntil(
    story: Pick<
        ReturnType<typeof useStoryAssets>,
        'items' | 'hasNextPage' | 'isFetchingNextPage' | 'fetchNextPage'
    >,
    itemId: string | undefined
): void {
    const {items, hasNextPage, isFetchingNextPage, fetchNextPage} = story;
    const found = !!itemId && items.some(a => a.id === itemId);
    useEffect(() => {
        if (itemId && !found && hasNextPage && !isFetchingNextPage) {
            void fetchNextPage();
        }
    }, [itemId, found, hasNextPage, isFetchingNextPage, fetchNextPage]);
}

function storyAssetsKey(storyId?: string) {
    return ['story-assets', storyId];
}

export type StoryPages = InfiniteData<SearchAssetsResult, string | undefined>;

/**
 * Rewrites the loaded items of a story, the pages keeping their size: the
 * index is re-read by the search asynchronously, refetching would bring the
 * previous order back.
 */
export function rewriteItems(
    data: StoryPages | undefined,
    rewrite: (items: Asset[]) => Asset[],
    removed: number
): StoryPages | undefined {
    if (!data) {
        return data;
    }
    const after = rewrite(data.pages.flatMap(p => p.items));
    let offset = 0;

    return {
        ...data,
        pages: data.pages.map((p, i) => {
            const size =
                i === data.pages.length - 1
                    ? after.length - offset
                    : p.items.length;
            const items = after.slice(offset, offset + size);
            offset += size;

            return {...p, items, total: p.total - removed};
        }),
    };
}

/**
 * Horizontal strip of the assets contained in a story.
 *
 * Selecting one switches the asset displayed by the viewer in place
 * (`onSelect`) instead of navigating: the story context — this strip and the
 * previous / next navigation inside the story — is kept.
 *
 * Who may edit the story reorders its items by dragging them, and moves or
 * removes them from their context menu.
 *
 * Hovering an item with Shift held down, or hovering its file type chip,
 * opens its preview as in the result grid; clicking the chip locks it.
 */
export function StoryCarousel(props: StoryCarouselProps) {
    // Its own preview: the one of the result list is covered by the viewer
    return (
        <PreviewProvider>
            <StoryStrip {...props} />
        </PreviewProvider>
    );
}

type StoryCarouselProps = {
    story: Asset;
    /** The asset currently displayed, the story itself or one of its items */
    currentAssetId: string;
    onSelect: (assetId: string) => void;
};

function StoryStrip({
    story: initialStory,
    currentAssetId,
    onSelect,
}: StoryCarouselProps) {
    const {t} = useTranslation();
    const queryClient = useQueryClient();
    // Live: marking an item as cover changes the story source
    const story = useLiveAsset(initialStory);
    const storyId = story.id;
    const query = useStoryAssets(storyId);
    const {items: loaded, total} = query;
    // The query cache notifies its observers asynchronously: a drop reorders
    // the strip in its own render, or the drop animation would measure the
    // item at its former place and fly back there
    const [dropped, setDropped] = useState<{of: Asset[]; items: Asset[]}>();
    const items = dropped?.of === loaded ? dropped.items : loaded;
    const storyCollectionId = story.storyCollection?.id;
    const editable = !!story.capabilities.edit && !!storyCollectionId;

    const sensors = useSensors(
        useSensor(PointerSensor, {activationConstraint: {distance: 6}})
    );
    // The click ending a drag must not select the dropped item
    const justDragged = useRef(false);

    const updateCache = (rewrite: (items: Asset[]) => Asset[], removed = 0) =>
        queryClient.setQueryData<StoryPages>(storyAssetsKey(storyId), data =>
            rewriteItems(data, rewrite, removed)
        );
    const restore = (e: unknown) => {
        toastError(e);
        void queryClient.invalidateQueries({
            queryKey: storyAssetsKey(storyId),
        });
    };

    const move = (assetId: string, position: number) => {
        const from = items.findIndex(a => a.id === assetId);
        if (from < 0 || from === position) {
            return;
        }
        updateCache(list =>
            position < list.length
                ? arrayMove(list, from, position)
                : // Beyond the loaded pages: shows up when they are
                  list.filter(a => a.id !== assetId)
        );
        setAssetPosition(assetId, iri(EntityName.Asset, storyId), position)
            .then(() => track(EventCategory.Story, StoryEvent.Reorder))
            .catch(restore);
    };

    const remove = (asset: Asset) => {
        updateCache(list => list.filter(a => a.id !== asset.id), 1);
        if (asset.id === currentAssetId) {
            onSelect(storyId);
        }
        removeAssetFromCollection(asset.id, storyCollectionId!)
            .then(() => {
                track(EventCategory.Story, StoryEvent.RemoveItem, {value: 1});
                void queryClient.invalidateQueries({
                    queryKey: ['story-thumbnails', storyId],
                    refetchType: 'none',
                });
                toast.success(
                    t('story.asset_removed', '{{name}} removed from story', {
                        name: asset.name ?? '',
                    })
                );
            })
            .catch(restore);
    };

    const markAsCover = (asset: Asset) => {
        setStoryCover(storyId, asset.id)
            .then(updated => {
                track(EventCategory.Story, StoryEvent.SetCover);
                useAssetStore.getState().update(updated);
                toast.success(
                    t('story.cover_set', '{{name}} is now the story cover', {
                        name: asset.name ?? '',
                    })
                );
            })
            .catch(toastError);
    };

    const onDragEnd = ({active, over}: DragEndEvent) => {
        justDragged.current = true;
        setTimeout(() => (justDragged.current = false));
        if (!over || active.id === over.id) {
            return;
        }
        const from = items.findIndex(a => a.id === active.id);
        const to = items.findIndex(a => a.id === over.id);
        setDropped({of: loaded, items: arrayMove(items, from, to)});
        move(String(active.id), to);
    };

    const selectItem = (id: string) => {
        if (!justDragged.current) {
            onSelect(id);
        }
    };

    return (
        <div
            data-testid="story-carousel"
            className="flex h-28 shrink-0 items-center gap-2 overflow-x-auto border-t bg-background px-3 py-2"
        >
            <span className="mr-1 text-xs font-medium text-muted-foreground">
                {t('asset.story.items', '{{count}} items', {count: total})}
            </span>
            <button
                type="button"
                data-testid="story-cover"
                aria-current={currentAssetId === storyId}
                className={cn(
                    'flex size-20 shrink-0 flex-col items-center justify-center gap-1 rounded-md border bg-muted/40 px-1 text-[10px] text-muted-foreground hover:ring-2 hover:ring-primary',
                    currentAssetId === storyId && 'ring-2 ring-primary'
                )}
                onClick={() => onSelect(storyId)}
                title={t('asset.story.cover', 'Story')}
            >
                <LayersIcon className="size-5" />
                {t('asset.story.cover', 'Story')}
            </button>
            {query.isLoading
                ? [...Array(6)].map((_, i) => (
                      <Skeleton key={i} className="size-20 shrink-0" />
                  ))
                : null}
            <DndContext
                measuring={sortableMeasuring}
                sensors={sensors}
                collisionDetection={closestCenter}
                onDragEnd={onDragEnd}
            >
                <SortableContext
                    items={items.map(a => a.id)}
                    strategy={horizontalListSortingStrategy}
                    disabled={!editable}
                >
                    {items.map((child, index) => {
                        const menuItems = (variant: 'context' | 'dropdown') => (
                            <StoryItemMenuItems
                                variant={variant}
                                child={child}
                                index={index}
                                total={total}
                                editable={editable}
                                storyCollectionId={storyCollectionId}
                                storySourceId={getSourceFile(story)?.id}
                                onMove={position => move(child.id, position)}
                                onMarkAsCover={() => markAsCover(child)}
                                onRemove={() => remove(child)}
                                onOpen={() => onSelect(child.id)}
                            />
                        );

                        return (
                            <ContextMenu key={child.id}>
                                <ContextMenuTrigger asChild>
                                    <div className="shrink-0">
                                        <SortableStoryItem
                                            asset={child}
                                            current={
                                                child.id === currentAssetId
                                            }
                                            onClick={() => selectItem(child.id)}
                                            menu={
                                                <StoryItemMenuButton>
                                                    {menuItems('dropdown')}
                                                </StoryItemMenuButton>
                                            }
                                        />
                                    </div>
                                </ContextMenuTrigger>
                                <ContextMenuContent className="w-56">
                                    {menuItems('context')}
                                </ContextMenuContent>
                            </ContextMenu>
                        );
                    })}
                </SortableContext>
                <SortableOverlay>
                    {id => {
                        const child = items.find(a => a.id === id);

                        return child ? (
                            <StoryItem
                                asset={child}
                                current={child.id === currentAssetId}
                                drag={overlayRow}
                                onClick={() => undefined}
                            />
                        ) : null;
                    }}
                </SortableOverlay>
            </DndContext>
            {query.hasNextPage ? (
                <Button
                    variant="outline"
                    size="sm"
                    className="shrink-0"
                    onClick={() => query.fetchNextPage()}
                    loading={query.isFetchingNextPage}
                >
                    +{total - items.length} {t('common.more', 'more')}
                </Button>
            ) : null}
        </div>
    );
}

/**
 * Actions on an item of the story, shared by its right-click menu and its
 * "…" dropdown: moving and removing it within the story for who may edit
 * it, then the actions on the asset itself.
 */
function StoryItemMenuItems({
    variant,
    child,
    index,
    total,
    editable,
    storyCollectionId,
    storySourceId,
    onMove,
    onMarkAsCover,
    onRemove,
    onOpen,
}: {
    variant: 'context' | 'dropdown';
    child: Asset;
    index: number;
    total: number;
    editable: boolean;
    storyCollectionId?: string;
    storySourceId?: string;
    onMove: (position: number) => void;
    onMarkAsCover: () => void;
    onRemove: () => void;
    onOpen: () => void;
}) {
    const {t} = useTranslation();
    const Item = variant === 'context' ? ContextMenuItem : DropdownMenuItem;
    const Sep =
        variant === 'context' ? ContextMenuSeparator : DropdownMenuSeparator;

    return (
        <>
            {editable ? (
                <>
                    <Item
                        data-testid="story-item-move-first"
                        disabled={index === 0}
                        onSelect={() => onMove(0)}
                    >
                        <ArrowLeftToLineIcon />
                        {t('story.item.move_first', 'Move to start')}
                    </Item>
                    <Item
                        data-testid="story-item-move-last"
                        disabled={index === total - 1}
                        onSelect={() => onMove(total - 1)}
                    >
                        <ArrowRightToLineIcon />
                        {t('story.item.move_last', 'Move to end')}
                    </Item>
                    <Item
                        data-testid="story-item-cover"
                        // Source files unknown (not readable): marking the
                        // current cover again leaves the story unchanged
                        disabled={
                            !getKnownFile(child) ||
                            (!!storySourceId &&
                                getSourceFile(child)?.id === storySourceId)
                        }
                        onSelect={onMarkAsCover}
                    >
                        <ImageIcon />
                        {t('story.item.mark_as_cover', 'Mark as cover')}
                    </Item>
                    <Item
                        data-testid="story-item-remove"
                        variant="destructive"
                        disabled={
                            child.referenceCollection?.id === storyCollectionId
                        }
                        onSelect={onRemove}
                    >
                        <UnlinkIcon />
                        {t('story.item.remove', 'Remove from story')}
                    </Item>
                    <Sep />
                </>
            ) : null}
            <AssetMenuItems
                assets={[child]}
                variant={variant}
                onOpen={onOpen}
            />
        </>
    );
}

/** The "…" button opening the actions of an item in a dropdown */
function StoryItemMenuButton({children}: {children: ReactNode}) {
    const {t} = useTranslation();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="secondary"
                    size="icon-xs"
                    className="bg-background/90 shadow-sm"
                    data-testid="story-item-menu"
                    aria-label={t('common.more', 'More')}
                >
                    <MoreHorizontalIcon />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-56">
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

type StoryItemProps = {
    asset: Asset;
    current: boolean;
    drag: SortableRow;
    onClick: () => void;
    /** Actions button shown over the item on hover, a sibling of its select button */
    menu?: ReactNode;
};

function SortableStoryItem(props: Omit<StoryItemProps, 'drag'>) {
    const {t} = useTranslation();
    const drag = useSortableRow(props.asset.id);
    const hover = useShiftHoverPreview(props.asset);
    const {displayPreview} = useDisplayPreferences();

    return (
        <StoryItem
            {...props}
            drag={drag}
            hover={hover}
            tooltip={
                <>
                    {props.asset.name}
                    {displayPreview ? (
                        <div className="opacity-70">
                            {t(
                                'story.item.preview_hint',
                                'Shift + hover: preview'
                            )}
                        </div>
                    ) : null}
                </>
            }
        />
    );
}

/**
 * An item of the strip, also rendered as the copy following the pointer,
 * which has neither the Shift + hover preview nor the tooltip.
 */
function StoryItem({
    asset,
    current,
    drag,
    onClick,
    menu,
    hover,
    tooltip,
}: StoryItemProps & {
    /** Shift + hover preview handlers, anchored on the whole item */
    hover?: ReturnType<typeof useShiftHoverPreview>;
    /** Always set or never for a given item: toggling it remounts the button */
    tooltip?: ReactNode;
}) {
    const button = (
        <button
            type="button"
            data-testid="story-item"
            aria-current={current}
            aria-label={asset.name}
            {...drag.handle}
            className={cn(
                'block size-full overflow-hidden rounded-md border bg-media-bg hover:ring-2 hover:ring-primary',
                current && 'ring-2 ring-primary'
            )}
            onClick={onClick}
        >
            <AssetThumb asset={asset} size={80} previewOnHover={!!hover} />
        </button>
    );

    return (
        <div
            ref={drag.nodeRef}
            style={drag.style}
            className={cn(
                'group/story-item relative size-20 rounded-md',
                drag.className
            )}
            {...hover}
        >
            {tooltip ? <Tooltip content={tooltip}>{button}</Tooltip> : button}
            {menu ? (
                <div className="absolute top-1 right-1 z-10 opacity-0 transition-opacity group-hover/story-item:opacity-100 has-[:focus-visible]:opacity-100 has-[[data-state=open]]:opacity-100">
                    {menu}
                </div>
            ) : null}
        </div>
    );
}
