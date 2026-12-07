'use client';

import {useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import type {ESDebug} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@alchemy/ui/ui/dialog';
import {Button} from '@alchemy/ui/ui/button';
import {Spinner} from '@alchemy/ui/ui/loader';
import {CopyButton} from '@/components/ui/copy-button';
import {profileSearchAssets} from '@/lib/api/assets';
import {isAbortError} from '@/lib/api/http';
import {ProfileGroup, ProfileRow, summarizeProfile} from './esProfile';

// Keep 3 significant decimals for sub-millisecond ES timings, whole ms above.
const formatMs = (ms: number): string =>
    ms < 1 ? ms.toFixed(3) : ms < 100 ? ms.toFixed(1) : String(Math.round(ms));

export function DebugEsDialog({
    open,
    onOpenChange,
    debug,
}: ModalProps & {debug: ESDebug}) {
    const {t} = useTranslation();
    const json = JSON.stringify(debug.query, null, 2);
    const [profiled, setProfiled] = useState<ESDebug>();
    const [profiling, setProfiling] = useState(false);
    const [error, setError] = useState<string>();
    const controller = useRef<AbortController | null>(null);

    useEffect(() => () => controller.current?.abort(), []);

    const replay = async () => {
        controller.current?.abort();
        const ctrl = new AbortController();
        controller.current = ctrl;
        setProfiling(true);
        setError(undefined);
        try {
            setProfiled(await profileSearchAssets(debug.request, ctrl.signal));
        } catch (e: any) {
            if (!isAbortError(e)) {
                setError(e?.message ?? String(e));
            }
        } finally {
            if (!ctrl.signal.aborted) {
                setProfiling(false);
            }
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent size="lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('search.debug', 'Search debug')}
                    </DialogTitle>
                </DialogHeader>
                <DialogBody>
                    <div className="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                        <Timings debug={debug} />
                        <span className="ml-auto flex items-center gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={replay}
                                disabled={profiling}
                            >
                                {profiling ? <Spinner /> : null}
                                {t(
                                    'search.debug.replay_profile',
                                    'Replay with profile'
                                )}
                            </Button>
                            <CopyButton
                                value={json}
                                label={t('common.copy', 'Copy')}
                            />
                        </span>
                    </div>
                    {error ? (
                        <p className="mb-3 text-sm text-destructive">{error}</p>
                    ) : null}
                    {profiled?.profile ? (
                        <ProfileSection debug={profiled} />
                    ) : null}
                    <pre
                        className={`${profiled ? 'max-h-[30vh]' : 'max-h-[60vh]'} overflow-auto rounded-md bg-muted p-3 font-mono text-xs`}
                    >
                        {json}
                    </pre>
                </DialogBody>
            </DialogContent>
        </Dialog>
    );
}

function Timings({debug}: {debug: ESDebug}) {
    const {t} = useTranslation();
    const {timings} = debug;

    return (
        <span className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
            {null !== timings.took ? (
                <span
                    title={t(
                        'search.debug.took_hint',
                        'Time Elasticsearch reports having spent on the search'
                    )}
                >
                    {t('search.debug.took', 'Elasticsearch: {{ms}} ms', {
                        ms: formatMs(timings.took),
                    })}
                </span>
            ) : null}
            <span
                title={t(
                    'search.debug.round_trip_hint',
                    'HTTP round trips between the API and Elasticsearch, network and decoding included'
                )}
            >
                {t('search.debug.round_trip', 'Round trip: {{ms}} ms', {
                    ms: formatMs(timings.es),
                })}
            </span>
            <span
                title={t(
                    'search.debug.search_time_hint',
                    'The Elasticsearch requests, then the loading and the access check of the hits by the API'
                )}
            >
                {t('search.debug.search_time', 'API search: {{ms}} ms', {
                    ms: formatMs(timings.search),
                })}
            </span>
            <span
                title={t(
                    'search.debug.total_time_hint',
                    'The whole response, as seen by the browser'
                )}
            >
                {t('search.debug.total_time', 'Total: {{ms}} ms', {
                    ms: formatMs(debug.totalResponseTime),
                })}
            </span>
        </span>
    );
}

function ProfileSection({debug}: {debug: ESDebug}) {
    const {t} = useTranslation();
    const summary = useMemo(
        () => summarizeProfile(debug.profile!),
        [debug.profile]
    );
    const groupLabels: Record<ProfileGroup, string> = {
        query: t('search.debug.profile.query', 'Query'),
        aggregation: t('search.debug.profile.aggregations', 'Aggregations'),
        fetch: t('search.debug.profile.fetch', 'Fetch'),
    };

    return (
        <section className="mb-3 rounded-md border p-3">
            <div className="mb-2 flex flex-wrap items-center gap-x-4 gap-y-2">
                <h3 className="text-sm font-medium">
                    {t(
                        'search.debug.profile.title',
                        'Profile ({{count}} shards)',
                        {count: summary.shards}
                    )}
                </h3>
                <Timings debug={debug} />
                <span className="ml-auto">
                    <CopyButton
                        value={JSON.stringify(debug.profile, null, 2)}
                        label={t('search.debug.profile.copy', 'Copy profile')}
                    />
                </span>
            </div>
            <div className="max-h-[35vh] overflow-auto">
                <table className="w-full text-xs">
                    <thead className="sticky top-0 bg-background text-muted-foreground">
                        <tr>
                            <th className="py-1 text-left font-medium">
                                {t('search.debug.profile.step', 'Step')}
                            </th>
                            <th className="py-1 pl-3 text-right font-medium whitespace-nowrap">
                                {t(
                                    'search.debug.profile.slowest_shard',
                                    'Slowest shard (ms)'
                                )}
                            </th>
                            <th className="py-1 pl-3 text-right font-medium whitespace-nowrap">
                                {t(
                                    'search.debug.profile.all_shards',
                                    'All shards (ms)'
                                )}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {summary.rows.map((row, i) => (
                            <ProfileRowLines
                                key={row.key}
                                groupLabel={
                                    summary.rows[i - 1]?.group !== row.group
                                        ? groupLabels[row.group]
                                        : undefined
                                }
                                row={row}
                            />
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

function ProfileRowLines({
    row,
    groupLabel,
}: {
    row: ProfileRow;
    groupLabel?: string;
}) {
    return (
        <>
            {groupLabel ? (
                <tr>
                    <th colSpan={3} className="pt-2 pb-1 text-left font-medium">
                        {groupLabel}
                    </th>
                </tr>
            ) : null}
            <tr className="border-t align-top">
                <td
                    className="py-1 font-mono break-all"
                    style={{paddingLeft: `${row.depth}rem`}}
                >
                    {row.label}
                </td>
                <td className="py-1 pl-3 text-right tabular-nums">
                    {formatMs(row.maxMs)}
                </td>
                <td className="py-1 pl-3 text-right tabular-nums">
                    {formatMs(row.totalMs)}
                </td>
            </tr>
        </>
    );
}
