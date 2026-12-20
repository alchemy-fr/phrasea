import {beforeEach, describe, expect, it, vi} from 'vitest';
import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {ModalProvider} from '@alchemy/ui/modals/ModalProvider';
import {createI18n} from '@/i18n';
import type {EntityListAudit, EntityListAuditTerm} from '@/types/api';
import {EntityListAuditPanel} from './EntityListAuditPanel';
import {selectAuditTerms} from './auditTerms';

const {api} = vi.hoisted(() => ({
    api: {
        getEntityListAudit: vi.fn(),
        auditEntityList: vi.fn(),
        mergeAttributeEntities: vi.fn(),
    },
}));

vi.mock('@/lib/api/metadata', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/metadata')>();

    return {
        ...actual,
        getEntityListAudit: api.getEntityListAudit,
        auditEntityList: api.auditEntityList,
        mergeAttributeEntities: api.mergeAttributeEntities,
    };
});

function term(
    id: string,
    value: string,
    data: Partial<EntityListAuditTerm> = {}
): EntityListAuditTerm {
    return {
        id,
        value,
        path: [],
        depth: 0,
        values: 0,
        examples: 0,
        accepted: 0,
        declined: 0,
        similarity: null,
        diversity: null,
        acceptance: null,
        score: 0,
        alerts: [],
        removed: false,
        ...data,
    };
}

function report(data: Partial<EntityListAudit> = {}): EntityListAudit {
    return {
        id: 'audit-1',
        listId: 'list-1',
        generatedAt: '2026-12-20T10:00:00+00:00',
        version: 1,
        definitionCount: 1,
        termCount: 3,
        diversityMeasured: false,
        thresholds: {
            examplesTarget: 20,
            minExamples: 5,
            sampleSize: 20,
            similarityNoDiversity: 0.95,
            similarityFullDiversity: 0.8,
            similarityHeterogeneous: 0.55,
            minDecisions: 5,
            acceptanceLow: 0.5,
            weightExamples: 0.5,
            weightDiversity: 0.25,
            weightAcceptance: 0.25,
            oneLetterMinLength: 5,
        },
        summary: {
            unused: 1,
            few_examples: 1,
            low_diversity: 0,
            heterogeneous: 0,
            often_declined: 0,
            duplicate: 2,
        },
        terms: [
            term('dog', 'Dog', {
                score: 80,
                examples: 20,
                values: 20,
                alerts: ['duplicate'],
            }),
            term('dogs', 'dogs', {
                score: 0,
                alerts: ['unused', 'duplicate'],
            }),
            term('cat', 'Cat', {
                score: 30,
                examples: 3,
                values: 3,
                acceptance: 0.75,
                alerts: ['few_examples'],
            }),
        ],
        duplicates: [{ids: ['dog', 'dogs'], reasons: ['same_form']}],
        ...data,
    };
}

function renderPanel() {
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });

    return render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={createI18n('en')}>
                <ModalProvider>
                    <EntityListAuditPanel listId="list-1" />
                </ModalProvider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

function rowValues(): string[] {
    return screen
        .getAllByTestId('entity-audit-row')
        .map(row => row.querySelector('td span')?.textContent ?? '');
}

describe('selectAuditTerms', () => {
    const terms = report().terms;

    it('sorts the measures not measured last, whatever the direction', () => {
        const ids = (desc: boolean) =>
            selectAuditTerms(terms, {
                alert: null,
                query: '',
                sort: {field: 'acceptance', desc},
            }).map(t => t.id);

        expect(ids(false)[0]).toBe('cat');
        expect(ids(true)[0]).toBe('cat');
    });

    it('filters by alert and label', () => {
        expect(
            selectAuditTerms(terms, {
                alert: 'duplicate',
                query: 'DOG',
                sort: {field: 'value', desc: false},
            }).map(t => t.id)
        ).toEqual(['dog', 'dogs']);
    });
});

describe('EntityListAuditPanel', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('offers to run the first audit', async () => {
        api.getEntityListAudit.mockResolvedValue(null);
        api.auditEntityList.mockResolvedValue(undefined);
        renderPanel();

        expect(
            (await screen.findByTestId('entity-audit-empty')).textContent
        ).toContain('No audit of this list yet');

        api.getEntityListAudit.mockResolvedValue(report());
        fireEvent.click(screen.getByTestId('entity-audit-run'));
        await waitFor(() =>
            expect(api.auditEntityList).toHaveBeenCalledWith(
                'list-1',
                expect.anything()
            )
        );
        expect(await screen.findByTestId('entity-audit-table')).toBeTruthy();
    });

    it('shows the error of a failed audit', async () => {
        api.getEntityListAudit.mockResolvedValue(null);
        api.auditEntityList.mockRejectedValue(new Error('No alive nodes'));
        renderPanel();

        fireEvent.click(await screen.findByTestId('entity-audit-run'));

        expect(
            (await screen.findByTestId('entity-audit-error')).textContent
        ).toContain('No alive nodes');
    });

    it('sorts the values, worst score first, and filters them by alert', async () => {
        api.getEntityListAudit.mockResolvedValue(report());
        renderPanel();

        await screen.findByTestId('entity-audit-table');
        expect(rowValues()).toEqual(['dogs', 'Cat', 'Dog']);
        expect(screen.getByTestId('entity-audit-no-diversity')).toBeTruthy();

        fireEvent.click(screen.getByTestId('entity-audit-sort-examples'));
        expect(rowValues()).toEqual(['Dog', 'Cat', 'dogs']);
        fireEvent.click(screen.getByTestId('entity-audit-sort-examples'));
        expect(rowValues()).toEqual(['dogs', 'Cat', 'Dog']);

        fireEvent.click(
            screen.getByTestId('entity-audit-summary-few_examples')
        );
        expect(rowValues()).toEqual(['Cat']);
        fireEvent.click(
            screen.getByTestId('entity-audit-summary-few_examples')
        );
        expect(rowValues()).toHaveLength(3);
    });

    it('shows the values removed since the report, and merges the duplicates left', async () => {
        api.getEntityListAudit.mockResolvedValue(
            report({
                terms: [
                    ...report().terms,
                    term('doggy', 'Doggy', {removed: true}),
                ],
                duplicates: [
                    {ids: ['dog', 'dogs', 'doggy'], reasons: ['same_form']},
                ],
            })
        );
        api.mergeAttributeEntities.mockResolvedValue(undefined);
        renderPanel();

        const group = await screen.findByTestId('entity-audit-duplicate');
        expect(
            within(group).getByText('Doggy').className.includes('line-through')
        ).toBe(true);
        expect(screen.getByText('Removed since the report')).toBeTruthy();

        fireEvent.click(within(group).getByTestId('entity-audit-merge'));
        fireEvent.click(await screen.findByRole('button', {name: /^Merge$/}));

        await waitFor(() =>
            expect(api.mergeAttributeEntities).toHaveBeenCalledWith('dog', [
                'dog',
                'dogs',
            ])
        );
        await waitFor(() =>
            expect(api.getEntityListAudit).toHaveBeenCalledTimes(2)
        );
    });

    it('cannot merge a group whose values are gone but one', async () => {
        api.getEntityListAudit.mockResolvedValue(
            report({
                terms: [
                    term('dog', 'Dog'),
                    term('dogs', 'dogs', {removed: true}),
                ],
            })
        );
        renderPanel();

        const group = await screen.findByTestId('entity-audit-duplicate');
        expect(
            (
                within(group).getByTestId(
                    'entity-audit-merge'
                ) as HTMLButtonElement
            ).disabled
        ).toBe(true);
    });
});
