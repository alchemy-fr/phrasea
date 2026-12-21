import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {type AttributeVersion, AuditLogActorType} from '@/types/api';
import type {AssetTabProps} from '../types';
import {
    AssetAttributeHistoryTab,
    groupVersions,
} from './AssetAttributeHistoryTab';

const mocks = vi.hoisted(() => ({
    openModal: vi.fn(),
    getAttributeVersions: vi.fn(),
}));
vi.mock('@alchemy/ui/modals/ModalProvider', () => ({
    useModals: () => ({openModal: mocks.openModal}),
}));
vi.mock('@/lib/api/attributeVersions', () => ({
    getAttributeVersions: mocks.getAttributeVersions,
}));

function version(
    id: string,
    over: Partial<AttributeVersion> = {}
): AttributeVersion {
    return {
        id,
        assetId: 'a1',
        definitionId: 'd1',
        definitionName: 'Title',
        multiple: false,
        locale: null,
        removed: [{value: 'Old title', origin: 'human'}],
        added: ['New title'],
        createdAt: '2026-03-02T10:00:00+00:00',
        operationId: `op-${id}`,
        actorType: AuditLogActorType.User,
        userId: 'u1',
        userName: 'alice',
        restorable: true,
        ...over,
    } as AttributeVersion;
}

const asset = {
    id: 'a1',
    capabilities: {attributeHistory: true},
} as unknown as AssetTabProps['asset'];

function renderTab() {
    render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={createI18n('en')}>
                <AssetAttributeHistoryTab asset={asset} refresh={vi.fn()} />
            </I18nextProvider>
        </QueryClientProvider>
    );
}

describe('AssetAttributeHistoryTab', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('groups the versions of a single write', () => {
        const groups = groupVersions([
            version('v1', {operationId: 'op'}),
            version('v2', {operationId: 'op'}),
            version('v3', {operationId: 'other'}),
            version('v4', {operationId: null}),
            version('v5', {operationId: null}),
        ]);

        expect(groups.map(g => g.versions.map(v => v.id))).toEqual([
            ['v1', 'v2'],
            ['v3'],
            ['v4'],
            ['v5'],
        ]);
    });

    it('lists the changes with their values and actor', async () => {
        mocks.getAttributeVersions.mockResolvedValue({
            total: 2,
            items: [
                version('v1', {
                    definitionName: 'Description',
                    removed: [{value: null}],
                    added: [],
                    textDiff: [
                        {op: 'equal', text: 'An '},
                        {op: 'removed', text: 'old'},
                        {op: 'added', text: 'new'},
                        {op: 'equal', text: ' text'},
                    ],
                }),
                version('v2', {
                    restorable: false,
                    userName: null,
                    userId: null,
                    actorType: AuditLogActorType.System,
                }),
            ],
        });
        renderTab();

        await waitFor(() =>
            expect(
                screen.getAllByTestId('attribute-history-group')
            ).toHaveLength(2)
        );
        expect(mocks.getAttributeVersions).toHaveBeenCalledWith(
            'a1',
            undefined
        );
        const [first, second] = screen.getAllByTestId(
            'attribute-history-group'
        );
        expect(first.textContent).toContain('Description');
        expect(first.textContent).toContain('alice');
        expect(screen.getByTestId('attribute-version-diff').textContent).toBe(
            'An oldnew text'
        );
        expect(second.textContent).toContain('Old title');
        expect(second.textContent).toContain('New title');
        expect(second.textContent).toContain('System');
        // Only the restorable change can be undone
        expect(screen.getAllByTestId('attribute-history-undo')).toHaveLength(1);
    });

    it('undoes a change', async () => {
        mocks.getAttributeVersions.mockResolvedValue({
            total: 1,
            items: [version('v1')],
        });
        renderTab();

        fireEvent.click(await screen.findByTestId('attribute-history-undo'));

        expect(mocks.openModal).toHaveBeenCalledWith(
            expect.any(Function),
            expect.objectContaining({versionIds: ['v1']})
        );
    });

    it('says when nothing was recorded', async () => {
        mocks.getAttributeVersions.mockResolvedValue({total: 0, items: []});
        renderTab();

        expect(
            await screen.findByText('No change of the attributes recorded yet')
        ).toBeTruthy();
    });
});
