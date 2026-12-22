import {useTranslation} from 'react-i18next';
import type {TFunction} from 'i18next';
import Link from 'next/link';
import {
    CopyIcon,
    ExternalLinkIcon,
    KeyRoundIcon,
    LinkIcon,
    SendIcon,
    ShoppingBasketIcon,
} from 'lucide-react';
import {toast} from 'sonner';
import type {
    Asset,
    AssetAudit,
    AssetAuditBasket,
    AssetAuditPublication,
    AssetAuditShare,
    Collection,
} from '@/types/api';
import {CollectionChip} from '@/components/chips';
import {routes} from '@/lib/routes';
import {getUserDisplayName} from '@/lib/users';
import {formatDateTime} from '@/lib/utils/format';
import {Badge} from '@alchemy/ui/ui/misc';
import {Button} from '@alchemy/ui/ui/button';
import {copyToClipboard, isHttpUrl} from '@alchemy/ui/utils/misc';
import {toastError} from '@alchemy/ui/utils/errors';
import {AuditNote, AuditSection, AuditTabState} from './AuditTabState';
import {useAssetAudit} from './useAssetAudit';

/** Where the asset is: share links, Expose publications, baskets, collections and stories */
export function DistributionTab({asset}: {asset: Asset}) {
    const audit = useAssetAudit(asset.id);

    return (
        <AuditTabState query={audit}>
            {data => <Distribution asset={asset} audit={data} />}
        </AuditTabState>
    );
}

function Distribution({asset, audit}: {asset: Asset; audit: AssetAudit}) {
    const {t} = useTranslation();
    const activeLinks = audit.shares.filter(
        s => s.status === 'active' && s.delivered
    ).length;
    const published = audit.publications.filter(
        p => p.state === 'published'
    ).length;
    const basketCount = audit.baskets.length + audit.hiddenBasketCount;
    const collections = asset.collections ?? [];
    const stories = collections.filter(c => c.storyAsset);

    return (
        <div className="space-y-6 pb-2" data-testid="asset-audit-distribution">
            <ul className="grid gap-2 sm:grid-cols-3">
                <SummaryItem
                    icon={<LinkIcon />}
                    value={activeLinks}
                    label={t('asset_audit.summary.active_links', {
                        count: activeLinks,
                        defaultValue_one: 'active link',
                        defaultValue_other: 'active links',
                    })}
                />
                <SummaryItem
                    icon={<SendIcon />}
                    value={published}
                    label={t('asset_audit.summary.publications', {
                        count: published,
                        defaultValue_one: 'Expose publication',
                        defaultValue_other: 'Expose publications',
                    })}
                />
                <SummaryItem
                    icon={<ShoppingBasketIcon />}
                    value={basketCount}
                    label={t('asset_audit.summary.baskets', {
                        count: basketCount,
                        defaultValue_one: 'basket',
                        defaultValue_other: 'baskets',
                    })}
                />
            </ul>

            <AuditSection
                title={t('asset_audit.shares.title', 'Share links')}
                count={audit.shares.length}
                testId="asset-audit-shares"
            >
                {audit.shares.length ? (
                    <ul className="divide-y rounded-md border">
                        {audit.shares.map(share => (
                            <ShareRow key={share.id} share={share} />
                        ))}
                    </ul>
                ) : (
                    <Empty>
                        {t(
                            'asset_audit.shares.empty',
                            'No share link holds this asset.'
                        )}
                    </Empty>
                )}
            </AuditSection>

            <AuditSection
                title={t(
                    'asset_audit.publications.title',
                    'Expose publications'
                )}
                count={audit.publications.length}
                testId="asset-audit-publications"
            >
                {audit.publications.length ? (
                    <ul className="divide-y rounded-md border">
                        {audit.publications.map((publication, i) => (
                            <PublicationRow
                                key={`${publication.id}-${i}`}
                                publication={publication}
                            />
                        ))}
                    </ul>
                ) : (
                    <Empty>
                        {t(
                            'asset_audit.publications.empty',
                            'No synchronized publication holds this asset.'
                        )}
                    </Empty>
                )}
                <AuditNote>
                    {t(
                        'asset_audit.publications.note',
                        'The Expose publications are deduced from the synchronized baskets. Those of an automation or of a stopped synchronization are not listed.'
                    )}
                </AuditNote>
            </AuditSection>

            <AuditSection
                title={t('asset_audit.baskets.title', 'Baskets')}
                count={basketCount}
                testId="asset-audit-baskets"
            >
                {audit.baskets.length ? (
                    <ul className="divide-y rounded-md border">
                        {audit.baskets.map(basket => (
                            <BasketRow key={basket.id} basket={basket} />
                        ))}
                    </ul>
                ) : basketCount === 0 ? (
                    <Empty>
                        {t(
                            'asset_audit.baskets.empty',
                            'No basket holds this asset.'
                        )}
                    </Empty>
                ) : null}
                {audit.hiddenBasketCount > 0 ? (
                    <AuditNote>
                        {t('asset_audit.baskets.hidden', {
                            count: audit.hiddenBasketCount,
                            defaultValue_one:
                                '+ {{count}} basket you cannot see',
                            defaultValue_other:
                                '+ {{count}} baskets you cannot see',
                        })}
                    </AuditNote>
                ) : null}
            </AuditSection>

            <CollectionSection
                title={t('asset_audit.collections.title', 'Collections')}
                empty={t(
                    'asset_audit.collections.empty',
                    'The asset is in no collection you can see.'
                )}
                collections={collections.filter(c => !c.storyAsset)}
            />
            {stories.length ? (
                <CollectionSection
                    title={t('asset_audit.stories.title', 'Stories')}
                    collections={stories}
                />
            ) : null}
        </div>
    );
}

