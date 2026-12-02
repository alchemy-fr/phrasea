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

/** What the desktop app was asked to open */
export type OpenLocallyTarget = {
    label: string;
    renditionId?: string;
    file?: ApiFile;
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
    // Only the owner of the asset gets the URL of its source
    const source = asset.source?.url ? asset.source : undefined;
    const choices: OpenLocallyTarget[] = [
        ...(source
            ? [
                  {
                      label: t('asset.open_locally.source', 'Source file'),
                      file: source,
                  },
              ]
            : []),
        ...(renditions.data ?? [])
            .filter(r => r.file?.url)
            .map(r => ({
                label: r.displayName ?? r.name,
                renditionId: r.id,
                file: r.file,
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
                              : !asset.source
                                ? t(
                                      'asset.open_locally.help_no_source',
                                      'This asset has no source file. Renditions open read-only.'
                                  )
                                : t(
                                      'asset.open_locally.help',
                                      'Renditions open read-only: only the owner of the asset can edit its source file.'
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
                                            href={launched.file.url}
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
