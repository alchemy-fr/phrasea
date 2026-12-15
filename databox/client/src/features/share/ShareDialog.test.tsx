import {beforeEach, describe, expect, it, vi} from 'vitest';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {ModalProvider} from '@alchemy/ui/modals/ModalProvider';
import type {Asset, RenditionDefinition, Share} from '@/types/api';
import {ShareDialog} from './ShareDialog';

const api = vi.hoisted(() => ({
    getAssetShares: vi.fn<() => Promise<Share[]>>(),
    getRenditionDefinitions: vi.fn(),
    createShare: vi.fn(),
    updateShare: vi.fn(),
    deleteShare: vi.fn(),
}));
vi.mock('@/lib/api/misc', () => api);
const toasts = vi.hoisted(() => ({
    success: vi.fn(),
    error: vi.fn(),
}));
vi.mock('sonner', () => ({toast: toasts}));
const misc = vi.hoisted(() => ({
    copyToClipboard: vi.fn(() => Promise.resolve()),
}));
vi.mock('@alchemy/ui/utils/misc', async importOriginal => ({
    ...(await importOriginal<object>()),
    ...misc,
}));

// Used by the Radix checkbox, missing from jsdom
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;

const asset = {
    id: 'a1',
    name: 'Photo.jpg',
    workspace: {id: 'w1'},
} as unknown as Asset;
const otherAssets = [
    {
        id: 'a2',
        name: 'Bravo',
        thumbnail: {file: {url: 'https://cdn/a2.jpg', type: 'image/jpeg'}},
    },
    {
        id: 'a3',
        name: 'Charlie',
        source: {id: 'r3', file: {type: 'application/pdf'}},
    },
] as unknown as Asset[];

/** Opens a Radix dropdown menu from its trigger (keyboard, jsdom has no pointer events) */
function openMenu(trigger: HTMLElement) {
    fireEvent.keyDown(trigger, {key: 'Enter'});

    return screen.findAllByRole('menuitem');
}

function definition(
    id: string,
    name: string,
    isPublic: boolean,
    shareable: boolean = isPublic
): RenditionDefinition {
    return {
        id,
        name,
        displayName: name,
        policy: {id: `p-${id}`, name: 'policy', public: isPublic},
        capabilities: {share: shareable},
    } as unknown as RenditionDefinition;
}

function share(
    id: string,
    extra: Partial<Share> = {},
    assets: Asset[] = [asset]
): Share {
    return {
        id,
        name: `Link ${id}`,
        token: 't',
        assets,
        alternateUrls: [],
        createdAt: '2026-01-01T00:00:00Z',
        updatedAt: '2026-01-01T00:00:00Z',
        ...extra,
    } as unknown as Share;
}

function renderDialog() {
    act(() => {
        render(
            <QueryClientProvider
                client={
                    new QueryClient({
                        defaultOptions: {queries: {retry: false}},
                    })
                }
            >
                <I18nextProvider i18n={createI18n('en')}>
                    <TooltipPrimitive.Provider>
                        <ModalProvider>
                            <ShareDialog
                                open
                                onOpenChange={() => undefined}
                                assets={[asset]}
                            />
                        </ModalProvider>
                    </TooltipPrimitive.Provider>
                </I18nextProvider>
            </QueryClientProvider>
        );
    });
}

