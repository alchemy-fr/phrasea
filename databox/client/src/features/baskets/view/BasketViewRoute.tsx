'use client';

import {useMemo} from 'react';
import {useTranslation} from 'react-i18next';
import {useRouter} from 'next/navigation';
import {
    useInfiniteQuery,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query';
import {
    InfoIcon,
    PencilIcon,
    PlugIcon,
    ScissorsIcon,
    ShoppingBasketIcon,
    Trash2Icon,
    XIcon,
} from 'lucide-react';
import {toast} from 'sonner';
import type {Asset} from '@/types/api';
import {getBasket, getBasketAssets} from '@/lib/api/misc';
import {Button} from '@alchemy/ui/ui/button';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {FullPageLoader} from '@alchemy/ui/ui/loader';
import {EmptyState, Separator} from '@alchemy/ui/ui/misc';
import {AssetList} from '@/features/assets/list/AssetList';
import {SelectionProvider} from '@/features/assets/list/SelectionProvider';
import {useAssetOpener} from '@/features/assets/useAssetOpener';
import {useBasketStore} from '../basketStore';
import {invalidateBasket} from '../basketQueries';
import {BasketsPanel} from '../BasketsPanel';
import {routes} from '@/lib/routes';
import {useOptionalSearch} from '@/features/search/SearchProvider';
import {searchStateToParams} from '@/features/search/searchState';
import {useDisplayPreferences} from '@/features/preferences/store';
import {SelectionActions} from '@/features/assets/list/toolbar/SelectionActions';
import {DisplayOptionsMenu} from '@/features/assets/list/toolbar/DisplayOptionsMenu';
import {useOptionalSelection} from '@/features/assets/list/SelectionProvider';
import {useChannelEvent} from '@/lib/realtime/RealtimeProvider';
import {basketChannel} from '@/lib/realtime/channels';
import {belowTopBar} from '@/components/layout/chrome';
import {TakeoverScreen} from '@/components/layout/takeoverScreens';
import {usePageTrail} from '@/components/layout/layoutStore';
import {cn} from '@alchemy/ui/utils/cn';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {effectiveClip, isClipApplicable} from '@/features/clip/clip';
import {ClipBadge} from '@/features/clip/ClipBadge';
import {BasketClipDialog} from '../clip/BasketClipDialog';
import {getKnownFile} from '@/features/assets/assetFiles';

/**
 * Full screen basket view: basket list on the left, ordered assets grid.
 */
export function BasketViewRoute({basketId}: {basketId: string}) {
    const {t} = useTranslation();
    const router = useRouter();
    const search = useOptionalSearch();
    // Always back to the assets, with the search as it was: not to where the
    // basket view was opened from (an asset, a dialog, another basket…)
    const close = () => {
        const qs = search ? searchStateToParams(search).toString() : '';
        router.push(`${routes.assets()}${qs ? `?${qs}` : ''}`, {
            scroll: false,
        });
    };
    const queryClient = useQueryClient();
    const openAsset = useAssetOpener();
    const display = useDisplayPreferences();
    const removeItems = useBasketStore(s => s.removeItems);
    const upsert = useBasketStore(s => s.upsert);
    const {openModal} = useModals();

    const basket = useQuery({
        queryKey: ['basket', basketId],
        queryFn: async () => {
            const b = await getBasket(basketId);
            upsert(b);

            return b;
        },
    });
    const assets = useInfiniteQuery({
        queryKey: ['basket-assets', basketId],
        queryFn: ({pageParam}) => getBasketAssets(basketId, pageParam),
        initialPageParam: undefined as string | undefined,
        getNextPageParam: last => last.next,
    });
    useChannelEvent(basketChannel(basketId), 'basket:update', () =>
        invalidateBasket(queryClient, basketId)
    );

    // An asset can be in the basket several times: each item is its own
    // card, selected and removed on its own (see `assetKey`)
    const pages = useMemo(
        () =>
            (assets.data?.pages ?? []).map(p =>
                p.items.map(i => ({
                    ...i.asset,
                    basketItemId: i.id,
                    basketClip: i.clip ?? undefined,
                }))
            ),
        [assets.data]
    );
    const positions = useMemo(() => {
        const map = new Map<string, number>();
        let position = 1;
        assets.data?.pages.forEach(p =>
            p.items.forEach(i => map.set(i.id, position++))
        );

        return map;
    }, [assets.data]);

    const remove = async (list: Asset[]) => {
        const itemIds = list
            .map(a => a.basketItemId)
            .filter((id): id is string => !!id);
        try {
            await removeItems(basketId, itemIds);
            invalidateBasket(queryClient, basketId);
            toast.success(
                t('basket.removed', '{{count}} items removed from basket', {
                    count: itemIds.length,
                })
            );
        } catch (e: any) {
            toast.error(e?.message);
        }
    };

    const editClip = async (asset: Asset) => {
        const saved = await openModal(BasketClipDialog, {asset});
        if (saved) {
            invalidateBasket(queryClient, basketId);
        }
    };

    const total = assets.data?.pages[0]?.total ?? 0;

    // Where the user is, shown in the top bar. An asset opened from here
    // stacks over it, and comes back to this basket.
    usePageTrail(
        basket.data?.name || t('nav.basket', 'Basket'),
        routes.basketView(basketId)
    );

    return (
        <TakeoverScreen>
            <div
                data-testid="basket-view"
                className={cn(belowTopBar, 'z-50 flex flex-col bg-background')}
            >
                <header className="flex h-14 shrink-0 items-center gap-2 border-b px-3">
                    <ShoppingBasketIcon className="size-5 text-muted-foreground" />
                    <h1 className="min-w-0 flex-1 truncate text-base font-semibold">
                        {basket.data?.name ?? ''}
                    </h1>
                    <span className="text-sm text-muted-foreground">
                        {t('basket.view.count', '{{count}} items', {
                            count: total,
                        })}
                    </span>
                    {basket.data ? (
                        <>
                            <Tooltip content={t('asset.actions.info', 'Info')}>
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    onClick={() =>
                                        router.push(
                                            routes.basketManage(
                                                basketId,
                                                'info'
                                            )
                                        )
                                    }
                                    aria-label={t('asset.actions.info', 'Info')}
                                >
                                    <InfoIcon />
                                </Button>
                            </Tooltip>
                            {basket.data.capabilities.edit ? (
                                <Tooltip content={t('common.edit', 'Edit')}>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        onClick={() =>
                                            router.push(
                                                routes.basketManage(
                                                    basketId,
                                                    'edit'
                                                )
                                            )
                                        }
                                        aria-label={t('common.edit', 'Edit')}
                                    >
                                        <PencilIcon />
                                    </Button>
                                </Tooltip>
                            ) : null}
                            <Tooltip
                                content={t(
                                    'basket.integrations',
                                    'Integrations'
                                )}
                            >
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    onClick={() =>
                                        router.push(
                                            routes.basketManage(
                                                basketId,
                                                'integrations'
                                            )
                                        )
                                    }
                                    aria-label={t(
                                        'basket.integrations',
                                        'Integrations'
                                    )}
                                >
                                    <PlugIcon />
                                </Button>
                            </Tooltip>
                        </>
                    ) : null}
                    <Separator orientation="vertical" className="mx-0.5 h-5" />
                    <Button
                        variant="ghost"
                        size="icon"
                        onClick={close}
                        aria-label={t('common.close', 'Close')}
                    >
                        <XIcon />
                    </Button>
                </header>
                <div className="flex min-h-0 flex-1">
                    <aside
                        className="w-72 shrink-0 overflow-y-auto border-r bg-sidebar"
                        data-dnd-scroll
                    >
                        <BasketsPanel />
                    </aside>
                    <main className="flex min-w-0 flex-1 flex-col">
                        {basket.isLoading || assets.isLoading ? (
                            <FullPageLoader />
                        ) : basket.isError ? (
                            <EmptyState
                                title={t(
                                    'basket.not_found',
                                    'Basket not found'
                                )}
                            />
                        ) : (
                            <SelectionProvider>
                                <BasketToolbar
                                    pages={pages}
                                    onRemove={
                                        basket.data?.capabilities.edit
                                            ? remove
                                            : undefined
                                    }
                                />
                                {total === 0 ? (
                                    <EmptyState
                                        className="flex-1"
                                        icon={<ShoppingBasketIcon />}
                                        title={t(
                                            'basket.view.empty',
                                            'This basket is empty'
                                        )}
                                        description={t(
                                            'basket.view.empty_help',
                                            'Select assets in the search results and add them to the basket.'
                                        )}
                                    />
                                ) : (
                                    <AssetList
                                        pages={pages}
                                        basketId={basketId}
                                        loading={false}
                                        loadingMore={assets.isFetchingNextPage}
                                        hasMore={assets.hasNextPage}
                                        onLoadMore={() =>
                                            assets
                                                .fetchNextPage()
                                                .then(() => undefined)
                                        }
                                        layout={display.layout}
                                        thumbSize={display.thumbSize}
                                        onOpen={openAsset}
                                        itemOverlay={asset => (
                                            <span className="pointer-events-none absolute bottom-1.5 left-1.5 z-10 flex items-center gap-1">
                                                <span className="rounded bg-background/90 px-1.5 py-0.5 font-mono text-[11px] font-semibold shadow-sm">
                                                    #
                                                    {positions.get(
                                                        asset.basketItemId ?? ''
                                                    )}
                                                </span>
                                                <ClipBadge
                                                    clip={effectiveClip(asset)}
                                                    inherited={
                                                        !asset.basketClip
                                                    }
                                                />
                                            </span>
                                        )}
                                        itemActions={
                                            basket.data?.capabilities.edit
                                                ? asset => (
                                                      <>
                                                          {asset.basketItemId &&
                                                          isClipApplicable(
                                                              getKnownFile(
                                                                  asset
                                                              )?.type
                                                          ) ? (
                                                              <Tooltip
                                                                  content={t(
                                                                      'basket.clip.action',
                                                                      'Cut / crop'
                                                                  )}
                                                              >
                                                                  <Button
                                                                      variant="secondary"
                                                                      size="icon-xs"
                                                                      className="bg-background/90 shadow-sm"
                                                                      data-testid="basket-clip-action"
                                                                      onClick={() =>
                                                                          void editClip(
                                                                              asset
                                                                          )
                                                                      }
                                                                      aria-label={t(
                                                                          'basket.clip.action',
                                                                          'Cut / crop'
                                                                      )}
                                                                  >
                                                                      <ScissorsIcon />
                                                                  </Button>
                                                              </Tooltip>
                                                          ) : null}
                                                          <Tooltip
                                                              content={t(
                                                                  'basket.remove_item',
                                                                  'Remove from basket'
                                                              )}
                                                          >
                                                              <Button
                                                                  variant="secondary"
                                                                  size="icon-xs"
                                                                  className="bg-background/90 shadow-sm"
                                                                  onClick={() =>
                                                                      remove([
                                                                          asset,
                                                                      ])
                                                                  }
                                                                  aria-label={t(
                                                                      'basket.remove_item',
                                                                      'Remove from basket'
                                                                  )}
                                                              >
                                                                  <Trash2Icon />
                                                              </Button>
                                                          </Tooltip>
                                                      </>
                                                  )
                                                : undefined
                                        }
                                    />
                                )}
                            </SelectionProvider>
                        )}
                    </main>
                </div>
            </div>
        </TakeoverScreen>
    );
}

function BasketToolbar({
    pages,
    onRemove,
}: {
    pages: Asset[][];
    onRemove?: (assets: Asset[]) => Promise<void>;
}) {
    const {t} = useTranslation();
    const selection = useOptionalSelection();

    return (
        <div className="flex min-h-10 items-center gap-2 border-b px-3 py-1 max-sm:flex-wrap">
            <SelectionActions pages={pages} context={{basket: false}} />
            {onRemove && selection && selection.selection.length > 0 ? (
                <Button
                    variant="ghost"
                    size="sm"
                    className="text-destructive"
                    onClick={() =>
                        onRemove(selection.selection).then(() =>
                            selection.clear()
                        )
                    }
                >
                    <Trash2Icon />{' '}
                    {t('basket.remove_item', 'Remove from basket')}
                </Button>
            ) : null}
            {/* Same preferences as the results screen: a basket shows the
                same assets, with the same thumbnails */}
            <div className="ml-auto flex">
                <DisplayOptionsMenu />
            </div>
        </div>
    );
}
