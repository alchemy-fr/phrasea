import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import type {ApiFile, Asset, WorkspaceIntegration} from '@/types/api';
import {
    BrandCompliancePanel,
    type BrandComplianceReport,
} from './BrandCompliancePanel';

const realtime = vi.hoisted(() => ({
    handlers: {} as Record<string, (data: unknown) => void>,
}));

vi.mock('@/lib/realtime/RealtimeProvider', () => ({
    useChannelEvent: (
        channel: string | undefined,
        event: string,
        callback: (data: unknown) => void,
        enabled = true
    ) => {
        if (channel && enabled) {
            realtime.handlers[`${channel}|${event}`] = callback;
        }
    },
}));

const {api} = vi.hoisted(() => ({
    api: {
        getIntegrationData: vi.fn(),
        runIntegrationAction: vi.fn(),
    },
}));

vi.mock('@/lib/api/integrations', async importOriginal => {
    const actual =
        await importOriginal<typeof import('@/lib/api/integrations')>();

    return {
        ...actual,
        getIntegrationData: api.getIntegrationData,
        runIntegrationAction: api.runIntegrationAction,
    };
});

vi.mock('sonner', () => ({toast: {success: vi.fn(), error: vi.fn()}}));

const report: BrandComplianceReport = {
    score: 60,
    verdict: 'non_compliant',
    threshold: 80,
    checkedAt: '2026-12-09T10:00:00+00:00',
    model: 'openai:gpt-test',
    references: ['Reference image 1: Official logo'],
    rules: [
        {
            name: 'Logo integrity',
            weight: 3,
            blocking: false,
            verdict: 'pass',
            explanation: 'The logo is intact',
        },
        {
            name: 'Tone',
            weight: 1,
            blocking: false,
            verdict: 'not_applicable',
            explanation: 'No text',
        },
        {
            name: 'Colors',
            weight: 1,
            blocking: false,
            verdict: 'fail',
            explanation: 'A green background',
        },
        {
            name: 'Legal mention',
            weight: 1,
            blocking: true,
            verdict: 'fail',
            explanation: 'No legal mention',
        },
    ],
};

const integration = {
    id: 'integration-1',
    integration: 'ai.brand_compliance',
    capabilities: {use: true, interact: true},
} as unknown as WorkspaceIntegration;
const asset = {id: 'asset-1'} as unknown as Asset;
const file = {id: 'file-1'} as unknown as ApiFile;

function page(items: unknown[]) {
    return {items, total: items.length, next: undefined};
}

function renderPanel(props: {integration?: WorkspaceIntegration} = {}) {
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries');

    const view = render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={createI18n('en')}>
                <BrandCompliancePanel
                    integration={props.integration ?? integration}
                    asset={asset}
                    file={file}
                />
            </I18nextProvider>
        </QueryClientProvider>
    );

    return {...view, invalidate};
}

describe('BrandCompliancePanel', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        realtime.handlers = {};
    });

    it('shows the score, the verdict and the rules, the failed ones first', async () => {
        api.getIntegrationData.mockResolvedValue(
            page([{id: 'd1', name: 'report', value: JSON.stringify(report)}])
        );
        const {invalidate} = renderPanel();

        const rules = await screen.findAllByTestId('brand-compliance-rule');
        expect(
            rules.map(r => r.querySelector('.font-medium')?.textContent)
        ).toEqual(['Legal mention', 'Colors', 'Logo integrity', 'Tone']);
        expect(screen.getByTestId('brand-compliance-score').textContent).toBe(
            '60/100'
        );
        expect(screen.getByTestId('brand-compliance-verdict').textContent).toBe(
            'Non-compliant'
        );
        expect(screen.getByText('Pass threshold: 80')).toBeTruthy();
        expect(screen.getByText('Blocking')).toBeTruthy();
        expect(screen.getByText('A green background')).toBeTruthy();
        expect(screen.getByText(/openai:gpt-test/)).toBeTruthy();
        expect(screen.getAllByRole('img', {name: 'Failed'})).toHaveLength(2);

        realtime.handlers[
            'private-file-file-1|integration:ai.brand_compliance'
        ]?.({});
        expect(invalidate).toHaveBeenCalledWith({
            queryKey: ['integration-data', 'integration-1', 'file-1'],
        });
    });

    it('offers a check when the file was never checked', async () => {
        api.getIntegrationData.mockResolvedValue(page([]));
        api.runIntegrationAction.mockResolvedValue(undefined);
        renderPanel();

        expect(await screen.findByText('Not checked yet')).toBeTruthy();
        expect(screen.queryByRole('button', {name: 'Delete'})).toBeNull();

        fireEvent.click(screen.getByRole('button', {name: 'Check'}));

        await waitFor(() =>
            expect(api.runIntegrationAction).toHaveBeenCalledWith(
                'integration-1',
                'analyze',
                {fileId: 'file-1', assetId: 'asset-1'}
            )
        );
    });

    it('hides the actions without the interact capability', async () => {
        api.getIntegrationData.mockResolvedValue(
            page([{id: 'd1', name: 'report', value: report}])
        );
        renderPanel({
            integration: {
                ...integration,
                capabilities: {use: true, interact: false},
            } as WorkspaceIntegration,
        });

        expect(
            await screen.findAllByTestId('brand-compliance-rule')
        ).toHaveLength(4);
        expect(screen.queryByRole('button', {name: 'Check again'})).toBeNull();
        expect(screen.queryByRole('button', {name: 'Delete'})).toBeNull();
    });
});
