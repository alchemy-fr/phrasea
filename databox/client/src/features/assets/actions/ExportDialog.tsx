'use client';

import {useMemo, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQueries, useQuery} from '@tanstack/react-query';
import {DownloadIcon} from 'lucide-react';
import type {Asset, RenditionDefinition, Workspace} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {FormDialog} from '@alchemy/ui/modals/FormDialog';
import {Checkbox, LabeledControl} from '@alchemy/ui/ui/controls';
import {InlineLoader} from '@alchemy/ui/ui/loader';
import {exportAssets, getRenditionDefinitions} from '@/lib/api/misc';
import {fetchAllPages} from '@/lib/api/hydra';
import {getWorkspace, signWorkspaceTerms} from '@/lib/api/collections';
import {useCollectionStore} from '@/features/collections/collectionStore';
import {TermsContent} from '@/features/share/ShareTerms';
import {useExportStore} from '@/features/assets/exportStore';
import {downloadUrl} from '@alchemy/ui/utils/misc';
import {AssetEvent, EventCategory, track} from '@/lib/analytics/events';
import {effectiveClip, hasClip} from '@/features/clip/clip';

/** The API accepts at most 100 assets per request */
const ASSET_CHUNK_SIZE = 50;

/**
 * The definitions offered for the export of these assets: those the asset
 * policies hide on every asset of their workspace are left out. The assets go
 * by chunks, each with the workspaces of its assets only, so that the union of
 * the chunks lists a definition as soon as one asset delivers it.
 */
async function getExportableRenditionDefinitions(
    assets: Pick<Asset, 'id' | 'workspace'>[]
): Promise<RenditionDefinition[]> {
    const workspaceByAsset = new Map(assets.map(a => [a.id, a.workspace.id]));
    const assetIds = [...workspaceByAsset.keys()];
    const chunks: string[][] = [];
    for (let i = 0; i < assetIds.length; i += ASSET_CHUNK_SIZE) {
        chunks.push(assetIds.slice(i, i + ASSET_CHUNK_SIZE));
    }

    const pages = await Promise.all(
        chunks.map(ids =>
            fetchAllPages(
                getRenditionDefinitions({
                    workspaceIds: [
                        ...new Set(ids.map(id => workspaceByAsset.get(id)!)),
                    ],
                    assetIds: ids,
                    limit: 100,
                }),
                url => getRenditionDefinitions({url})
            )
        )
    );

    const byId = new Map<string, RenditionDefinition>();
    pages.flat().forEach(d => byId.set(d.id, d));

    // The order of the API, across the chunks
    return [...byId.values()].sort(
        (a, b) =>
            b.priority - a.priority ||
            a.name.localeCompare(b.name) ||
            a.id.localeCompare(b.id)
    );
}

