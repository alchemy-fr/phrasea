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
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {
    type Asset,
    type AssetAudit,
    AssetStatus,
    type AuditLog,
    AuditLogActorType,
    Privacy,
    type User,
} from '@/types/api';
import {AssetAuditDialog} from './AssetAuditDialog';

const {api, auth, copyToClipboard, downloadUrl, getRenditionDefinitions} =
    vi.hoisted(() => ({
        api: {
            getAssetAudit: vi.fn(),
            getAssetUserAccess: vi.fn(),
            getAssetAuditLogs: vi.fn(),
            exportAssetAuditLogs: vi.fn(),
        },
        auth: {admin: false},
        copyToClipboard: vi.fn(),
        downloadUrl: vi.fn(),
        getRenditionDefinitions: vi.fn(),
    }));

vi.mock('@/lib/api/assetAudit', () => api);
vi.mock('@/lib/api/misc', () => ({
    getUsers: vi.fn().mockResolvedValue([]),
    getRenditionDefinitions,
}));
vi.mock('@/lib/auth/AuthProvider', () => ({
    AppRole: {Admin: 'admin', DataboxAdmin: 'databox-admin'},
    useAuth: () => ({hasRole: () => auth.admin}),
}));
vi.mock('next/link', () => ({
    default: ({href, children, className}: any) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
}));
vi.mock('@alchemy/ui/utils/misc', async importOriginal => ({
    ...(await importOriginal<typeof import('@alchemy/ui/utils/misc')>()),
    copyToClipboard,
    downloadUrl,
}));
vi.mock('@/components/form/selects', () => ({
    UserSelect: ({id, onChange}: any) => (
        <input id={id} onChange={e => onChange(e.target.value)} />
    ),
}));

const user = (id: string, username: string) => ({id, username}) as User;

const asset = {
    id: 'a1',
    name: 'Sunset',
    workspace: {id: 'ws'},
    collections: [
        {id: 'c1', displayName: 'Landscapes'},
        {id: 'c2', storyAsset: {id: 's1', name: 'Summer'}},
    ],
} as unknown as Asset;

const audit: AssetAudit = {
    shares: [
        {
            id: 'sh1',
            name: 'Press kit',
            owner: user('u1', 'alice'),
            hasPassword: true,
            assetCount: 3,
            renditionDefinitions: ['web'],
            renditionsRestricted: true,
            status: 'active',
            delivered: true,
            url: 'https://databox/s/sh1/token',
        },
        {
            id: 'sh2',
            name: 'Foreign link',
            hasPassword: false,
            assetCount: 1,
            renditionDefinitions: [],
            renditionsRestricted: false,
            status: 'expired',
            delivered: true,
        },
    ],
    baskets: [{id: 'b1', name: 'My basket', archived: false}],
    hiddenBasketCount: 2,
    publications: [
        {
            id: 'p1',
            title: 'Exhibition',
            url: 'https://expose/p1',
            basket: {id: 'b1', name: 'My basket', archived: false},
            state: 'published',
        },
        {id: 'p2', title: 'Catalog', state: 'refused', reason: 'Too large'},
    ],
    access: {
        privacy: Privacy.PublicInWorkspace,
        privacySource: {type: 'collection', hidden: true},
        conditions: {
            workspacePublic: false,
            termsRequired: true,
            attributeFilterRules: false,
            deleted: false,
            status: AssetStatus.Accepted,
        },
        grants: [
            {
                principal: 'user',
                user: user('u1', 'alice'),
                reason: 'owner',
                source: {type: 'asset', id: 'a1', hidden: false},
                permissions: ['view', 'owner'],
            },
            {
                principal: 'group',
                group: {id: 'g1', name: 'Editors'} as any,
                reason: 'ace',
                source: {
                    type: 'collection',
                    id: 'c1',
                    name: 'Landscapes',
                    hidden: false,
                },
                permissions: ['view'],
            },
        ],
    },
    retentionDays: 365,
};

const log = (id: string, data: Partial<AuditLog> = {}): AuditLog =>
    ({
        id,
        date: '2026-01-02T10:00:00+00:00',
        action: 'object_updated',
        actorType: AuditLogActorType.User,
        user: {id: 'u1', username: 'alice'},
        objectType: 'asset',
        objectId: 'a1',
        objectLabel: 'Sunset',
        correlationId: 'c0000000-0000-4000-8000-000000000001',
        data: [],
        ...data,
    }) as AuditLog;

