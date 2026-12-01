'use client';

import {type ReactNode, useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {
    MaximizeIcon,
    MinusIcon,
    PlusIcon,
    RotateCcwIcon,
    RotateCwIcon,
} from 'lucide-react';
import {Button} from '@alchemy/ui/ui/button';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {cn} from '@alchemy/ui/utils/cn';
import {clamp} from '@alchemy/ui/utils/misc';
import {useAnnotationLayer} from '@/features/annotations/useAnnotationLayer';
import {
    clampOffset,
    fitScale,
    initialView,
    nextZoomStep,
    toScale,
    toZoom,
    wheelFactor,
    zoomToRect,
    zoomView,
    type ZoomMetrics,
    type ZoomView,
} from './zoom';

/** Pixels the pointer may move during a click */
const DRAG_THRESHOLD = 3;

/**
 * A box relative to the container: the image as laid out (untransformed),
 * or the zone being drawn
 */
type Box = {left: number; top: number; width: number; height: number};

type Point = {x: number; y: number};

/**
 * Image with wheel / pinch zoom around the pointer, drag panning, zoom steps
 * and rotation by quarter turns. The rotation only affects the view: it is
 * forgotten with the image. Double-click toggles fit and actual size.
 *
 * Dragging over the fitted image, or shift-dragging over the zoomed one,
 * draws a zone the view then zooms to; Escape cancels it.
 *
 * In an asset view, the annotation layer (see `features/annotations`) is
 * overlaid on the image, following its transform, and its tools join the
 * toolbar.
 */
export function ZoomableImage({
    src,
    alt,
    className,
    onInteraction,
    onContentClick,
    overlay,
}: {
    src: string;
    alt: string;
    className?: string;
    onInteraction?: () => void;
    /** A click on the image, not ending a drag nor on the toolbar */
    onContentClick?: () => void;
    /**
     * Drawn over the image, in a box following its zoom and rotation (the
     * region of interest of the asset)
     */
    overlay?: ReactNode;
}) {
    const {t} = useTranslation();
    const containerRef = useRef<HTMLDivElement>(null);
    const imgRef = useRef<HTMLImageElement>(null);
    const [view, setView] = useState<ZoomView>(initialView);
    // Transitions for discrete steps (buttons, rotation), not for the wheel
    // or a drag which must follow the pointer
    const [animated, setAnimated] = useState(false);
    const [dragging, setDragging] = useState(false);
    const [metrics, setMetrics] = useState<ZoomMetrics>();
    const metricsRef = useRef<ZoomMetrics>(undefined);
    const [imageBox, setImageBox] = useState<Box>();
    const annotations = useAnnotationLayer({zoom: view.scale});
    const viewRef = useRef(view);
    viewRef.current = view;
    const drag = useRef<{x: number; y: number; ox: number; oy: number}>(
        undefined
    );
    // The click ending a drag is not a click on the content
    const moved = useRef(false);
    // The starting point of the zone being drawn, relative to the container
    const zone = useRef<Point>(undefined);
    const [zoning, setZoning] = useState(false);
    const [zoneBox, setZoneBox] = useState<Box>();

    const measure = (): ZoomMetrics | undefined => {
        const c = containerRef.current;
        const img = imgRef.current;
        if (!c || !img || !img.offsetWidth) {
            return;
        }

        return {
            cw: c.clientWidth,
            ch: c.clientHeight,
            fw: img.offsetWidth,
            fh: img.offsetHeight,
            nw: img.naturalWidth || img.offsetWidth,
        };
    };
    const measureBox = () => {
        const img = imgRef.current;
        setImageBox(
            img && img.offsetWidth
                ? {
                      left: img.offsetLeft,
                      top: img.offsetTop,
                      width: img.offsetWidth,
                      height: img.offsetHeight,
                  }
                : undefined
        );
    };

    const apply = (
        update: (m: ZoomMetrics, v: ZoomView) => ZoomView,
        smooth: boolean
    ) => {
        const m = measure();
        if (!m) {
            return;
        }
        const current = viewRef.current;
        const next = update(m, current);
        // A step changing nothing starts no transition, whose end would
        // never come to clear the flag
        setAnimated(a => smooth && (a || !sameView(current, next)));
        setView(next);
        onInteraction?.();
    };

    const zoomTo = (
        scale: (m: ZoomMetrics, v: ZoomView) => number,
        smooth: boolean,
        origin?: {x: number; y: number}
    ) => apply((m, v) => zoomView(m, v, scale(m, v), origin), smooth);

    const step = (direction: 1 | -1) =>
        zoomTo((m, v) => {
            const next = nextZoomStep(
                toZoom(m, v.scale),
                toZoom(m, fitScale(m, v.rotation)),
                direction
            );

            return next === undefined ? v.scale : toScale(m, next);
        }, true);
    const fit = () =>
        apply(
            (m, v) => ({...v, x: 0, y: 0, scale: fitScale(m, v.rotation)}),
            true
        );
    const actualSize = (origin?: {x: number; y: number}) =>
        zoomTo(m => toScale(m, 1), true, origin);
    const rotate = (quarter: 1 | -1) =>
        apply((m, v) => {
            const rotation = v.rotation + quarter * 90;

            return {rotation, x: 0, y: 0, scale: fitScale(m, rotation)};
        }, true);

    const fromCenter = (e: {clientX: number; clientY: number}) => {
        const rect = containerRef.current!.getBoundingClientRect();

        return {
            x: e.clientX - rect.left - rect.width / 2,
            y: e.clientY - rect.top - rect.height / 2,
        };
    };

    /** The pointer relative to the container, kept within it */
    const inContainer = (e: {clientX: number; clientY: number}): Point => {
        const c = containerRef.current!;
        const rect = c.getBoundingClientRect();

        return {
            x: clamp(e.clientX - rect.left, 0, c.clientWidth),
            y: clamp(e.clientY - rect.top, 0, c.clientHeight),
        };
    };
    const endZone = () => {
        zone.current = undefined;
        setZoning(false);
        setZoneBox(undefined);
    };

    // Escape cancels the zone being drawn, and only that: the asset view
    // around would close otherwise
    useEffect(() => {
        if (!zoning) {
            return;
        }
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key !== 'Escape') {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            zone.current = undefined;
            // The click ending the gesture is not a click on the content
            moved.current = true;
            setZoning(false);
            setZoneBox(undefined);
        };
        window.addEventListener('keydown', onKeyDown, true);

        return () => window.removeEventListener('keydown', onKeyDown, true);
    }, [zoning]);

    // Not through React: its wheel listeners are passive, the page would
    // scroll (or the browser zoom on a pinch)
    const onWheelRef = useRef<(e: WheelEvent) => void>(undefined);
    onWheelRef.current = e => {
        e.preventDefault();
        zoomTo((_m, v) => v.scale * wheelFactor(e), false, fromCenter(e));
    };
    useEffect(() => {
        const el = containerRef.current!;
        const listener = (e: WheelEvent) => onWheelRef.current?.(e);
        el.addEventListener('wheel', listener, {passive: false});

        return () => el.removeEventListener('wheel', listener);
    }, []);

    // The zoom level is shown relative to the natural size, which depends on
    // the viewport the image is fitted in
    useEffect(() => {
        const el = containerRef.current!;
        const observer = new ResizeObserver(() => {
            const prev = metricsRef.current;
            const m = measure();
            metricsRef.current = m;
            setMetrics(m);
            measureBox();
            if (m) {
                // A fitted image stays fitted
                setView(v =>
                    prev && isFitted(prev, v)
                        ? {...v, x: 0, y: 0, scale: fitScale(m, v.rotation)}
                        : zoomView(m, v, v.scale)
                );
            }
        });
        observer.observe(el);

        return () => observer.disconnect();
    }, []);

    const zoom = metrics ? toZoom(metrics, view.scale) : undefined;
    const fitted = !metrics || isFitted(metrics, view);
    // Smaller than its natural size once fitted
    const reduced =
        !!metrics && fitScale(metrics, view.rotation) < toScale(metrics, 1);
    const transform = toTransform(view);
    // A GPU layer only while the transform moves: a lasting one is drawn
    // from a raster Chrome does not redo, blurry once zoomed and with
    // artifacts at its edges at 1x
    const moving = animated || dragging;

    return (
        <div
            ref={containerRef}
            data-testid="zoomable-image"
            className={cn(
                'relative size-full touch-none overflow-hidden select-none',
                zoning
                    ? 'cursor-crosshair'
                    : dragging
                      ? 'cursor-grabbing'
                      : annotations.active
                        ? 'cursor-default'
                        : fitted
                          ? 'cursor-zoom-in'
                          : 'cursor-grab',
                className
            )}
            onClick={e => {
                onInteraction?.();
                if (!moved.current && !isControl(e)) {
                    onContentClick?.();
                }
            }}
            onPointerDown={e => {
                if (e.button !== 0 || isControl(e)) {
                    return;
                }
                moved.current = false;
                e.currentTarget.setPointerCapture(e.pointerId);
                // A fitted image has nothing to pan: dragging draws a zone.
                // The annotation tools keep the pointer for themselves.
                if (!annotations.active && (fitted || e.shiftKey)) {
                    zone.current = inContainer(e);
                    setZoning(true);

                    return;
                }
                drag.current = {
                    x: e.clientX,
                    y: e.clientY,
                    ox: view.x,
                    oy: view.y,
                };
            }}
            onPointerMove={e => {
                const z = zone.current;
                if (z) {
                    const p = inContainer(e);
                    if (
                        Math.abs(p.x - z.x) > DRAG_THRESHOLD ||
                        Math.abs(p.y - z.y) > DRAG_THRESHOLD
                    ) {
                        moved.current = true;
                    }
                    if (moved.current) {
                        setZoneBox(toBox(z, p));
                    }

                    return;
                }
                const d = drag.current;
                if (!d) {
                    return;
                }
                if (
                    Math.abs(e.clientX - d.x) > DRAG_THRESHOLD ||
                    Math.abs(e.clientY - d.y) > DRAG_THRESHOLD
                ) {
                    moved.current = true;
                }
                const m = measure();
                if (!m) {
                    return;
                }
                setDragging(true);
                setAnimated(false);
                setView(v =>
                    clampOffset(m, {
                        ...v,
                        x: d.ox + e.clientX - d.x,
                        y: d.oy + e.clientY - d.y,
                    })
                );
            }}
            onPointerUp={e => {
                const z = zone.current;
                if (z && moved.current) {
                    const p = inContainer(e);
                    // Relative to the center of the viewport, like the view
                    apply(
                        (m, v) =>
                            zoomToRect(m, v, {
                                x1: z.x - m.cw / 2,
                                y1: z.y - m.ch / 2,
                                x2: p.x - m.cw / 2,
                                y2: p.y - m.ch / 2,
                            }),
                        true
                    );
                }
                endZone();
                drag.current = undefined;
                setDragging(false);
            }}
            onPointerCancel={() => {
                endZone();
                drag.current = undefined;
                setDragging(false);
            }}
            onDoubleClick={e => {
                if (isControl(e)) {
                    return;
                }
                if (!fitted) {
                    fit();
                } else if (reduced) {
                    actualSize(fromCenter(e));
                } else {
                    zoomTo((_m, v) => v.scale * 2, true, fromCenter(e));
                }
            }}
        >
            <div className="flex size-full items-center justify-center">
                {/* eslint-disable-next-line @next/next/no-img-element */}
                <img
                    ref={imgRef}
                    src={src}
                    alt={alt}
                    draggable={false}
                    className={cn(
                        'max-h-full max-w-full object-contain',
                        moving && 'will-change-transform',
                        animated && 'transition-transform duration-200 ease-out'
                    )}
                    style={{transform}}
                    onTransitionEnd={e => {
                        if (e.propertyName === 'transform') {
                            setAnimated(false);
                        }
                    }}
                    onLoad={() => {
                        metricsRef.current = measure();
                        setMetrics(metricsRef.current);
                        measureBox();
                    }}
                />
            </div>
            {overlay && imageBox ? (
                <div
                    data-testid="roi-overlay"
                    className={cn(
                        'pointer-events-none absolute',
                        moving && 'will-change-transform',
                        animated && 'transition-transform duration-200 ease-out'
                    )}
                    style={{
                        left: imageBox.left,
                        top: imageBox.top,
                        width: imageBox.width,
                        height: imageBox.height,
                        transform,
                    }}
                >
                    {overlay}
                </div>
            ) : null}
            {annotations.layer && imageBox ? (
                // Same box and transform as the image: the shapes follow it
                <div
                    data-testid="annotation-overlay"
                    className={cn(
                        'pointer-events-none absolute',
                        moving && 'will-change-transform',
                        animated && 'transition-transform duration-200 ease-out'
                    )}
                    style={{
                        left: imageBox.left,
                        top: imageBox.top,
                        width: imageBox.width,
                        height: imageBox.height,
                        transform,
                    }}
                >
                    {annotations.layer}
                </div>
            ) : null}
            {zoneBox ? (
                <div
                    data-testid="zoom-zone"
                    className="pointer-events-none absolute border border-dashed border-primary bg-primary/10"
                    style={zoneBox}
                />
            ) : null}
            <div
                data-zoom-toolbar
                className="absolute bottom-3 left-1/2 flex -translate-x-1/2 items-center gap-1 rounded-full border bg-background/90 p-1 shadow-md"
            >
                {annotations.toolbar}
                <Tooltip content={t('player.zoom_out', 'Zoom out')}>
                    <Button
                        variant="ghost"
                        size="icon-xs"
                        onClick={() => step(-1)}
                        disabled={fitted}
                        aria-label={t('player.zoom_out', 'Zoom out')}
                    >
                        <MinusIcon />
                    </Button>
                </Tooltip>
                <Tooltip content={t('player.actual_size', 'Actual size')}>
                    <button
                        type="button"
                        data-testid="zoom-level"
                        className="h-6 w-12 rounded-full text-center font-mono text-xs hover:bg-accent"
                        onClick={() => actualSize()}
                    >
                        {zoom !== undefined ? `${Math.round(zoom * 100)}%` : ''}
                    </button>
                </Tooltip>
                <Tooltip content={t('player.zoom_in', 'Zoom in')}>
                    <Button
                        variant="ghost"
                        size="icon-xs"
                        onClick={() => step(1)}
                        aria-label={t('player.zoom_in', 'Zoom in')}
                    >
                        <PlusIcon />
                    </Button>
                </Tooltip>
                <Tooltip content={t('player.fit', 'Fit to screen')}>
                    <Button
                        variant="ghost"
                        size="icon-xs"
                        onClick={fit}
                        disabled={fitted}
                        aria-label={t('player.fit', 'Fit to screen')}
                    >
                        <MaximizeIcon />
                    </Button>
                </Tooltip>
                <span className="mx-0.5 h-4 w-px bg-border" />
                <Tooltip content={t('player.rotate_left', 'Rotate left')}>
                    <Button
                        variant="ghost"
                        size="icon-xs"
                        onClick={() => rotate(-1)}
                        aria-label={t('player.rotate_left', 'Rotate left')}
                    >
                        <RotateCcwIcon />
                    </Button>
                </Tooltip>
                <Tooltip content={t('player.rotate_right', 'Rotate right')}>
                    <Button
                        variant="ghost"
                        size="icon-xs"
                        onClick={() => rotate(1)}
                        aria-label={t('player.rotate_right', 'Rotate right')}
                    >
                        <RotateCwIcon />
                    </Button>
                </Tooltip>
            </div>
        </div>
    );
}

