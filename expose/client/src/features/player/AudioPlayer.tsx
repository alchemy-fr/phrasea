'use client';

import {useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {AudioLinesIcon, PauseIcon, PlayIcon} from 'lucide-react';
import {useWavesurfer} from '@wavesurfer/react';
import TimelinePlugin from 'wavesurfer.js/dist/plugins/timeline.esm.js';
import ZoomPlugin from 'wavesurfer.js/dist/plugins/zoom.esm.js';
import {Button} from '@alchemy/ui/ui/button';
import {Spinner} from '@alchemy/ui/ui/loader';
import {formatDuration} from '@/lib/utils/format';
import {cn} from '@alchemy/ui/utils/cn';
import {
    type AudioWaveformData,
    canDecodeAudio,
    decodeAudioPeaks,
    FLAT_PEAKS,
} from '@alchemy/ui/utils/audioWaveform';

/**
 * Resolve a CSS color expression (may use `var(--token)` / `color-mix`) to a
 * value the canvas can draw with. Falls back to `fallback` when it cannot be
 * computed (SSR, jsdom…).
 */
function resolveCssColor(expr: string, fallback: string): string {
    if (typeof document === 'undefined') {
        return fallback;
    }
    const probe = document.createElement('span');
    probe.style.color = expr;
    probe.style.display = 'none';
    document.body.appendChild(probe);
    const value = getComputedStyle(probe).color;
    probe.remove();

    return value || fallback;
}

function formatTime(seconds: number): string {
    const formatted = formatDuration(seconds);

    return formatted.startsWith('00:') ? formatted.slice(3) : formatted;
}

/**
 * Sound player rendering the waveform with wavesurfer.js.
 *
 * The player is usable right away: the sound is streamed, under a flat
 * waveform. The waveform is drawn in its place once known, without
 * interrupting the playback: `waveform` when given, otherwise decoded in the
 * background from `src` when the file is small enough (`size`, see
 * `canDecodeAudio`). When it will not be drawn (larger or unknown size,
 * decoding failure), an icon says so.
 *
 * With `controls`, the waveform is seekable, shows a timeline, can be zoomed
 * (ctrl + wheel) and is driven by a play/pause button and a
 * `current / duration` counter; otherwise it is a static waveform (grid
 * thumbnails, unlocked hover preview).
 *
 * With `autoPlay`, playback follows the visibility of the player: it starts
 * when the waveform scrolls into view and pauses when it leaves. With
 * `playing`, playback is driven by the parent instead (thumbnails played on
 * hover): it rewinds when `playing` turns false.
 *
 * The player fills the width of its box.
 */
export function AudioPlayer({
    src,
    autoPlay,
    playing,
    controls = true,
    height = 128,
    className,
    onTimeUpdate,
    onDuration,
    size,
    waveform,
}: {
    src: string;
    /** Size of the file, in bytes: decoded for its waveform when small enough */
    size?: number | null;
    /**
     * Waveform of the sound, drawn instead of decoding the file. Keep the
     * same object while it does not change: a new one draws it again.
     */
    waveform?: AudioWaveformData | null;
    autoPlay?: boolean;
    playing?: boolean;
    controls?: boolean;
    /** Waveform height in px */
    height?: number;
    className?: string;
    onTimeUpdate?: (time: number) => void;
    /** Called once the sound is loaded */
    onDuration?: (duration: number) => void;
}) {
    const {t} = useTranslation();
    const containerRef = useRef<HTMLDivElement>(null);
    const colors = useMemo(
        () => ({
            wave: resolveCssColor(
                'color-mix(in oklch, var(--primary) 50%, transparent)',
                'rgba(99, 102, 241, 0.5)'
            ),
            progress: resolveCssColor('var(--primary)', 'rgb(99, 102, 241)'),
        }),
        []
    );
    const plugins = useMemo(
        () => [
            ...(controls
                ? [
                      TimelinePlugin.create(),
                      ZoomPlugin.create({scale: 0.5, maxZoom: 100}),
                  ]
                : []),
        ],
        [controls]
    );
    const onTimeUpdateRef = useRef(onTimeUpdate);
    onTimeUpdateRef.current = onTimeUpdate;
    const onDurationRef = useRef(onDuration);
    onDurationRef.current = onDuration;

    const {wavesurfer, currentTime, isReady, isPlaying} = useWavesurfer({
        container: containerRef,
        url: src,
        height,
        waveColor: colors.wave,
        progressColor: colors.progress,
        cursorColor: colors.progress,
        cursorWidth: controls ? 1 : 0,
        interact: controls,
        normalize: true,
        peaks: FLAT_PEAKS,
        plugins,
    });

    // The waveform, drawn in place of the flat one
    const decodable = canDecodeAudio(size);
    const [failedSrc, setFailedSrc] = useState<string>();
    const waveformUnavailable =
        !waveform?.peaks.length && (!decodable || failedSrc === src);
    useEffect(() => {
        if (!wavesurfer || !isReady) {
            return;
        }
        const draw = ({peaks, duration}: AudioWaveformData): boolean => {
            const mediaDuration = wavesurfer.getDuration();
            const total =
                Number.isFinite(mediaDuration) && mediaDuration > 0
                    ? mediaDuration
                    : duration;
            if (!peaks.length || !(total > 0) || !Number.isFinite(total)) {
                return false;
            }
            try {
                // A copy: wavesurfer.js normalizes the peaks in place
                wavesurfer.setOptions({
                    peaks: [Float32Array.from(peaks)],
                    duration: total,
                });
                // setOptions() redraws the previous data
                const data = wavesurfer.getDecodedData();
                if (data) {
                    void wavesurfer.getRenderer().render(data);
                }
            } catch {
                return false;
            }

            return true;
        };

        if (waveform?.peaks.length) {
            draw(waveform);

            return;
        }
        if (!decodable) {
            return;
        }
        const controller = new AbortController();
        decodeAudioPeaks(src, controller.signal)
            .then(data => !controller.signal.aborted && draw(data))
            .catch(() => false)
            .then(drawn => {
                if (!drawn && !controller.signal.aborted) {
                    setFailedSrc(src);
                }
            });

        return () => controller.abort();
    }, [wavesurfer, isReady, src, decodable, waveform]);

    // Autoplay follows visibility: play when shown, pause when scrolled away.
    useEffect(() => {
        const el = containerRef.current;
        if (!el || !wavesurfer || !autoPlay || !isReady) {
            return;
        }
        const observer = new IntersectionObserver(entries => {
            entries.forEach(e => {
                if (e.isIntersecting) {
                    // Rejected when the browser blocks autoplay before any
                    // interaction, or when pause() interrupts it
                    wavesurfer.play().catch(() => undefined);
                } else if (wavesurfer.isPlaying()) {
                    wavesurfer.pause();
                }
            });
        });
        observer.observe(el);

        return () => observer.disconnect();
    }, [wavesurfer, autoPlay, isReady]);

    useEffect(() => {
        if (!wavesurfer || !isReady || undefined === playing) {
            return;
        }
        if (playing) {
            // Rejected when the browser blocks autoplay before any interaction
            wavesurfer.play().catch(() => undefined);
        } else {
            wavesurfer.pause();
            wavesurfer.seekTo(0);
        }
    }, [wavesurfer, isReady, playing]);

    useEffect(() => {
        if (!wavesurfer) {
            return;
        }

        return wavesurfer.on('timeupdate', time =>
            onTimeUpdateRef.current?.(time)
        );
    }, [wavesurfer]);

    useEffect(() => {
        if (wavesurfer && isReady) {
            onDurationRef.current?.(wavesurfer.getDuration());
        }
    }, [wavesurfer, isReady]);

    const duration = wavesurfer && isReady ? wavesurfer.getDuration() : null;
    const playLabel = isPlaying
        ? t('player.pause', 'Pause')
        : t('player.play', 'Play');

    return (
        <div
            className={cn(
                'flex w-full items-center justify-center',
                controls && 'p-4',
                className
            )}
            data-testid="audio-player"
            data-playing={isPlaying || undefined}
        >
            <div className="flex w-full flex-col gap-2">
                <div
                    className="relative w-full overflow-hidden"
                    style={{minHeight: height}}
                >
                    <div
                        ref={containerRef}
                        className={cn('w-full', controls && 'cursor-pointer')}
                        aria-label={t('player.audio', 'Audio player')}
                    />
                    {!isReady ? (
                        <div className="absolute inset-0 flex items-center justify-center">
                            <Spinner />
                        </div>
                    ) : waveformUnavailable ? (
                        <div
                            className="pointer-events-none absolute inset-x-0 top-0 flex items-center justify-center gap-2 text-muted-foreground opacity-70"
                            style={{height}}
                            data-testid="audio-waveform-unavailable"
                        >
                            <AudioLinesIcon
                                className="size-5 shrink-0"
                                aria-hidden
                            />
                            <span
                                className={cn(
                                    'text-sm',
                                    !controls && 'sr-only'
                                )}
                            >
                                {t(
                                    'player.waveform_unavailable',
                                    'Waveform not available'
                                )}
                            </span>
                        </div>
                    ) : null}
                </div>
                {controls ? (
                    <div className="flex items-center justify-between gap-3 px-1">
                        <Button
                            variant="secondary"
                            size="icon"
                            onClick={() => void wavesurfer?.playPause()}
                            disabled={!wavesurfer || !isReady}
                            aria-label={playLabel}
                            title={playLabel}
                        >
                            {isPlaying ? <PauseIcon /> : <PlayIcon />}
                        </Button>
                        <div className="font-mono text-sm tabular-nums text-muted-foreground">
                            {duration !== null ? (
                                <>
                                    {formatTime(currentTime)} /{' '}
                                    {formatTime(duration)}
                                </>
                            ) : (
                                <span className="inline-block h-4 w-20 animate-pulse rounded bg-muted" />
                            )}
                        </div>
                    </div>
                ) : null}
            </div>
        </div>
    );
}