describe('ShareDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.getRenditionDefinitions.mockResolvedValue({
            items: [
                definition('d1', 'Preview', true),
                definition('d2', 'Thumbnail', true),
                definition('d3', 'Original', false),
            ],
            total: 3,
        });
        api.createShare.mockImplementation(
            async (_ids: string[], data: Record<string, unknown>) =>
                share('s3', {
                    renditionDefinitions: (
                        data.renditionDefinitionIds as string[] | undefined
                    )?.map(id => ({id})),
                    renditionsRestricted: !!data.renditionDefinitionIds,
                })
        );
    });

    it('offers the renditions of a public policy, all shared by default', async () => {
        api.getAssetShares.mockResolvedValue([
            share('s1', {
                renditionDefinitions: [{id: 'd1'}],
                renditionsRestricted: true,
            }),
            share('s2'),
        ]);
        renderDialog();

        // Two links: the dialog opens in advanced mode, the restricted link shows its renditions
        const restricted = await screen.findByTestId('share-renditions');
        expect(restricted.textContent).toContain('Preview');
        expect(restricted.textContent).not.toContain('Thumbnail');
        expect(screen.getAllByTestId('share-renditions')).toHaveLength(1);

        // The new-link form comes before the existing links
        const createButton = screen.getByText('Create new share link');
        expect(
            createButton.compareDocumentPosition(restricted) &
                Node.DOCUMENT_POSITION_FOLLOWING
        ).toBeTruthy();
        fireEvent.click(createButton);
        const list = await screen.findByTestId('share-create-renditions');
        const boxes = list.querySelectorAll('button[role="checkbox"]');
        expect(boxes).toHaveLength(2);
        expect(list.textContent).not.toContain('Original');
        boxes.forEach(b =>
            expect(b.getAttribute('data-state')).toBe('checked')
        );

        // Every rendition checked: no selection is sent
        fireEvent.click(screen.getByText('Create'));
        await waitFor(() => expect(api.createShare).toHaveBeenCalledTimes(1));
        expect(
            api.createShare.mock.calls[0][1].renditionDefinitionIds
        ).toBeUndefined();
    });

    it('opens the new-link form when switching to advanced mode without any link', async () => {
        api.getAssetShares.mockResolvedValue([]);
        renderDialog();

        fireEvent.click(
            await screen.findByText(
                'Advanced: multiple links with audience and dates'
            )
        );
        expect(await screen.findByLabelText('Name / audience')).toBeTruthy();
        expect(screen.queryByText('Create new share link')).toBeNull();
    });

    it('shows a restricted link whose renditions were all deleted', async () => {
        api.getAssetShares.mockResolvedValue([
            share('s1', {renditionDefinitions: [], renditionsRestricted: true}),
            share('s2', {renditionDefinitions: []}),
        ]);
        renderDialog();

        const restricted = await screen.findByTestId('share-renditions');
        expect(restricted.textContent).toContain('None');
        expect(screen.getAllByTestId('share-renditions')).toHaveLength(1);
    });

    it('sends the checked renditions and requires at least one', async () => {
        api.getAssetShares.mockResolvedValue([
            share('s1', {
                renditionDefinitions: [{id: 'd1'}],
                renditionsRestricted: true,
            }),
            share('s2'),
        ]);
        renderDialog();
        fireEvent.click(await screen.findByText('Create new share link'));
        const list = await screen.findByTestId('share-create-renditions');
        const [preview, thumbnail] = [
            ...list.querySelectorAll('button[role="checkbox"]'),
        ];

        fireEvent.click(preview);
        fireEvent.click(thumbnail);
        expect(screen.getByText('Select at least one rendition')).toBeTruthy();
        expect((screen.getByText('Create') as HTMLButtonElement).disabled).toBe(
            true
        );

        fireEvent.click(thumbnail);
        fireEvent.click(screen.getByText('Create'));
        await waitFor(() => expect(api.createShare).toHaveBeenCalledTimes(1));
        expect(api.createShare.mock.calls[0][1].renditionDefinitionIds).toEqual(
            ['d2']
        );

        // The new link is listed with its renditions
        await waitFor(() =>
            expect(screen.getAllByTestId('share-renditions')).toHaveLength(2)
        );
    });

    it('offers the private renditions the user may share, unchecked', async () => {
        api.getRenditionDefinitions.mockResolvedValue({
            items: [
                definition('d1', 'Preview', true),
                definition('d2', 'Thumbnail', true),
                definition('d3', 'Original', false),
                definition('d4', 'Print', false, true),
            ],
            total: 4,
        });
        api.getAssetShares.mockResolvedValue([share('s1'), share('s2')]);
        renderDialog();
        fireEvent.click(await screen.findByText('Create new share link'));
        const list = await screen.findByTestId('share-create-renditions');
        const boxes = [...list.querySelectorAll('button[role="checkbox"]')];

        expect(list.textContent).not.toContain('Original');
        expect(boxes).toHaveLength(3);
        expect(boxes.map(b => b.getAttribute('data-state'))).toEqual([
            'checked',
            'checked',
            'unchecked',
        ]);
        const badges = within(list).getAllByTestId(
            'share-create-rendition-private'
        );
        expect(badges).toHaveLength(1);
        expect(badges[0].closest('li')?.textContent).toContain('Print');

        // The public renditions and a private one: the selection is sent
        fireEvent.click(boxes[2]);
        fireEvent.click(screen.getByText('Create'));
        await waitFor(() => expect(api.createShare).toHaveBeenCalledTimes(1));
        expect(api.createShare.mock.calls[0][1].renditionDefinitionIds).toEqual(
            ['d1', 'd2', 'd4']
        );
    });

    it('names a selected rendition the user may no longer share after the link', async () => {
        api.getAssetShares.mockResolvedValue([
            share('s1', {
                renditionDefinitions: [{id: 'd3'}],
                renditionsRestricted: true,
                alternateUrls: [
                    {
                        name: 'original',
                        displayName: 'Original HD',
                        definitionId: 'd3',
                        url: 'https://api/s/s1/a/a1/r/d3',
                    },
                ],
            }),
            share('s2'),
        ]);
        renderDialog();

        const restricted = await screen.findByTestId('share-renditions');
        expect(restricted.textContent).toContain('Original HD');
    });

    it('lists the links of a larger set, picks the URL to copy and manages their assets', async () => {
        const alternateUrls = [
            {
                id: 'r1',
                name: 'preview',
                displayName: 'Preview',
                url: 'https://api/s/g/a/a1/r/d1',
                assetId: 'a1',
            },
            {
                id: 'r2',
                name: 'preview',
                displayName: 'Preview',
                url: 'https://api/s/g/a/a2/r/d1',
                assetId: 'a2',
            },
            {
                id: 'r3',
                name: 'thumbnail',
                displayName: 'Thumbnail',
                url: 'https://api/s/g/a/a1/r/d2',
                assetId: 'a1',
            },
        ];
        const group = share('g', {name: 'Group', alternateUrls}, [
            asset,
            ...otherAssets,
        ]);
        api.getAssetShares.mockResolvedValue([
            group,
            // Holds another asset only: filtered out
            share('x', {}, otherAssets),
        ]);
        api.updateShare.mockImplementation(
            async (id: string, data: {assets: string[]}) => ({
                ...group,
                id,
                assets: group.assets.filter(a =>
                    data.assets.includes(`/assets/${a.id}`)
                ),
            })
        );
        renderDialog();

        const items = await screen.findAllByTestId('share-item');
        expect(items).toHaveLength(1);
        const item = items[0];
        expect(within(item).getByTestId('share-assets-count').textContent).toBe(
            '3 assets'
        );

        // One link: the share page, or a rendition of the selected asset picked from the label
        const link = within(item).getByTestId('share-link');
        expect(link.textContent).toContain('Asset page');
        expect(link.textContent).toContain('/g/');
        let menu = await openMenu(
            within(link).getByTestId('share-link-choice')
        );
        expect(menu.map(m => m.textContent)).toEqual([
            'Asset page',
            'Preview',
            'Thumbnail',
        ]);
        fireEvent.click(menu[2]);
        await waitFor(() => expect(link.textContent).toContain('Thumbnail'));
        expect(link.textContent).toContain('a/a1/r/d2');

        // The assets of the link, with the URLs of their renditions
        const rows = within(item).getAllByTestId('share-asset-row');
        expect(rows.map(r => r.textContent)).toEqual([
            expect.stringContaining('Photo.jpg'),
            expect.stringContaining('Bravo'),
            expect.stringContaining('Charlie'),
        ]);
        expect(rows[1].querySelector('img')?.getAttribute('src')).toBe(
            'https://cdn/a2.jpg'
        );
        expect(
            (
                within(rows[2]).getByTestId(
                    'share-asset-copy'
                ) as HTMLButtonElement
            ).disabled
        ).toBe(true);
        menu = await openMenu(within(rows[1]).getByTestId('share-asset-copy'));
        expect(menu.map(m => m.textContent)).toEqual(['Preview']);
        fireEvent.click(menu[0]);
        await waitFor(() =>
            expect(misc.copyToClipboard).toHaveBeenCalledWith(
                'https://api/s/g/a/a2/r/d1'
            )
        );

        // Removing an asset keeps the link listed while it holds the selection…
        fireEvent.click(within(rows[2]).getByTestId('share-asset-remove'));
        await waitFor(() =>
            expect(api.updateShare).toHaveBeenCalledWith('g', {
                assets: ['/assets/a1', '/assets/a2'],
            })
        );
        await waitFor(() =>
            expect(
                within(item).getByTestId('share-assets-count').textContent
            ).toBe('2 assets')
        );
        expect(within(item).getAllByTestId('share-asset-row')).toHaveLength(2);

        // The removal can be undone from the toast
        await waitFor(() =>
            expect(toasts.success).toHaveBeenCalledWith(
                'Asset removed from the link',
                expect.anything()
            )
        );
        // The "Link copied" toast of the copy above comes first
        toasts.success.mock.calls
            .find(c => c[0] === 'Asset removed from the link')![1]
            .action.onClick();
        await waitFor(() =>
            expect(api.updateShare).toHaveBeenLastCalledWith('g', {
                assets: ['/assets/a1', '/assets/a2', '/assets/a3'],
            })
        );
        await waitFor(() =>
            expect(
                within(item).getByTestId('share-assets-count').textContent
            ).toBe('3 assets')
        );
        // A non-image asset shows the icon of its kind
        expect(
            within(item)
                .getAllByTestId('share-asset-row')[2]
                .querySelector('img')
        ).toBeNull();

        // …and drops it once the selected asset is removed
        fireEvent.click(within(item).getAllByTestId('share-asset-remove')[0]);
        await waitFor(() =>
            expect(api.updateShare).toHaveBeenLastCalledWith('g', {
                assets: ['/assets/a2', '/assets/a3'],
            })
        );
        await waitFor(() =>
            expect(screen.queryByTestId('share-item')).toBeNull()
        );
    });

    it('reports a failed asset removal without offering to undo it', async () => {
        api.getAssetShares.mockResolvedValue([
            share('g', {name: 'Group'}, [asset, ...otherAssets]),
        ]);
        api.updateShare.mockRejectedValue(new Error('Forbidden'));
        renderDialog();

        const item = await screen.findByTestId('share-item');
        fireEvent.click(within(item).getAllByTestId('share-asset-remove')[2]);
        await waitFor(() =>
            expect(toasts.error).toHaveBeenCalledWith('Forbidden')
        );
        expect(toasts.success).not.toHaveBeenCalled();
        expect(within(item).getAllByTestId('share-asset-row')).toHaveLength(3);
    });

    it('edits the name and dates of a link', async () => {
        api.getAssetShares.mockResolvedValue([
            share('g', {name: 'Group', expiresAt: '2030-06-01T10:00:00.000Z'}, [
                asset,
                ...otherAssets,
            ]),
        ]);
        api.updateShare.mockImplementation(
            async (id: string, data: Record<string, unknown>) =>
                share(
                    id,
                    {
                        name: data.name as string,
                        expiresAt: data.expiresAt as string,
                    },
                    [asset, ...otherAssets]
                )
        );
        renderDialog();

        const item = (await screen.findAllByTestId('share-item'))[0];
        fireEvent.click(within(item).getByLabelText('Edit'));
        const name = within(item).getByLabelText(
            'Name / audience'
        ) as HTMLInputElement;
        expect(name.value).toBe('Group');
        const expires = within(item).getByLabelText(
            'Expires at'
        ) as HTMLInputElement;
        expect(expires.value).toMatch(/^2030-06-01T\d\d:\d\d$/);

        fireEvent.change(name, {target: {value: 'Press'}});
        fireEvent.change(expires, {target: {value: ''}});
        fireEvent.click(within(item).getByText('Save'));

        await waitFor(() => expect(api.updateShare).toHaveBeenCalledTimes(1));
        expect(api.updateShare.mock.calls[0]).toEqual([
            'g',
            {name: 'Press', startsAt: null, expiresAt: null},
        ]);
        await waitFor(() =>
            expect(within(item).queryByText('Save')).toBeNull()
        );
        expect(screen.getByText('Press')).toBeTruthy();
    });

    it('protects a new link with a password of 4 characters at least', async () => {
        api.getAssetShares.mockResolvedValue([]);
        renderDialog();
        fireEvent.click(
            await screen.findByText(
                'Advanced: multiple links with audience and dates'
            )
        );

        fireEvent.click(await screen.findByTestId('share-password-switch'));
        const password = screen.getByTestId(
            'share-password-input'
        ) as HTMLInputElement;
        expect(password.type).toBe('password');
        const create = screen.getByText('Create') as HTMLButtonElement;
        expect(create.disabled).toBe(true);
        fireEvent.change(password, {target: {value: 'abc'}});
        expect(create.disabled).toBe(true);
        fireEvent.change(password, {target: {value: 's3cr3t'}});
        expect(create.disabled).toBe(false);

        fireEvent.click(create);
        await waitFor(() => expect(api.createShare).toHaveBeenCalledTimes(1));
        expect(api.createShare.mock.calls[0][1].password).toBe('s3cr3t');
    });

    it('never offers the file URLs of a protected link, and changes or removes its password', async () => {
        const group = share(
            'g',
            {
                name: 'Group',
                hasPassword: true,
                alternateUrls: [
                    {
                        id: 'r1',
                        name: 'preview',
                        displayName: 'Preview',
                        url: 'https://s3/temporary-signed-url',
                        assetId: 'a1',
                    },
                ],
            } as Partial<Share>,
            [asset, ...otherAssets]
        );
        api.getAssetShares.mockResolvedValue([group]);
        api.updateShare.mockImplementation(
            async (_id: string, data: {password?: string | null}) => ({
                ...group,
                hasPassword: data.password !== null,
            })
        );
        renderDialog();

        const item = await screen.findByTestId('share-item');
        expect(within(item).getByTestId('share-protected')).toBeTruthy();
        // Only the page of the link: no rendition to pick, no URL to copy
        const link = within(item).getByTestId('share-link');
        expect(within(link).queryByTestId('share-link-choice')).toBeNull();
        expect(link.textContent).not.toContain('temporary-signed-url');
        within(item)
            .getAllByTestId('share-asset-copy')
            .forEach(b => expect((b as HTMLButtonElement).disabled).toBe(true));

        // Saving other fields keeps the password
        fireEvent.click(within(item).getByLabelText('Edit'));
        expect(
            within(item).getByTestId('share-password-status').textContent
        ).toContain('Protected by a password');
        fireEvent.click(within(item).getByText('Save'));
        await waitFor(() => expect(api.updateShare).toHaveBeenCalledTimes(1));
        expect(api.updateShare.mock.calls[0][1]).not.toHaveProperty('password');
        await waitFor(() =>
            expect(within(item).queryByText('Save')).toBeNull()
        );

        // Changed
        fireEvent.click(within(item).getByLabelText('Edit'));
        fireEvent.click(within(item).getByText('Change'));
        const save = within(item).getByText('Save') as HTMLButtonElement;
        expect(save.disabled).toBe(true);
        fireEvent.change(within(item).getByTestId('share-password-input'), {
            target: {value: 'another one'},
        });
        fireEvent.click(save);
        await waitFor(() => expect(api.updateShare).toHaveBeenCalledTimes(2));
        expect(api.updateShare.mock.calls[1][1].password).toBe('another one');
        await waitFor(() =>
            expect(within(item).queryByText('Save')).toBeNull()
        );

        // Removed
        fireEvent.click(within(item).getByLabelText('Edit'));
        fireEvent.click(within(item).getByText('Remove'));
        fireEvent.click(within(item).getByText('Save'));
        await waitFor(() => expect(api.updateShare).toHaveBeenCalledTimes(3));
        expect(api.updateShare.mock.calls[2][1].password).toBeNull();
    });
});