function SummaryItem({
    icon,
    value,
    label,
}: {
    icon: React.ReactNode;
    value: number;
    label: string;
}) {
    return (
        <li className="flex items-center gap-2 rounded-md border bg-card px-3 py-2 text-sm [&>svg]:size-4 [&>svg]:shrink-0 [&>svg]:text-muted-foreground">
            {icon}
            <span>
                <span className="font-semibold">{value}</span> {label}
            </span>
        </li>
    );
}

function Empty({children}: {children: React.ReactNode}) {
    return <p className="text-sm text-muted-foreground">{children}</p>;
}

function CollectionSection({
    title,
    empty,
    collections,
}: {
    title: string;
    empty?: string;
    collections: Collection[];
}) {
    return (
        <AuditSection title={title} count={collections.length}>
            {collections.length ? (
                <ul className="flex flex-wrap gap-1.5">
                    {collections.map(c => (
                        <li key={c.id} className="max-w-full">
                            <Link
                                href={
                                    c.storyAsset
                                        ? routes.assetView(c.storyAsset.id)
                                        : routes.collectionManage(c.id)
                                }
                                scroll={false}
                                className="block rounded-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                <CollectionChip collection={c} absolute />
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : (
                <Empty>{empty}</Empty>
            )}
        </AuditSection>
    );
}

function shareStatusBadge(share: AssetAuditShare, t: TFunction) {
    switch (share.status) {
        case 'disabled':
            return (
                <Badge variant="muted">
                    {t('asset_audit.share.status.disabled', 'Disabled')}
                </Badge>
            );
        case 'expired':
            return (
                <Badge variant="muted">
                    {t('asset_audit.share.status.expired', 'Expired')}
                </Badge>
            );
        case 'not_started':
            return (
                <Badge variant="outline">
                    {t('asset_audit.share.status.not_started', 'Scheduled')}
                </Badge>
            );
        case 'active':
            return (
                <Badge variant="success">
                    {t('asset_audit.share.status.active', 'Active')}
                </Badge>
            );
    }
}

function ShareRow({share}: {share: AssetAuditShare}) {
    const {t, i18n} = useTranslation();
    const date = (value: string) =>
        formatDateTime(value, 'medium', i18n.language);
    const {url} = share;
    const facts = [
        share.owner
            ? t('asset_audit.share.owner', 'Shared by {{name}}', {
                  name: getUserDisplayName(share.owner),
              })
            : undefined,
        share.createdAt
            ? t('asset_audit.share.created', 'Created {{date}}', {
                  date: date(share.createdAt),
              })
            : undefined,
        share.startsAt
            ? t('asset_audit.share.starts', 'From {{date}}', {
                  date: date(share.startsAt),
              })
            : undefined,
        share.expiresAt
            ? t('asset_audit.share.expires', 'Until {{date}}', {
                  date: date(share.expiresAt),
              })
            : undefined,
        t('asset_audit.share.assets', {
            count: share.assetCount,
            defaultValue_one: '{{count}} asset',
            defaultValue_other: '{{count}} assets',
        }),
        share.renditionsRestricted
            ? t('asset_audit.share.renditions', 'Renditions: {{names}}', {
                  names:
                      share.renditionDefinitions.join(', ') ||
                      t('common.none', 'None'),
              })
            : undefined,
    ].filter(Boolean);

    return (
        <li
            data-testid="asset-audit-share"
            className="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 text-sm"
        >
            <div className="min-w-0 flex-1 basis-56 space-y-1">
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="font-medium break-words">
                        {share.name ||
                            t('asset_audit.share.unnamed', 'Unnamed link')}
                    </span>
                    {shareStatusBadge(share, t)}
                    {share.hasPassword ? (
                        <Badge variant="outline">
                            <KeyRoundIcon />
                            {t('asset_audit.share.password', 'Password')}
                        </Badge>
                    ) : null}
                    {!share.delivered ? (
                        <Badge variant="warning">
                            {t(
                                'asset_audit.share.not_delivered',
                                'Asset not served'
                            )}
                        </Badge>
                    ) : null}
                </div>
                <Facts items={facts} />
            </div>
            {url ? (
                <Button
                    variant="outline"
                    size="sm"
                    onClick={async () => {
                        try {
                            await copyToClipboard(url);
                            toast.success(t('common.copied', 'Copied!'));
                        } catch (e) {
                            toastError(e);
                        }
                    }}
                >
                    <CopyIcon /> {t('share.copy_link', 'Copy link')}
                </Button>
            ) : null}
        </li>
    );
}

function Facts({items}: {items: (string | undefined)[]}) {
    return (
        <p className="text-xs break-words text-muted-foreground">
            {items.join(' · ')}
        </p>
    );
}

function publicationStateBadge(
    state: AssetAuditPublication['state'],
    t: TFunction
) {
    switch (state) {
        case 'published':
            return (
                <Badge variant="success">
                    {t('asset_audit.publication.state.published', 'Published')}
                </Badge>
            );
        case 'refused':
            return (
                <Badge variant="destructive">
                    {t('asset_audit.publication.state.refused', 'Refused')}
                </Badge>
            );
        case 'not_published':
            return (
                <Badge variant="muted">
                    {t(
                        'asset_audit.publication.state.not_published',
                        'Not published: no source file'
                    )}
                </Badge>
            );
        case 'unknown':
            return (
                <Badge variant="outline">
                    {t(
                        'asset_audit.publication.state.unknown',
                        'Unknown state'
                    )}
                </Badge>
            );
    }
}

function PublicationRow({publication}: {publication: AssetAuditPublication}) {
    const {t, i18n} = useTranslation();
    const facts = [
        publication.user
            ? t('asset_audit.publication.user', 'Synchronized by {{name}}', {
                  name: getUserDisplayName(publication.user),
              })
            : undefined,
        publication.createdAt
            ? formatDateTime(publication.createdAt, 'medium', i18n.language)
            : undefined,
        publication.basket
            ? t('asset_audit.publication.basket', 'Basket: {{name}}', {
                  name: publication.basket.name,
              })
            : t(
                  'asset_audit.publication.hidden_basket',
                  'From a basket you cannot see'
              ),
    ].filter(Boolean);

    return (
        <li
            data-testid="asset-audit-publication"
            className="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 text-sm"
        >
            <div className="min-w-0 flex-1 basis-56 space-y-1">
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="font-medium break-all">
                        {publication.title || publication.id}
                    </span>
                    {publicationStateBadge(publication.state, t)}
                </div>
                {publication.reason ? (
                    <p className="text-xs break-words text-destructive">
                        {publication.reason}
                    </p>
                ) : null}
                <Facts items={facts} />
            </div>
            {isHttpUrl(publication.url) ? (
                <Button variant="outline" size="sm" asChild>
                    <a
                        href={publication.url}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <ExternalLinkIcon />{' '}
                        {t('asset_audit.publication.open', 'Open in Expose')}
                    </a>
                </Button>
            ) : null}
        </li>
    );
}

function BasketRow({basket}: {basket: AssetAuditBasket}) {
    const {t, i18n} = useTranslation();
    const facts = [
        basket.owner
            ? t('asset_audit.basket.owner', 'Owned by {{name}}', {
                  name: getUserDisplayName(basket.owner),
              })
            : undefined,
        basket.addedAt
            ? t('asset_audit.basket.added', 'Added {{date}}', {
                  date: formatDateTime(basket.addedAt, 'medium', i18n.language),
              })
            : undefined,
    ].filter(Boolean);

    return (
        <li
            data-testid="asset-audit-basket"
            className="space-y-1 px-3 py-2 text-sm"
        >
            <div className="flex flex-wrap items-center gap-1.5">
                <Link
                    href={routes.basketView(basket.id)}
                    className="font-medium break-words hover:underline"
                >
                    {basket.name}
                </Link>
                {basket.archived ? (
                    <Badge variant="muted">
                        {t('asset_audit.basket.archived', 'Archived')}
                    </Badge>
                ) : null}
            </div>
            <Facts items={facts} />
        </li>
    );
}