/**
 * The translation is truncated to whole pixels, so as not to shift the
 * image (and the annotations over it) by a fraction of a pixel: towards
 * zero, it stays within the bounds of `clampOffset` and uncovers no
 * background at the edges. The view itself keeps the exact offsets the
 * zoom around the pointer is computed from.
 */
function toTransform(v: ZoomView): string {
    return `translate(${Math.trunc(v.x)}px, ${Math.trunc(v.y)}px) rotate(${v.rotation}deg) scale(${v.scale})`;
}

function toBox(a: Point, b: Point): Box {
    return {
        left: Math.min(a.x, b.x),
        top: Math.min(a.y, b.y),
        width: Math.abs(b.x - a.x),
        height: Math.abs(b.y - a.y),
    };
}

function sameView(a: ZoomView, b: ZoomView): boolean {
    return (
        a.x === b.x &&
        a.y === b.y &&
        a.scale === b.scale &&
        a.rotation === b.rotation
    );
}

function isFitted(m: ZoomMetrics, v: ZoomView): boolean {
    return (
        Math.abs(v.scale - fitScale(m, v.rotation)) < 1e-3 &&
        v.x === 0 &&
        v.y === 0
    );
}

/**
 * The event comes from the toolbar, or from a popover of the toolbar: those
 * are portaled out of the container but their React events still bubble
 * to it, and capturing their pointer would break their sliders and buttons.
 */
function isControl(e: {target: EventTarget; currentTarget: Element}): boolean {
    const {target} = e;

    return (
        !(target instanceof Element) ||
        !e.currentTarget.contains(target) ||
        !!target.closest('[data-zoom-toolbar]')
    );
}