export function ExportDialog({
    open,
    onOpenChange,
    resolve,
    assets,
}: ModalProps<string[]> & {assets: Asset[]}) {
    const {t} = useTranslation();
    const [selected, setSelected] = useState<string[]>([]);
    const [ignoreRoi, setIgnoreRoi] = useState(false);
    const [acceptedTerms, setAcceptedTerms] = useState<Record<string, boolean>>(
        {}
    );
    const addExport = useExportStore(s => s.add);
    const workspaceIds = useMemo(
        () => [...new Set(assets.map(a => a.workspace.id))],
        [assets]
    );
    // Basket items are exported as such: their clip applies to the files,
    // in place of the region of interest of their asset
    const basketItemIds = assets.every(a => !!a.basketItemId)
        ? assets.map(a => a.basketItemId!)
        : undefined;
    const hasClips = assets.some(a =>
        hasClip(basketItemIds ? effectiveClip(a) : a.roi)
    );

    // Basket items of the same asset count once
    const assetIds = useMemo(
        () => [...new Set(assets.map(a => a.id))].sort(),
        [assets]
    );

    const definitions = useQuery({
        queryKey: ['rendition-definitions', 'export', assetIds],
        queryFn: () => getExportableRenditionDefinitions(assets),
    });

    // Terms of the exported assets' workspaces, to sign before exporting
    const workspaces = useQueries({
        queries: workspaceIds.map(id => ({
            queryKey: ['workspace', id],
            queryFn: () => getWorkspace(id),
            // The signature status may have changed since cached
            staleTime: 0,
        })),
    });
    const workspacesLoading = workspaces.some(q => q.isLoading);
    const unsignedTerms = workspaces.flatMap(({data: w}) =>
        w?.terms && (w.terms.text || w.terms.pdfUrl) && w.terms.signed === false
            ? [{workspace: w, terms: w.terms}]
            : []
    );
    const allTermsAccepted = unsignedTerms.every(
        ({workspace}) => acceptedTerms[workspace.id]
    );

    const byWorkspace = useMemo(() => {
        const index: Record<
            string,
            {name: string; defs: RenditionDefinition[]}
        > = {};
        definitions.data?.forEach(rd => {
            const ws = rd.workspace as Workspace;
            const id = typeof ws === 'string' ? ws : ws.id;
            const name =
                typeof ws === 'string' ? ws : (ws.displayName ?? ws.name);
            (index[id] ??= {name, defs: []}).defs.push(rd);
        });

        return index;
    }, [definitions.data]);

    const submit = async () => {
        if (unsignedTerms.length > 0) {
            await Promise.all(
                unsignedTerms.map(({workspace}) =>
                    signWorkspaceTerms(workspace.id)
                )
            );
            void useCollectionStore
                .getState()
                .refreshWorkspaces(
                    unsignedTerms.map(({workspace}) => workspace.id)
                )
                .catch(() => undefined);
        }

        const exp = await exportAssets({
            ...(basketItemIds
                ? {basketAssets: basketItemIds}
                : {assets: assets.map(a => a.id)}),
            renditions: selected,
            ...(hasClips && ignoreRoi ? {ignoreRoi: true} : {}),
        });
        addExport(exp);
        track(
            EventCategory.Asset,
            assets.length === 1 ? AssetEvent.Download : AssetEvent.Export,
            {value: assets.length}
        );
        if (exp.downloadUrl) {
            downloadUrl(exp.downloadUrl);
        }
        resolve?.(selected);
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t('export.dialog.title', 'Export {{count}} assets', {
                count: assets.length,
            })}
            description={t(
                'export.dialog.help',
                'Select the renditions to include in the export.'
            )}
            submitLabel={t('export.dialog.submit', 'Export')}
            submitIcon={<DownloadIcon />}
            canSubmit={
                selected.length > 0 && !workspacesLoading && allTermsAccepted
            }
            bodyClassName="space-y-4"
            onSubmit={submit}
        >
            {definitions.isLoading ? <InlineLoader /> : null}
            {hasClips ? (
                <div className="space-y-1">
                    <LabeledControl
                        label={t(
                            'export.dialog.ignore_roi',
                            'Export the whole files (ignore the regions of interest and the extracts)'
                        )}
                    >
                        <Checkbox
                            checked={ignoreRoi}
                            onCheckedChange={v => setIgnoreRoi(v === true)}
                            data-testid="export-ignore-roi"
                        />
                    </LabeledControl>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'export.dialog.roi_applied',
                            'By default, the regions of interest of the assets, and the extracts of the basket items in their place, are applied: the exported files are cut and cropped.'
                        )}
                    </p>
                </div>
            ) : null}
            {Object.entries(byWorkspace).map(([wsId, {name, defs}]) => (
                <div key={wsId}>
                    {workspaceIds.length > 1 ? (
                        <h4 className="mb-1 text-xs font-semibold text-muted-foreground uppercase">
                            {name}
                        </h4>
                    ) : null}
                    <div className="space-y-1.5">
                        {defs.map(d => (
                            <LabeledControl
                                key={d.id}
                                label={d.displayName ?? d.name}
                            >
                                <Checkbox
                                    checked={selected.includes(d.id)}
                                    onCheckedChange={v =>
                                        setSelected(prev =>
                                            v
                                                ? [...prev, d.id]
                                                : prev.filter(x => x !== d.id)
                                        )
                                    }
                                />
                            </LabeledControl>
                        ))}
                    </div>
                </div>
            ))}
            {unsignedTerms.map(({workspace: w, terms}) => (
                <section
                    key={w.id}
                    className="space-y-2"
                    data-testid="export-terms"
                >
                    <h4 className="text-xs font-semibold text-muted-foreground uppercase">
                        {t(
                            'export.dialog.terms.title',
                            'Terms & Conditions — {{workspace}}',
                            {workspace: w.displayName ?? w.name}
                        )}
                    </h4>
                    <TermsContent terms={terms} />
                    <LabeledControl
                        label={t(
                            'export.dialog.terms.accept',
                            'I have read and accept the Terms & Conditions (version {{version}})',
                            {version: terms.version}
                        )}
                    >
                        <Checkbox
                            checked={acceptedTerms[w.id] ?? false}
                            onCheckedChange={v =>
                                setAcceptedTerms(prev => ({
                                    ...prev,
                                    [w.id]: v === true,
                                }))
                            }
                        />
                    </LabeledControl>
                </section>
            ))}
        </FormDialog>
    );
}
