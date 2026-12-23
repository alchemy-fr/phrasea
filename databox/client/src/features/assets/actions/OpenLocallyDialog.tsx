'use client';

import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery} from '@tanstack/react-query';
import {DownloadIcon, FileIcon, MonitorIcon} from 'lucide-react';
import type {ApiFile, Asset} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@alchemy/ui/ui/dialog';
import {Button} from '@alchemy/ui/ui/button';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {getAssetRenditions} from '@/lib/api/misc';
import {useConfig} from '@/lib/config/ConfigProvider';
import {buildOpenLocallyUrl} from '@/features/assets/openLocally';
import {getKnownFile, getSourceFile} from '@/features/assets/assetFiles';

/** What the desktop app was asked to open */
export type OpenLocallyTarget = {
    label: string;
    renditionId?: string;
    file?: ApiFile;
    /** Link of the API downloading the file, logged in the audit log */
    downloadUrl?: string | null;
};

/**
 * Opens the source or a rendition of an asset in the desktop app. The browser
 * cannot tell whether the app is installed: once the link is followed, the
 * dialog offers to install it, or to download the file instead.
 */
export function OpenLocallyDialog({
    open,
    onOpenChange,
    asset,
    launched: initialLaunched,
}: ModalProps & {
    asset: Asset;
    /** The link was already followed (rendition card) */
    launched?: OpenLocallyTarget;
}) {
    const {t} = useTranslation();
    const config = useConfig();
    const [launched, setLaunched] = useState(initialLaunched);
    const renditions = useQuery({
        // Not the key of the renditions tab, which caches another shape
        queryKey: ['open-locally-renditions', asset.id],
        queryFn: () => getAssetRenditions(asset.id),
        enabled: !launched,
    });
    // The source file opened for edition is sent back to Databox on each save:
    // offered to the editors of the asset who can read it. Otherwise the
    // rendition used as source opens read-only, like the other renditions.
    const sourceFile = getSourceFile(asset);
    const source =
        sourceFile?.url && asset.capabilities?.edit ? sourceFile : undefined;
    const sourceRenditionId = source ? asset.source?.id : undefined;
    const choices: OpenLocallyTarget[] = [
        ...(source
            ? [
                  {
                      label: t('asset.open_locally.source', 'Source file'),
                      file: source,
                      downloadUrl: renditions.data?.find(
                          r => r.id === sourceRenditionId
                      )?.downloadUrl,
                  },
              ]
            : []),
        ...(renditions.data ?? [])
            .filter(r => r.file?.url && r.id !== sourceRenditionId)
            .map(r => ({
                label: r.displayName ?? r.name,
                renditionId: r.id,
                file: r.file,
                downloadUrl: r.downloadUrl,
            })),
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent size="sm" data-testid="open-locally-dialog">
                <DialogHeader>
                    <DialogTitle>
                        {t('asset.open_locally.title', 'Open on my computer')}
                    </DialogTitle>
                    <DialogDescription>
                        {launched
                            ? t(
                                  'asset.open_locally.launched',
                                  'Databox Desktop opens "{{name}}".',
                                  {name: launched.label}
                              )
                            : source
                              ? t(
                                    'asset.open_locally.help_owner',
                                    'The source file is sent back to Databox each time you save it. Renditions open read-only.'
                                )
                              : !getKnownFile(asset)
                                ? t(
                                      'asset.open_locally.help_no_source',
                                      'This asset has no source file. Renditions open read-only.'
                                  )
                                : t(
                                      'asset.open_locally.help',
                                      'Renditions open read-only: the source file can only be edited by the editors of the asset who can read it.'
                                  )}
                    </DialogDescription>
                </DialogHeader>
                <DialogBody className="space-y-2">
                    {launched ? (
                        <>
                            <p className="text-sm">
                                {t(
                                    'asset.open_locally.nothing_opened',
                                    'Nothing opened?'
                                )}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                {config.desktopAppUrl ? (
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            href={config.desktopAppUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >
                                            <MonitorIcon />{' '}
                                            {t(
                                                'asset.open_locally.install',
                                                'Install the desktop app'
                                            )}
                                        </a>
                                    </Button>
                                ) : null}
                                {launched.file?.url ? (
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            href={
                                                launched.downloadUrl ??
                                                launched.file.url
                                            }
                                            download
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >
                                            <DownloadIcon />{' '}
                                            {t(
                                                'asset.open_locally.download',
                                                'Download the file'
                                            )}
                                        </a>
                                    </Button>
                                ) : null}
                            </div>
                        </>
                    ) : renditions.isLoading ? (
                        <Skeleton className="h-9" />
                    ) : choices.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'asset.open_locally.none',
                                'No file of this asset can be opened.'
                            )}
                        </p>
                    ) : (
                        choices.map(c => (
                            <Button
                                key={c.renditionId ?? 'source'}
                                variant={c.renditionId ? 'outline' : 'default'}
                                className="w-full justify-start"
                                asChild
                            >
                                {/* A link followed by the user's click: the browser hands it to the app */}
                                <a
                                    href={buildOpenLocallyUrl(
                                        config.apiUrl,
                                        asset.id,
                                        c.renditionId
                                    )}
                                    onClick={() => setLaunched(c)}
                                >
                                    <FileIcon /> {c.label}
                                </a>
                            </Button>
                        ))
                    )}
                </DialogBody>
            </DialogContent>
        </Dialog>
    );
}