function renderDialog() {
    return render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={createI18n('en')}>
                <TooltipPrimitive.Provider>
                    <AssetAuditDialog
                        open
                        onOpenChange={() => undefined}
                        asset={asset}
                    />
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

/** The tabs of Radix are selected on mouse down */
function openTab(id: string) {
    fireEvent.mouseDown(screen.getByTestId(`asset-audit-tab-${id}`), {
        button: 0,
    });
}

describe('AssetAuditDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        auth.admin = false;
        api.getAssetAudit.mockResolvedValue(audit);
        api.getAssetAuditLogs.mockResolvedValue({total: 0, items: []});
        getRenditionDefinitions.mockResolvedValue({
            total: 1,
            items: [{id: 'rd1', name: 'web', displayName: 'Web'}],
        });
    });

    it('shows where the asset is distributed', async () => {
        renderDialog();

        const shares = await screen.findAllByTestId('asset-audit-share');
        expect(shares).toHaveLength(2);
        expect(shares[0].textContent).toContain('Press kit');
        expect(shares[0].textContent).toContain('Active');
        expect(shares[0].textContent).toContain('Password');
        expect(shares[0].textContent).toContain('Shared by alice');
        expect(shares[0].textContent).toContain('3 assets');
        expect(shares[0].textContent).toContain('Renditions: web');
        fireEvent.click(
            within(shares[0]).getByRole('button', {name: 'Copy link'})
        );
        expect(copyToClipboard).toHaveBeenCalledWith(
            'https://databox/s/sh1/token'
        );
        // The link of a share the user may not read is not given
        expect(shares[1].textContent).toContain('Expired');
        expect(within(shares[1]).queryByRole('button')).toBeNull();

        const publications = screen.getAllByTestId('asset-audit-publication');
        expect(publications[0].textContent).toContain('Published');
        expect(publications[0].textContent).toContain('Basket: My basket');
        expect(
            within(publications[0])
                .getByRole('link', {name: 'Open in Expose'})
                .getAttribute('href')
        ).toBe('https://expose/p1');
        expect(publications[1].textContent).toContain('Refused');
        expect(publications[1].textContent).toContain('Too large');
        expect(publications[1].textContent).toContain(
            'From a basket you cannot see'
        );

        expect(screen.getByText('+ 2 baskets you cannot see')).toBeTruthy();
        expect(screen.getByRole('link', {name: 'Landscapes'})).toBeTruthy();
        expect(screen.getByRole('link', {name: 'Summer'})).toBeTruthy();
        // The other tabs have loaded nothing
        expect(api.getAssetAuditLogs).not.toHaveBeenCalled();
    });

    it('offers to retry a failed load', async () => {
        api.getAssetAudit.mockRejectedValueOnce(new Error('down'));
        renderDialog();

        await screen.findByTestId('asset-audit-error');
        fireEvent.click(screen.getByRole('button', {name: 'Retry'}));
        expect(await screen.findByText('Press kit')).toBeTruthy();
    });

    it('explains who may see the asset', async () => {
        renderDialog();
        openTab('access');

        const audience = await screen.findByTestId('asset-audit-audience');
        expect(audience.textContent).toContain(
            'Every signed-in user of the workspace can see this asset.'
        );
        expect(audience.textContent).toContain('A collection you cannot see');
        expect(audience.textContent).toContain('terms of the workspace');
        expect(audience.textContent).not.toContain('trash');

        const grants = screen.getAllByTestId('asset-audit-grant');
        expect(grants[0].textContent).toContain('alice');
        expect(grants[0].textContent).toContain('This asset · owner');
        expect(grants[1].textContent).toContain('Editors');
        expect(grants[1].textContent).toContain(
            'Collection “Landscapes” · granted permission'
        );
    });

    it('tests the access of a user', async () => {
        api.getAssetUserAccess.mockImplementation((_id, userId) =>
            Promise.resolve(
                userId === 'disabled'
                    ? {available: false, admin: false, denials: []}
                    : {
                          available: true,
                          admin: false,
                          permissions: {
                              view: false,
                              edit_attributes: false,
                              edit: false,
                              share: false,
                              delete: false,
                              edit_permissions: false,
                          },
                          denials: ['terms'],
                      }
            )
        );
        renderDialog();
        openTab('access');

        const select = await screen.findByLabelText('User');
        fireEvent.change(select, {target: {value: 'u2'}});
        const result = await screen.findByTestId('asset-audit-user-result');
        expect(api.getAssetUserAccess).toHaveBeenCalledWith('a1', 'u2');
        expect(result.textContent).toContain('This user cannot see the asset');
        expect(result.textContent).toContain(
            'They have not accepted the terms'
        );

        fireEvent.change(select, {target: {value: 'disabled'}});
        expect(
            await screen.findByText(/This user cannot sign in/)
        ).toBeTruthy();
    });

    it('lists the history, exports it and loads more', async () => {
        api.getAssetAuditLogs.mockResolvedValueOnce({
            total: 2,
            items: [
                log('l1', {
                    data: {changes: {ownerId: {redacted: true}}},
                }),
            ],
            next: '/next',
        });
        api.getAssetAuditLogs.mockResolvedValueOnce({
            total: 2,
            items: [log('l2', {action: 'asset_moved'})],
        });
        const blob = new Blob(['csv']);
        api.exportAssetAuditLogs.mockResolvedValue({
            blob,
            filename: 'Sunset-history.csv',
        });
        URL.createObjectURL = vi.fn(() => 'blob:csv');
        renderDialog();
        openTab('history');

        const row = await screen.findByTestId('audit-log-row');
        expect(row.textContent).toContain('Updated');
        // Filtering on the correlation is for the whole log only
        expect(screen.queryByTestId('audit-log-correlation')).toBeNull();
        fireEvent.click(within(row).getByTestId('audit-log-toggle'));
        // Neither the origin nor the values are sent to a user who is not an admin
        expect(row.textContent).toContain('Changed (values hidden)');
        expect(
            await screen.findByText(/They are kept for 365 days/)
        ).toBeTruthy();
        expect(
            screen.queryByRole('link', {name: 'Open in the audit log'})
        ).toBeNull();

        fireEvent.click(screen.getByRole('button', {name: 'Load more'}));
        await waitFor(() =>
            expect(screen.getAllByTestId('audit-log-row')).toHaveLength(2)
        );
        expect(api.getAssetAuditLogs).toHaveBeenLastCalledWith(
            'a1',
            {actions: []},
            '/next'
        );

        fireEvent.click(screen.getByTestId('asset-audit-export'));
        await waitFor(() =>
            expect(downloadUrl).toHaveBeenCalledWith(
                'blob:csv',
                'Sunset-history.csv'
            )
        );
    });

    it('links the admins to the whole audit log', async () => {
        auth.admin = true;
        renderDialog();
        openTab('history');

        expect(
            (
                await screen.findByRole('link', {name: 'Open in the audit log'})
            ).getAttribute('href')
        ).toBe('/admin/audit-log?objectId=a1');
        expect(
            await screen.findByText('Nothing is recorded for this asset')
        ).toBeTruthy();
    });

    it('lists the downloads with their renditions', async () => {
        api.getAssetAuditLogs.mockResolvedValue({
            total: 1,
            items: [
                log('l1', {
                    action: 'asset_downloaded',
                    data: {renditions: ['rd1', 'gone']},
                }),
            ],
        });
        renderDialog();
        openTab('downloads');

        const download = await screen.findByTestId('asset-audit-download');
        expect(download.textContent).toContain('alice');
        await waitFor(() =>
            expect(download.textContent).toContain('Web, Unknown rendition')
        );
        expect(api.getAssetAuditLogs).toHaveBeenCalledWith(
            'a1',
            {actions: ['asset_downloaded']},
            undefined
        );
        expect(screen.getByText('They are kept for 365 days.')).toBeTruthy();
    });

    it('tells which file was downloaded, by whom and through which share link', async () => {
        api.getAssetAuditLogs.mockResolvedValue({
            total: 4,
            items: [
                log('l1', {
                    action: 'asset_downloaded',
                    data: {fileVersion: {id: 'v1', name: 'Before retouching'}},
                }),
                log('l2', {
                    action: 'asset_downloaded',
                    data: {renditionNames: ['crop-16x9']},
                }),
                log('l3', {
                    action: 'asset_downloaded',
                    actorType: AuditLogActorType.Anonymous,
                    user: null,
                    data: {renditions: ['rd1'], shareId: 'sh1'},
                }),
                log('l4', {
                    action: 'asset_downloaded',
                    data: {renditions: ['rd1'], shareId: 'deleted'},
                }),
            ],
        });
        renderDialog();
        openTab('downloads');

        const downloads = await screen.findAllByTestId('asset-audit-download');
        await waitFor(() => expect(downloads[2].textContent).toContain('Web'));
        expect(downloads[0].textContent).toContain(
            'aliceVersion "Before retouching"'
        );
        expect(downloads[0].textContent).not.toContain('share link');
        expect(downloads[1].textContent).toContain('alicecrop-16x9');
        expect(downloads[2].textContent).toContain(
            'AnonymousWebvia share link "Press kit"'
        );
        expect(downloads[3].textContent).toContain('aliceWebvia a share link');
    });
});
