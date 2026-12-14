'use client';

import Link from 'next/link';
import {useTranslation} from 'react-i18next';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {cn} from '@alchemy/ui/utils/cn';
import {routes} from '@/lib/routes';
import {getSourceFile} from '@/features/assets/assetFiles';
import {FaceCrop} from './FaceCrop';
import {useReferenceFaces} from './useReferenceFaces';

/**
 * A few reference faces of a person, cropped, to compare a face with: each
 * one opens its asset (when `linked`). The references may all be on assets
 * the user cannot read, hence the empty state.
 */
export function ReferenceFaces({
    definitionId,
    entityId,
    limit,
    size,
    enabled = true,
    exclude,
    showEmpty = false,
    linked = true,
    className,
}: {
    /** The face attribute definition */
    definitionId: string | undefined;
    /** The person */
    entityId: string | undefined;
    limit: number;
    /** Side of a crop, in pixels */
    size: number;
    enabled?: boolean;
    /** The face being compared (an attribute ID) */
    exclude?: string;
    /** Tells when the person has no reference face to show */
    showEmpty?: boolean;
    /** Off inside an element already acting on a click (an option of a list) */
    linked?: boolean;
    className?: string;
}) {
    const {t} = useTranslation();
    const {data, isPending} = useReferenceFaces({
        definitionId,
        entityId,
        limit,
        enabled,
        exclude,
    });

    if (isPending) {
        return enabled && definitionId && entityId ? (
            <div className={cn('flex gap-1', className)}>
                {Array.from({length: limit}, (_, i) => (
                    <Skeleton
                        key={i}
                        className="shrink-0 rounded"
                        style={{width: size, height: size}}
                    />
                ))}
            </div>
        ) : null;
    }

    if (!data || data.length === 0) {
        return showEmpty ? (
            <p
                className="text-xs text-muted-foreground"
                data-testid="face-references-empty"
            >
                {t('faces.no_reference', 'No reference face available')}
            </p>
        ) : null;
    }

    return (
        <div
            className={cn('flex gap-1', className)}
            data-testid="face-references"
        >
            {data.map(({id, asset, box}) => {
                const name =
                    asset.name ?? getSourceFile(asset)?.fileName ?? asset.id;
                const crop = (
                    <FaceCrop
                        asset={asset}
                        box={box}
                        size={size}
                        className="rounded"
                    />
                );

                return linked ? (
                    <Link
                        key={id}
                        href={routes.assetView(asset.id)}
                        title={name}
                        aria-label={name}
                        className="shrink-0 rounded focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        data-testid="face-reference"
                    >
                        {crop}
                    </Link>
                ) : (
                    <span
                        key={id}
                        title={name}
                        className="shrink-0"
                        data-testid="face-reference"
                    >
                        {crop}
                    </span>
                );
            })}
        </div>
    );
}
