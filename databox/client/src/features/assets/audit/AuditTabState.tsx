import type {ReactNode} from 'react';
import {useTranslation} from 'react-i18next';
import {AlertTriangleIcon, RotateCwIcon} from 'lucide-react';
import {Button} from '@alchemy/ui/ui/button';
import {EmptyState, Skeleton} from '@alchemy/ui/ui/misc';

/** What a tab shows while its data loads or cannot be loaded, its content otherwise */
export function AuditTabState<T>({
    query,
    children,
}: {
    query: {
        data: T | undefined;
        isError: boolean;
        isFetching: boolean;
        refetch: () => unknown;
    };
    children: (data: T) => ReactNode;
}) {
    const {t} = useTranslation();

    if (query.data !== undefined) {
        return children(query.data);
    }

    if (query.isError) {
        return (
            <EmptyState
                testId="asset-audit-error"
                icon={<AlertTriangleIcon />}
                title={t(
                    'asset_audit.error',
                    'This information could not be loaded'
                )}
                action={
                    <Button
                        variant="outline"
                        size="sm"
                        loading={query.isFetching}
                        onClick={() => query.refetch()}
                    >
                        <RotateCwIcon /> {t('common.retry', 'Retry')}
                    </Button>
                }
            />
        );
    }

    return (
        <div
            className="space-y-2"
            role="status"
            aria-label={t('common.loading', 'Loading…')}
        >
            <Skeleton className="h-10" />
            <Skeleton className="h-10" />
            <Skeleton className="h-10" />
        </div>
    );
}

export function AuditSection({
    title,
    count,
    children,
    testId,
}: {
    title: string;
    count?: number;
    children: ReactNode;
    testId?: string;
}) {
    return (
        <section className="space-y-2" data-testid={testId}>
            <h3 className="text-sm font-semibold">
                {title}
                {count !== undefined ? (
                    <span className="ml-1.5 font-normal text-muted-foreground">
                        {count}
                    </span>
                ) : null}
            </h3>
            {children}
        </section>
    );
}

export function AuditNote({children}: {children: ReactNode}) {
    return <p className="text-xs text-muted-foreground">{children}</p>;
}
