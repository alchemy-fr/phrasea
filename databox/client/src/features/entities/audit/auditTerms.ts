import type {EntityListAuditAlert, EntityListAuditTerm} from '@/types/api';

export const AUDIT_ALERTS: EntityListAuditAlert[] = [
    'unused',
    'few_examples',
    'low_diversity',
    'heterogeneous',
    'often_declined',
    'duplicate',
];

export type AuditSortField =
    'value' | 'score' | 'examples' | 'diversity' | 'acceptance' | 'declined';

export type AuditSort = {field: AuditSortField; desc: boolean};

export const DEFAULT_AUDIT_SORT: AuditSort = {field: 'score', desc: false};

/**
 * The terms holding the alert (any when null) whose label contains the
 * query, sorted; the measures not measured come last whatever the direction.
 */
export function selectAuditTerms(
    terms: EntityListAuditTerm[],
    {
        alert,
        query,
        sort,
    }: {alert: EntityListAuditAlert | null; query: string; sort: AuditSort},
    locale?: string
): EntityListAuditTerm[] {
    const q = query.trim().toLocaleLowerCase(locale);
    const filtered = terms.filter(
        term =>
            (!alert || term.alerts.includes(alert)) &&
            (!q || term.value.toLocaleLowerCase(locale).includes(q))
    );
    const factor = sort.desc ? -1 : 1;

    return filtered.sort((a, b) => {
        if (sort.field === 'value') {
            return factor * a.value.localeCompare(b.value, locale);
        }
        const va = a[sort.field];
        const vb = b[sort.field];
        if (va === null || vb === null) {
            return va === vb ? 0 : va === null ? 1 : -1;
        }

        return factor * (va - vb) || a.value.localeCompare(b.value, locale);
    });
}
