'use client';

import {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {usePathname} from 'next/navigation';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {
    ChevronLeftIcon,
    ChevronRightIcon,
    FilePlusIcon,
    MaximizeIcon,
    ScanIcon,
    XIcon,
} from 'lucide-react';
import type {Asset, AssetRendition} from '@/types/api';
import {AssetStatus} from '@/types/api';
import {getAsset, searchAssets} from '@/lib/api/assets';
import {getAssetRenditions} from '@/lib/api/misc';
import {routes, UNKNOWN_RENDITION} from '@/lib/routes';
import {Button} from '@alchemy/ui/ui/button';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {FullPageLoader} from '@alchemy/ui/ui/loader';
import {EmptyState, Separator} from '@alchemy/ui/ui/misc';
import {FilePlayer} from '@/features/assets/player/FilePlayer';
import {getSubtitleTracks} from '@/features/assets/player/subtitles';
import {MediaPlaybackProvider} from '@/features/assets/player/MediaPlaybackProvider';
import {clipForFile, effectiveClip} from '@/features/clip/clip';
import {
    AssetPanel,
    defaultAssetPanelTab,
    editPanelTarget,
    resolveAssetPanelTarget,
    type AssetPanelTab,
    type AssetPanelTarget,
} from './AssetPanel';
import {AssetViewActions} from './AssetViewActions';
import {useNavigationContextStore} from '@/features/assets/navigationContext';
import {useChannelEvent} from '@/lib/realtime/RealtimeProvider';
import {assetChannel, RENDITION_UPDATE_EVENT} from '@/lib/realtime/channels';
import {useAssetStore} from '@/features/assets/assetStore';
import {useCloseRoute} from '@/components/modals/RouteDialog';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {ReplaceSourceDialog} from '@/features/assets/actions/ReplaceSourceDialog';
import {QuarantineBanner} from '@/features/assets/quarantine/QuarantineBanner';
import {
    StoryCarousel,
    useStoryAssets,
    useStoryPagesUntil,
} from './StoryCarousel';
import {useResizablePanel} from '@/hooks/useResizablePanel';
import {belowTopBar} from '@/components/layout/chrome';
import {TakeoverScreen} from '@/components/layout/takeoverScreens';
import {usePageTrail} from '@/components/layout/layoutStore';
import {cn} from '@alchemy/ui/utils/cn';
import {isApiError} from '@/lib/api/http';
import {
    getContentTracking,
    useContentImpression,
} from '@/lib/analytics/useContentTracking';
import {AnnotationsProvider} from '@/features/annotations/AnnotationsProvider';
import {getAssetAnnotationsTarget} from '@/features/annotations/assetAnnotations';
import {useFormatContext} from '@/features/attributes/AttributeValue';
import {useAttributeFormats} from '@/features/attributes/formatStore';
import {useFaceAnnotationControl} from '@/features/faces/FaceAnnotationControl';
import {splitRoutePath} from '@/lib/navigation/routePath';
import {useIsScreenEscape} from '@/lib/navigation/screenEscape';
import {useFocusReturnOnUnmount} from '@alchemy/ui/utils/focusReturn';
import {
    AssetViewerNavigation,
    AssetViewerNavigationContext,
} from './AssetViewerNavigation';
import {useActiveViewer} from './viewerStack';
import {AssetWorkflowProgress} from '@/features/workflows/AssetWorkflowProgress';
import {getKnownFile} from '@/features/assets/assetFiles';

/** Best file to display for a story item standing in for its story */
function standInFile(asset: Asset | undefined) {
    return asset?.main?.file ?? asset?.preview?.file ?? asset?.thumbnail?.file;
}

/**
 * `#panel=edit` in the URL opens the side panel on that tab or mode;
 * `#discussion-{id}` (notification links) on the discussion.
 */
function panelTargetFromHash(): AssetPanelTarget {
    if (window.location.hash.startsWith('#discussion-')) {
        return 'discussion';
    }

    return resolveAssetPanelTarget(
        window.location.hash.match(/^#panel=([\w-]+)$/)?.[1]
    );
}

/** Whether the URL asks for the side panel, on whatever tab */
function isPanelInHash(): boolean {
    return /^#(panel=|discussion-)/.test(window.location.hash);
}

/** Below the `sm` breakpoint, the side panel covers the media */
function isNarrowScreen(): boolean {
    return window.matchMedia('(width < 40rem)').matches;
}

function panelHash(target: AssetPanelTarget): string {
    return target === defaultAssetPanelTab ? '' : `#panel=${target}`;
}

/** Every URL of the viewer: `/assets/:id/:renditionId` */
const assetViewBase = routes.assetView('', '').replace(/\/+$/, '');

/**
 * `null` state, not the current one: Next only syncs `usePathname` (and the
 * history entry it restores on back) with the history calls that do not carry
 * its own internal state.
 */
function setViewerUrl(url: string, push = false) {
    if (push) {
        window.history.pushState(null, '', url);
    } else {
        window.history.replaceState(null, '', url);
    }
}

/** The story an asset is shown in, kept in its URL for an item of that story */
function storyParam(id: string, storyId: string | undefined) {
    return storyId && id !== storyId ? storyId : undefined;
}

async function loadAssetView(id: string) {
    const [asset, renditions] = await Promise.all([
        getAsset(id),
        getAssetRenditions(id),
    ]);

    return {asset, renditions};
}

/**
 * Full screen asset viewer: media on the left, side panel on the right.
 */
export function AssetViewRoute({
    assetId: initialAssetId,
    renditionId: initialRenditionId,
    storyId: initialStoryId,
}: {
    assetId: string;
    renditionId: string;
    /** `?story=`: the story the asset is browsed in, as one of its items */
    storyId?: string;
}) {
    // Navigating between results keeps this component mounted and mirrors
    // the current asset in the URL (shallow): a router navigation would
    // trigger the intercepting route and stack a second viewer.
    const [assetId, setAssetId] = useState(initialAssetId);
    const active = useActiveViewer();
    useFocusReturnOnUnmount();
    const [renditionId, setRenditionId] = useState(initialRenditionId);
    // The story being browsed, kept while switching between its items and
    // mirrored in the URL of its items as `?story=` so that a reload keeps it
    const [storyId, setStoryId] = useState(initialStoryId);
    // The hash is not sent to the server: the panel tab or mode it asks for
    // is read after hydration.
    const [panelTab, setPanelTab] =
        useState<AssetPanelTab>(defaultAssetPanelTab);
    const [editing, setEditing] = useState(false);
    // Unknown until the hydration, when the width of the screen is read: the
    // panel is then shown next to the media only, by the stylesheet
    const [panelState, setPanelOpen] = useState<boolean>();
    const panelOpen = panelState ?? true;
    useEffect(() => {
        setAssetId(initialAssetId);
        setRenditionId(initialRenditionId);
        setStoryId(initialStoryId);
        const hashTarget = panelTargetFromHash();
        setEditing(hashTarget === editPanelTarget);
        if (hashTarget !== editPanelTarget) {
            setPanelTab(hashTarget);
        }
        const narrow = isNarrowScreen();
        const asked = isPanelInHash();
        setPanelOpen(open =>
            narrow ? asked || (open ?? false) : (open ?? true)
        );
    }, [initialAssetId, initialRenditionId, initialStoryId]);
    const {t, i18n} = useTranslation();
    const queryClient = useQueryClient();
    const {openModal} = useModals();
    const close = useCloseRoute(assetViewBase);
    const update = useAssetStore(s => s.update);
    const navContext = useNavigationContextStore(s => s.context);
    // The whole media, in place of its region of interest
    const [whole, setWhole] = useState(false);
    useEffect(() => setWhole(false), [assetId]);
    // The editor and the tabs each keep their own width
    const panel = useResizablePanel(editing ? 'edit' : 'info');

    const queryKey = ['asset-view', assetId];
    const query = useQuery({
        queryKey,
        queryFn: async () => {
            const data = await loadAssetView(assetId);
            update(data.asset);

            return data;
        },
        staleTime: 2000,
        enabled: active,
    });

    useChannelEvent(
        assetChannel(assetId),
        'asset_ingested',
        () => queryClient.invalidateQueries({queryKey}),
        active
    );
    useChannelEvent(
        assetChannel(assetId),
        RENDITION_UPDATE_EVENT,
        () => {
            void queryClient.invalidateQueries({queryKey});
        },
        active
    );

    const asset = query.data?.asset;
    const renditions = useMemo(
        () => query.data?.renditions ?? [],
        [query.data?.renditions]
    );
    const rendition = useMemo<AssetRendition | undefined>(() => {
        if (renditionId !== UNKNOWN_RENDITION) {
            return renditions.find(r => r.id === renditionId);
        }

        return (
            renditions.find(r => r.id === asset?.main?.id) ??
            renditions.find(r => r.id === asset?.preview?.id) ??
            renditions.find(r => r.file?.url) ??
            renditions[0]
        );
    }, [renditions, renditionId, asset]);
    const formatContext = useFormatContext();
    const {getFormat} = useAttributeFormats();
    const renderFaceControl = useFaceAnnotationControl(asset, rendition?.file);
    // The shapes of the attribute values, shown over the image by default
    const assetAnnotations = useMemo(
        () =>
            asset
                ? {
                      ...getAssetAnnotationsTarget(
                          asset,
                          formatContext,
                          getFormat
                      ),
                      renderControl: renderFaceControl,
                  }
                : undefined,
        [asset, formatContext, getFormat, renderFaceControl]
    );

    // A story is browsed from the story itself: keep it until the URL points
    // somewhere else (the items of a story are plain assets).
    useEffect(() => {
        if (asset?.storyCollection) {
            setStoryId(asset.id);
        }
    }, [asset]);
    const story = useStoryAssets(storyId);
    useStoryPagesUntil(story, storyId !== assetId ? assetId : undefined);
    // Same key as the viewer of the story: coming from its cover, it is cached
    const storyQuery = useQuery({
        queryKey: ['asset-view', storyId],
        queryFn: () => loadAssetView(storyId!),
        enabled: active && !!storyId && storyId !== assetId,
        staleTime: 2000,
    });
    const storyAsset = storyId === assetId ? asset : storyQuery.data?.asset;
    // A story of the URL that cannot be read, or that the asset is not an
    // item of, is dropped
    useEffect(() => {
        if (!storyId || storyId === assetId) {
            return;
        }
        const notAnItem =
            asset?.id === assetId &&
            !!asset.collections &&
            !asset.collections.some(c => c.storyAsset?.id === storyId);
        if (storyQuery.isError || notAnItem) {
            setStoryId(undefined);
            setViewerUrl(
                routes.assetView(assetId, renditionId, window.location.hash)
            );
        }
    }, [storyId, assetId, asset, renditionId, storyQuery.isError]);

    // A story has no file of its own: show its first displayable item
    // instead of nothing
    const storyStandIn =
        !rendition?.file && storyId === assetId
            ? story.items.find(a => standInFile(a))
            : undefined;
    const displayedFile = rendition?.file ?? standInFile(storyStandIn);
    // The media displayed is the stand-in's for a story without a file
    const displayedAsset = storyStandIn ?? asset;
    const displayedClip = displayedAsset
        ? effectiveClip(displayedAsset)
        : undefined;
    const hasDisplayedClip = !!clipForFile(displayedClip, displayedFile?.type);
    const subtitles = useMemo(
        () => getSubtitleTracks(displayedAsset?.attributes, i18n.language),
        [displayedAsset?.attributes, i18n.language]
    );
    useContentImpression(
        displayedFile && active ? displayedAsset : undefined,
        displayedFile?.type
    );

    // prev / next navigation: a story is walked from its cover through its
    // items, the list the viewer was opened from otherwise. Leaving the story
    // for its neighbours in that list takes a second press (see `step`).
    const outerIds = useMemo(() => navContext?.ids ?? [], [navContext?.ids]);
    const ids = useMemo(
        () => (storyId ? [storyId, ...story.items.map(a => a.id)] : outerIds),
        [storyId, story.items, outerIds]
    );
    const index = ids.indexOf(assetId);
    const prevId = index > 0 ? ids[index - 1] : undefined;
    const nextId =
        index >= 0 && index < ids.length - 1 ? ids[index + 1] : undefined;
    const outerIndex = storyId ? outerIds.indexOf(storyId) : -1;
    const outerPrevId = outerIndex > 0 ? outerIds[outerIndex - 1] : undefined;
    const outerNextId =
        outerIndex >= 0 && outerIndex < outerIds.length - 1
            ? outerIds[outerIndex + 1]
            : undefined;
    const hasPrev = !!(prevId ?? outerPrevId);
    const hasNext = !!(nextId ?? outerNextId) || !!story.hasNextPage;

    // The asset of the URL, once it changes without this viewer (browser back
    // and forward): the history entries of the other assets are shallow.
    const pathname = usePathname();
    const shown = useRef({assetId, ids});
    shown.current = {assetId, ids};
    useEffect(() => {
        const [urlAssetId, urlRenditionId] =
            splitRoutePath(pathname, assetViewBase) ?? [];
        // `usePathname` lags behind the URL while the viewer moves on quickly
        if (!urlAssetId || pathname !== window.location.pathname) {
            return;
        }
        const urlStoryId = new URLSearchParams(window.location.search).get(
            'story'
        );
        if (urlStoryId) {
            setStoryId(urlStoryId);
        }
        if (urlAssetId !== shown.current.assetId) {
            if (!urlStoryId && !shown.current.ids.includes(urlAssetId)) {
                setStoryId(undefined);
            }
            setAssetId(urlAssetId);
        }
        setRenditionId(urlRenditionId ?? UNKNOWN_RENDITION);
    }, [pathname]);

    // At an end of the story, the direction of the pending exit: a hint asks
    // to press again, for a little while
    const [exitHint, setExitHint] = useState<'prev' | 'next'>();
    useEffect(() => setExitHint(undefined), [assetId]);
    useEffect(() => {
        if (!exitHint) {
            return;
        }
        const timeout = setTimeout(() => setExitHint(undefined), 3000);

        return () => clearTimeout(timeout);
    }, [exitHint]);

    const goTo = useCallback(
        (
            id: string,
            target: AssetPanelTarget,
            {
                renditionId: toRenditionId = UNKNOWN_RENDITION,
                push = false,
                storyId: toStoryId,
            }: {
                renditionId?: string;
                push?: boolean;
                /** Story browsed there: callers may change it in this render */
                storyId?: string;
            } = {}
        ) => {
            setAssetId(id);
            setRenditionId(toRenditionId);
            setViewerUrl(
                routes.assetView(
                    id,
                    toRenditionId,
                    panelHash(target),
                    storyParam(id, toStoryId)
                ),
                push
            );
        },
        [setAssetId, setRenditionId]
    );
    // Keeps the displayed rendition: the integration tabs work on its file
    const showPanelTarget = (target: AssetPanelTarget) => {
        setViewerUrl(
            routes.assetView(
                assetId,
                renditionId,
                panelHash(target),
                storyParam(assetId, storyId)
            )
        );
    };
    // Keeps the `#panel=` hash: picking from the renditions tab stays there
    const selectRendition = useCallback(
        (id: string) => {
            setRenditionId(id);
            setViewerUrl(
                routes.assetView(
                    assetId,
                    id,
                    window.location.hash,
                    storyParam(assetId, storyId)
                )
            );
        },
        [assetId, storyId]
    );
    const panelTarget: AssetPanelTarget = editing ? editPanelTarget : panelTab;
    // An asset opened from the panel (similar asset, attachment) replaces the
    // one shown, on the same tab
    const viewerNavigation = useMemo<AssetViewerNavigation>(
        () => ({
            goTo: (id, {renditionId: toRenditionId} = {}) => {
                if (
                    id === assetId &&
                    (!toRenditionId || toRenditionId === renditionId)
                ) {
                    return;
                }
                setStoryId(undefined);
                goTo(id, panelTarget, {
                    renditionId: toRenditionId,
                    push: true,
                });
            },
        }),
        [assetId, renditionId, panelTarget, goTo]
    );
    const go = (id: string, toStoryId: string | undefined) => {
        goTo(id, panelTarget, {storyId: toStoryId});
    };
    const step = (direction: 'prev' | 'next') => {
        const id = direction === 'prev' ? prevId : nextId;
        if (id) {
            go(id, storyId);

            return;
        }
        if (direction === 'next' && storyId && story.hasNextPage) {
            // The next item is on a page of the story not loaded yet
            void story.fetchNextPage();

            return;
        }
        const outerId = direction === 'prev' ? outerPrevId : outerNextId;
        if (!outerId) {
            return;
        }
        if (exitHint !== direction) {
            setExitHint(direction);

            return;
        }
        setStoryId(undefined);
        go(outerId, undefined);
    };
    const selectPanelTab = (tab: AssetPanelTab) => {
        setPanelTab(tab);
        setEditing(false);
        setPanelOpen(true);
        showPanelTarget(tab);
    };
    /** The pencil of the toolbar turns the edit mode of the panel on and off */
    const toggleEditing = () => {
        const next = !editing;
        setEditing(next);
        setPanelOpen(true);
        showPanelTarget(next ? editPanelTarget : panelTab);
    };

    // `#panel=edit` navigated to while the viewer is open (history, pasted
    // URL) switches the panel
    useEffect(() => {
        const onHashChange = () => {
            const hashTarget = panelTargetFromHash();
            setEditing(hashTarget === editPanelTarget);
            if (hashTarget !== editPanelTarget) {
                setPanelTab(hashTarget);
            }
            setPanelOpen(true);
        };
        window.addEventListener('hashchange', onHashChange);

        return () => window.removeEventListener('hashchange', onHashChange);
    }, []);

    const isScreenEscape = useIsScreenEscape();
    useEffect(() => {
        if (!active) {
            return;
        }
        const onKey = (e: KeyboardEvent) => {
            const el = document.activeElement as HTMLElement | null;
            if (
                el &&
                (['INPUT', 'TEXTAREA'].includes(el.tagName) ||
                    el.isContentEditable ||
                    el.closest('[data-resize-handle]'))
            ) {
                return;
            }
            if (e.key === 'ArrowLeft') {
                step('prev');
            } else if (e.key === 'ArrowRight') {
                step('next');
            } else if (
                isScreenEscape(e) &&
                !document.querySelector(
                    ':is([role=dialog], [role=menu])[data-state=open]'
                )
            ) {
                close();
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        prevId,
        nextId,
        outerPrevId,
        outerNextId,
        exitHint,
        storyId,
        story.hasNextPage,
        panelTarget,
        active,
    ]);

    // Prefetch neighbours
    useEffect(() => {
        if (!active) {
            return;
        }
        [prevId, nextId].filter(Boolean).forEach(id => {
            void queryClient.prefetchQuery({
                queryKey: ['asset-view', id],
                queryFn: () => loadAssetView(id!),
            });
        });
    }, [prevId, nextId, queryClient, active]);

    // Where the user is, shown in the top bar
    usePageTrail(active ? asset?.name || t('nav.asset', 'Asset') : undefined);

    const refresh = useCallback(() => {
        void queryClient.invalidateQueries({queryKey: ['asset-view', assetId]});
    }, [queryClient, assetId]);

    if (!active) {
        return null;
    }

    return (
        <TakeoverScreen>
            <AssetViewerNavigationContext.Provider value={viewerNavigation}>
                <AnnotationsProvider
                    resetKey={assetId}
                    fallback={assetAnnotations}
                >
                    <MediaPlaybackProvider>
                        <div
                            data-testid="asset-view"
                            className={cn(
                                belowTopBar,
                                'z-50 flex flex-col bg-background text-foreground'
                            )}
                        >
                            {/* On a narrow screen: the title and Close, then
                                the rendition and the actions below them */}
                            <header className="flex min-h-14 shrink-0 flex-wrap items-center gap-2 border-b px-3 max-sm:py-2 sm:flex-nowrap">
                                <h1
                                    data-testid="asset-view-title"
                                    className="min-w-0 flex-1 truncate text-base font-semibold"
                                    title={asset?.name}
                                >
                                    {asset?.name ?? ''}
                                </h1>
                                <div className="flex flex-wrap items-center gap-2 max-sm:order-2 max-sm:w-full sm:contents">
                                    {renditions.length > 0 ? (
                                        <SimpleSelect
                                            size="sm"
                                            className="w-auto shrink-0 max-sm:min-w-28 max-sm:flex-1 sm:max-w-72 sm:min-w-48"
                                            aria-label={t(
                                                'asset.view.rendition',
                                                'Displayed rendition'
                                            )}
                                            value={rendition?.id}
                                            onValueChange={selectRendition}
                                            options={renditions
                                                .filter(r => r.file)
                                                .map(r => ({
                                                    value: r.id,
                                                    label:
                                                        r.displayName ?? r.name,
                                                }))}
                                        />
                                    ) : null}
                                    {hasDisplayedClip ? (
                                        <Tooltip
                                            content={
                                                whole
                                                    ? t(
                                                          'asset.roi.show_roi',
                                                          'Show the region of interest'
                                                      )
                                                    : t(
                                                          'asset.roi.show_whole',
                                                          'Show the whole asset'
                                                      )
                                            }
                                        >
                                            <Button
                                                variant={
                                                    whole
                                                        ? 'secondary'
                                                        : 'ghost'
                                                }
                                                size="icon-sm"
                                                data-testid="asset-roi-toggle"
                                                aria-pressed={whole}
                                                aria-label={
                                                    whole
                                                        ? t(
                                                              'asset.roi.show_roi',
                                                              'Show the region of interest'
                                                          )
                                                        : t(
                                                              'asset.roi.show_whole',
                                                              'Show the whole asset'
                                                          )
                                                }
                                                onClick={() =>
                                                    setWhole(w => !w)
                                                }
                                            >
                                                {whole ? (
                                                    <ScanIcon />
                                                ) : (
                                                    <MaximizeIcon />
                                                )}
                                            </Button>
                                        </Tooltip>
                                    ) : null}
                                    {asset ? (
                                        <AssetViewActions
                                            asset={asset}
                                            rendition={rendition}
                                            onTogglePanel={() =>
                                                setPanelOpen(!panelOpen)
                                            }
                                            onEdit={toggleEditing}
                                            editing={editing}
                                            panelOpen={panelOpen}
                                        />
                                    ) : null}
                                </div>
                                <Separator
                                    orientation="vertical"
                                    className="mx-0.5 h-5 max-sm:hidden"
                                />
                                <Tooltip content={t('common.close', 'Close')}>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        onClick={close}
                                        aria-label={t('common.close', 'Close')}
                                    >
                                        <XIcon />
                                    </Button>
                                </Tooltip>
                            </header>

                            <div className="relative flex min-h-0 flex-1">
                                <div
                                    className={cn(
                                        'relative flex min-w-0 flex-1 flex-col',
                                        // Covered by the panel
                                        panelState && 'max-sm:invisible'
                                    )}
                                >
                                    {hasPrev || hasNext ? (
                                        <>
                                            <Button
                                                variant="secondary"
                                                size="icon"
                                                className={cn(
                                                    'absolute top-1/2 left-3 z-10 -translate-y-1/2 rounded-full shadow',
                                                    exitHint === 'prev' &&
                                                        'ring-2 ring-primary'
                                                )}
                                                disabled={!hasPrev}
                                                onClick={() => step('prev')}
                                                aria-label={t(
                                                    'asset.view.previous',
                                                    'Previous'
                                                )}
                                            >
                                                <ChevronLeftIcon />
                                            </Button>
                                            <Button
                                                variant="secondary"
                                                size="icon"
                                                className={cn(
                                                    'absolute top-1/2 right-3 z-10 -translate-y-1/2 rounded-full shadow',
                                                    exitHint === 'next' &&
                                                        'ring-2 ring-primary'
                                                )}
                                                disabled={!hasNext}
                                                onClick={() => step('next')}
                                                aria-label={t(
                                                    'asset.view.next',
                                                    'Next'
                                                )}
                                            >
                                                <ChevronRightIcon />
                                            </Button>
                                        </>
                                    ) : null}
                                    <div className="relative flex min-h-0 flex-1 items-center justify-center bg-media-bg">
                                        {query.isLoading ? (
                                            <FullPageLoader />
                                        ) : null}
                                        {asset ? (
                                            <AssetWorkflowProgress
                                                asset={asset}
                                                interactive
                                                className="absolute top-3 left-3 z-10 w-72 max-w-[calc(100%-1.5rem)]"
                                            />
                                        ) : null}
                                        {exitHint ? (
                                            <div
                                                data-testid="story-exit-hint"
                                                role="status"
                                                className="pointer-events-none absolute bottom-4 left-1/2 z-10 -translate-x-1/2 rounded-full bg-foreground/85 px-4 py-2 text-sm text-background shadow"
                                            >
                                                {exitHint === 'next'
                                                    ? t(
                                                          'asset.view.story_exit_next',
                                                          'End of the story: press again to go to the next asset'
                                                      )
                                                    : t(
                                                          'asset.view.story_exit_prev',
                                                          'Start of the story: press again to go to the previous asset'
                                                      )}
                                            </div>
                                        ) : null}
                                        {query.isError ? (
                                            <EmptyState
                                                title={
                                                    isApiError(
                                                        query.error,
                                                        404
                                                    ) ||
                                                    isApiError(query.error, 403)
                                                        ? t(
                                                              'asset.view.not_found',
                                                              'Asset not found or not accessible'
                                                          )
                                                        : t(
                                                              'common.error',
                                                              'An error occurred'
                                                          )
                                                }
                                                description={
                                                    (query.error as Error)
                                                        .message
                                                }
                                                action={
                                                    <Button onClick={close}>
                                                        {t(
                                                            'common.close',
                                                            'Close'
                                                        )}
                                                    </Button>
                                                }
                                            />
                                        ) : null}
                                        {asset && displayedFile ? (
                                            <div className="relative size-full">
                                                <FilePlayer
                                                    file={displayedFile}
                                                    title={
                                                        storyStandIn?.name ??
                                                        asset.name
                                                    }
                                                    tracking={getContentTracking(
                                                        storyStandIn ?? asset
                                                    )}
                                                    fit="zoom"
                                                    className="size-full"
                                                    autoPlay
                                                    subtitles={subtitles}
                                                    clip={displayedClip}
                                                    whole={whole}
                                                />
                                            </div>
                                        ) : asset &&
                                          !query.isLoading &&
                                          !story.isLoading ? (
                                            asset.storyCollection ? (
                                                <EmptyState
                                                    title={t(
                                                        'asset.view.story_empty',
                                                        'This story has no item to display yet'
                                                    )}
                                                />
                                            ) : !getKnownFile(asset) ? (
                                                <EmptyState
                                                    title={t(
                                                        'asset.view.no_source',
                                                        'No file to display'
                                                    )}
                                                    description={t(
                                                        'asset.view.no_source_help',
                                                        'No file of this asset can be displayed. An asset created without any file gets its renditions once one is added.'
                                                    )}
                                                    action={
                                                        asset.capabilities
                                                            .edit ? (
                                                            <Button
                                                                onClick={() =>
                                                                    openModal(
                                                                        ReplaceSourceDialog,
                                                                        {
                                                                            asset,
                                                                            onComplete:
                                                                                refresh,
                                                                        }
                                                                    )
                                                                }
                                                            >
                                                                <FilePlusIcon />
                                                                {t(
                                                                    'asset.view.add_source',
                                                                    'Add a source file'
                                                                )}
                                                            </Button>
                                                        ) : undefined
                                                    }
                                                />
                                            ) : (
                                                <EmptyState
                                                    title={t(
                                                        'asset.view.no_rendition',
                                                        'No rendition available yet'
                                                    )}
                                                />
                                            )
                                        ) : null}
                                    </div>
                                    {asset?.status ===
                                    AssetStatus.Quarantined ? (
                                        <div className="border-t p-3">
                                            <QuarantineBanner asset={asset} />
                                        </div>
                                    ) : null}
                                    {storyAsset ? (
                                        <StoryCarousel
                                            story={storyAsset}
                                            currentAssetId={assetId}
                                            onSelect={id => go(id, storyId)}
                                        />
                                    ) : null}
                                </div>
                                {panelOpen ? (
                                    <div
                                        data-resize-handle
                                        role="separator"
                                        aria-orientation="vertical"
                                        aria-label={t(
                                            'asset.view.resize_panel',
                                            'Resize the panel'
                                        )}
                                        tabIndex={0}
                                        onPointerDown={panel.onPointerDown}
                                        onKeyDown={panel.onKeyDown}
                                        className={cn(
                                            'w-1 shrink-0 cursor-col-resize bg-border max-sm:hidden transition-colors hover:bg-primary/60 focus-visible:bg-primary focus-visible:outline-none',
                                            panel.resizing && 'bg-primary'
                                        )}
                                    />
                                ) : null}
                                <aside
                                    data-testid="asset-panel"
                                    style={{width: panel.width}}
                                    className={cn(
                                        'shrink-0 overflow-hidden border-l bg-background max-sm:absolute max-sm:inset-0 max-sm:z-40 max-sm:w-full! max-sm:border-l-0',
                                        !panelOpen && 'hidden',
                                        panelState === undefined &&
                                            'max-sm:hidden'
                                    )}
                                >
                                    {asset ? (
                                        <AssetPanel
                                            asset={asset}
                                            rendition={rendition}
                                            onSelectRendition={selectRendition}
                                            tab={panelTab}
                                            onTabChange={selectPanelTab}
                                            editing={editing}
                                            onExitEdit={toggleEditing}
                                            refresh={refresh}
                                        />
                                    ) : null}
                                </aside>
                            </div>
                        </div>
                    </MediaPlaybackProvider>
                </AnnotationsProvider>
            </AssetViewerNavigationContext.Provider>
        </TakeoverScreen>
    );
}

export function useSiblingsFromSearch() {
    return searchAssets;
}

export type {Asset};
