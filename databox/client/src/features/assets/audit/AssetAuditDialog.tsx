'use client';

import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import type {Asset} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@alchemy/ui/ui/dialog';
import {
    Tabs,
    TabsContent,
    UnderlineTabsList,
    UnderlineTabsTrigger,
} from '@alchemy/ui/ui/misc';
import {AccessTab} from './AccessTab';
import {DistributionTab} from './DistributionTab';
import {DownloadsTab} from './DownloadsTab';
import {HistoryTab} from './HistoryTab';

const TABS = [
    {id: 'distribution', Content: DistributionTab},
    {id: 'access', Content: AccessTab},
    {id: 'history', Content: HistoryTab},
    {id: 'downloads', Content: DownloadsTab},
] as const;

/**
 * Where an asset is, who may see it and what happened to it, for the users
 * managing its permissions. A tab loads its data once it is opened.
 */
export function AssetAuditDialog({
    open,
    onOpenChange,
    asset,
}: ModalProps & {asset: Asset}) {
    const {t} = useTranslation();
    const [tab, setTab] = useState<string>(TABS[0].id);
    const labels: Record<(typeof TABS)[number]['id'], string> = {
        distribution: t('asset_audit.tab.distribution', 'Distribution'),
        access: t('asset_audit.tab.access', 'Access'),
        history: t('asset_audit.tab.history', 'History'),
        downloads: t('asset_audit.tab.downloads', 'Downloads'),
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                size="xl"
                className="p-4 sm:h-[85dvh] sm:p-6"
                data-testid="asset-audit-dialog"
            >
                <DialogHeader className="pr-8">
                    <DialogTitle className="leading-tight break-words">
                        {asset.name
                            ? t('asset_audit.title_of', 'Audit of “{{name}}”', {
                                  name: asset.name,
                              })
                            : t('asset_audit.title', 'Audit of the asset')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'asset_audit.description',
                            'Where the asset is, who can see it and what happened to it.'
                        )}
                    </DialogDescription>
                </DialogHeader>
                <Tabs
                    value={tab}
                    onValueChange={setTab}
                    className="flex min-h-0 flex-1 flex-col gap-3"
                >
                    <UnderlineTabsList className="shrink-0">
                        {TABS.map(({id}) => (
                            <UnderlineTabsTrigger
                                key={id}
                                value={id}
                                data-testid={`asset-audit-tab-${id}`}
                                className="focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
                            >
                                {labels[id]}
                            </UnderlineTabsTrigger>
                        ))}
                    </UnderlineTabsList>
                    <DialogBody className="-mx-4 px-4 sm:-mx-6 sm:px-6">
                        {TABS.map(({id, Content}) => (
                            <TabsContent
                                key={id}
                                value={id}
                                className="focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <Content asset={asset} />
                            </TabsContent>
                        ))}
                    </DialogBody>
                </Tabs>
            </DialogContent>
        </Dialog>
    );
}
