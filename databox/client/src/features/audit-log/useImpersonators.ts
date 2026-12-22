import {useMemo} from 'react';
import {useQueries} from '@tanstack/react-query';
import type {AuditLog, Page, User} from '@/types/api';
import {getUsers} from '@/lib/api/misc';

/** The impersonating admins of the entries, by id: those of each page are resolved at once */
export function useImpersonators(
    pages: Page<AuditLog>[]
): Record<string, User> {
    const queries = useQueries({
        queries: pages.map(page => {
            const ids = [
                ...new Set(
                    page.items
                        .map(l => l.impersonatorId)
                        .filter((id): id is string => !!id)
                ),
            ].sort();

            return {
                queryKey: ['users', 'ids', ids],
                queryFn: () => getUsers({ids}),
                enabled: ids.length > 0,
                staleTime: 300_000,
            };
        }),
    });

    return useMemo(() => {
        const index: Record<string, User> = {};
        queries.forEach(q =>
            q.data?.forEach(u => {
                index[u.id] = u;
            })
        );

        return index;
    }, [queries]);
}
