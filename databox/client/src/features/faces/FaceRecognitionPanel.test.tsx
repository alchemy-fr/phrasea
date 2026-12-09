import {beforeEach, describe, expect, it, vi} from 'vitest';
import {
    act,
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
import type {Asset, WorkspaceIntegration} from '@/types/api';
import {FaceRecognitionPanel} from './FaceRecognitionPanel';

vi.mock('next/link', () => ({
    default: ({href, children, ...props}: any) => (
        <a href={typeof href === 'string' ? href : '#'} {...props}>
            {children}
        </a>
    ),
}));

const realtime = vi.hoisted(() => ({
    handlers: {} as Record<string, (data: unknown) => void>,
}));

vi.mock('@/lib/realtime/RealtimeProvider', () => ({
    useChannelEvent: (
        channel: string,
        event: string,
        callback: (data: unknown) => void
    ) => {
        realtime.handlers[`${channel}|${event}`] = callback;
    },
}));

const {api} = vi.hoisted(() => ({
    api: {
        runIntegrationAction: vi.fn(),
        patchAssetAttribute: vi.fn(),
        deleteAssetAttribute: vi.fn(),
        getAttributeEntities: vi.fn(),
        getAttributeEntity: vi.fn(),
        loadAttributeEntity: vi.fn(),
        putAttributeEntity: vi.fn(),
        getAttributesOfDefinition: vi.fn(),
        getAssetsByIds: vi.fn(),
    },
}));

vi.mock('@/lib/api/integrations', async importOriginal => {
    const actual =
        await importOriginal<typeof import('@/lib/api/integrations')>();

    return {...actual, runIntegrationAction: api.runIntegrationAction};
});
vi.mock('@/lib/api/assets', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/assets')>();

    return {
        ...actual,
        patchAssetAttribute: api.patchAssetAttribute,
        deleteAssetAttribute: api.deleteAssetAttribute,
        getAssetsByIds: api.getAssetsByIds,
    };
});
vi.mock('@/lib/api/metadata', async importOriginal => {
    const actual = await importOriginal<typeof import('@/lib/api/metadata')>();

    return {
        ...actual,
        getAttributeEntities: api.getAttributeEntities,
        getAttributeEntity: api.getAttributeEntity,
        loadAttributeEntity: api.loadAttributeEntity,
        putAttributeEntity: api.putAttributeEntity,
        getAttributesOfDefinition: api.getAttributesOfDefinition,
    };
});

// The detection status the server answers
const detection = vi.hoisted(() => ({pending: false}));

const integration = {
    id: 'int-1',
    integration: 'core.face_recognition',
    workspace: {id: 'ws'},
    capabilities: {use: true, interact: true},
    config: {
        entityList: 'list-1',
        attribute: 'persons',
        attributeDefinition: 'def-1',
    },
} as unknown as WorkspaceIntegration;

const asset = {
    id: 'asset-1',
    name: 'Group photo',
    preview: {file: {url: 'https://cdn.test/preview.jpg'}},
    capabilities: {edit: true},
    attributes: [
        {
            id: 'attr-1',
            definition: {id: 'def-1', slug: 'persons'},
            value: {id: 'unknown-1', value: null, status: 1},
            origin: 'machine',
            confidence: 0.9,
            assetAnnotations: [{type: 'face', x: 0.1, y: 0.1, w: 0.2, h: 0.3}],
        },
        {
            id: 'attr-2',
            definition: {id: 'def-1', slug: 'persons'},
            value: {id: 'alice', value: 'Alice', status: 0},
            origin: 'machine',
            confidence: 0.75,
            assetAnnotations: [{type: 'face', x: 0.6, y: 0.1, w: 0.2, h: 0.3}],
        },
        {
            id: 'attr-3',
            definition: {id: 'def-2', slug: 'keywords'},
            value: 'sea',
            origin: 'human',
        },
    ],
} as unknown as Asset;

// Faces named by a user: the reference faces of a person
function referencesOf(entityId: string) {
    const face = (id: string, assetValue: unknown, x = 0.2) => ({
        id,
        definition: {id: 'def-1', slug: 'persons'},
        value: {id: entityId, value: entityId, status: 0},
        origin: 'human',
        asset: assetValue,
        assetAnnotations: [{type: 'face', x, y: 0.2, w: 0.2, h: 0.3}],
    });

    return {
        attributes: {
            items: [
                face(`${entityId}-ref-1`, `/assets/${entityId}-asset-1`),
                face(`${entityId}-ref-2`, {id: `${entityId}-asset-2`}),
                // Without a box: not a face to show
                {
                    ...face(`${entityId}-ref-3`, `/assets/${entityId}-asset-1`),
                    assetAnnotations: [],
                },
                // On an asset the user cannot read
                face(`${entityId}-ref-4`, `/assets/${entityId}-hidden`),
            ],
        },
        assets: [
            {
                id: `${entityId}-asset-2`,
                name: `${entityId} portrait`,
                preview: {file: {url: 'https://cdn.test/2.jpg'}},
            },
            {
                id: `${entityId}-asset-1`,
                name: `${entityId} at sea`,
                preview: {file: {url: 'https://cdn.test/1.jpg'}},
            },
        ],
    };
}

function mockReferences(...entityIds: string[]) {
    const references = Object.fromEntries(
        entityIds.map(id => [id, referencesOf(id)])
    );
    api.getAttributesOfDefinition.mockImplementation(
        async ({value}: {value: string}) =>
            references[value]?.attributes ?? {items: []}
    );
    api.getAssetsByIds.mockImplementation(async (ids: string[]) =>
        Object.values(references)
            .flatMap(r => r.assets)
            .filter(a => ids.includes(a.id))
    );
}

function renderPanel(props: Partial<{asset: Asset}> = {}) {
    const i18n = createI18n('en');
    const queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    });

    return render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={i18n}>
                <TooltipPrimitive.Provider>
                    <FaceRecognitionPanel
                        integration={integration}
                        asset={props.asset ?? asset}
                        file={{id: 'file-1'} as any}
                    />
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

// cmdk needs them, jsdom has none
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;
Element.prototype.scrollIntoView ??= () => {};

describe('FaceRecognitionPanel', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        realtime.handlers = {};
        detection.pending = false;
        api.getAttributesOfDefinition.mockResolvedValue({items: []});
        api.getAssetsByIds.mockResolvedValue([]);
        api.runIntegrationAction.mockImplementation(
            async (_integrationId: string, action: string) =>
                action === 'status'
                    ? {pending: detection.pending}
                    : {pending: true}
        );
    });

    const detectButton = () =>
        screen.getByTestId('faces-detect') as HTMLButtonElement;

    it('reads the faces from the attributes of the asset and confirms one', async () => {
        api.patchAssetAttribute.mockResolvedValue({
            ...(asset.attributes[1] as object),
            origin: 'human',
        });
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        expect(cards).toHaveLength(2);
        expect(screen.getByText('Unnamed')).toBeTruthy();
        expect(screen.getByText('Recognized · 75%')).toBeTruthy();
        expect(
            realtime.handlers[
                'private-asset-asset-1|integration:core.face_recognition'
            ]
        ).toBeTypeOf('function');

        fireEvent.click(
            cards[1].querySelector('[data-testid=face-confirm]') as HTMLElement
        );
        await waitFor(() =>
            expect(api.patchAssetAttribute).toHaveBeenCalledWith('attr-2', {
                value: 'alice',
            })
        );
    });

    it('names an unknown face with a named person only', async () => {
        api.getAttributeEntities.mockResolvedValue({
            items: [{id: 'bob', value: 'Bob', status: 0}],
        });
        api.patchAssetAttribute.mockResolvedValue({
            ...(asset.attributes[0] as object),
            origin: 'human',
        });
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        fireEvent.click(within(cards[0]).getByRole('combobox'));
        fireEvent.click(await screen.findByText('Bob'));

        expect(api.getAttributeEntities).toHaveBeenCalledWith(
            expect.objectContaining({list: 'list-1', status: 0})
        );
        await waitFor(() =>
            expect(api.patchAssetAttribute).toHaveBeenCalledWith('attr-1', {
                value: 'bob',
            })
        );
    });

    it('names the unknown person of a face', async () => {
        api.getAttributeEntities.mockResolvedValue({items: []});
        api.putAttributeEntity.mockResolvedValue({
            id: 'unknown-1',
            value: 'Carol',
            status: 0,
        });
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        fireEvent.click(within(cards[0]).getByRole('combobox'));
        fireEvent.change(
            await screen.findByPlaceholderText('Search or type a name…'),
            {
                target: {value: 'Carol'},
            }
        );
        fireEvent.click(await screen.findByText('New person « Carol »'));

        await waitFor(() =>
            expect(api.putAttributeEntity).toHaveBeenCalledWith('unknown-1', {
                value: 'Carol',
                status: 0,
            })
        );
        expect(api.patchAssetAttribute).not.toHaveBeenCalled();
    });

    it('tells to type a name while nobody is named', async () => {
        api.getAttributeEntities.mockResolvedValue({items: []});
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        fireEvent.click(within(cards[0]).getByRole('combobox'));

        expect(
            await screen.findByText(
                'No person named yet: type a name to name this face.'
            )
        ).toBeTruthy();
    });

    it('runs the detection on the asset and shows it pending', async () => {
        renderPanel({asset: {...asset, attributes: []} as Asset});

        expect(await screen.findByText('No face detected')).toBeTruthy();
        await waitFor(() =>
            expect(api.runIntegrationAction).toHaveBeenCalledWith(
                'int-1',
                'status',
                {assetId: 'asset-1'}
            )
        );
        expect(detectButton().disabled).toBe(false);
        expect(screen.queryByTestId('faces-detect-pending')).toBeNull();

        fireEvent.click(detectButton());
        await waitFor(() =>
            expect(api.runIntegrationAction).toHaveBeenCalledWith(
                'int-1',
                'analyze',
                {assetId: 'asset-1'}
            )
        );
        // Without reading the status again (the server still answers "free")
        expect(await screen.findByTestId('faces-detect-pending')).toBeTruthy();
        expect(screen.getByText('Face detection pending…')).toBeTruthy();
        expect(detectButton().disabled).toBe(true);
        expect(
            api.runIntegrationAction.mock.calls.filter(
                ([, action]) => action === 'status'
            )
        ).toHaveLength(1);
    });

    it('shows a detection already pending and its end', async () => {
        detection.pending = true;
        renderPanel();

        expect(await screen.findByTestId('faces-detect-pending')).toBeTruthy();
        expect(detectButton().disabled).toBe(true);

        detection.pending = false;
        act(() =>
            realtime.handlers[
                'private-asset-asset-1|integration:core.face_recognition'
            ]({pending: false})
        );
        await waitFor(() =>
            expect(screen.queryByTestId('faces-detect-pending')).toBeNull()
        );
        expect(detectButton().disabled).toBe(false);
    });

    it('shows the reference faces of the person proposed for a recognized face', async () => {
        mockReferences('alice');
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        const strip = await within(cards[1]).findByTestId('face-references');
        expect(within(cards[1]).getByText('Compare with')).toBeTruthy();

        const references = within(strip).getAllByTestId('face-reference');
        expect(references).toHaveLength(2);
        expect(references.map(r => r.getAttribute('aria-label'))).toEqual([
            'alice at sea',
            'alice portrait',
        ]);
        expect(references[0].getAttribute('href')).toMatch(
            /^\/assets\/alice-asset-1\//
        );
        expect(
            references.every(r => r.querySelector('[data-testid=face-crop]'))
        ).toBe(true);

        expect(api.getAttributesOfDefinition).toHaveBeenCalledWith(
            {
                definition: 'def-1',
                value: 'alice',
                origin: 'human',
                limit: 3,
            },
            expect.anything()
        );
        expect(api.getAssetsByIds).toHaveBeenCalledWith(
            ['alice-asset-1', 'alice-asset-2', 'alice-hidden'],
            {},
            expect.anything()
        );

        // Neither on the unknown face
        expect(within(cards[0]).queryByTestId('face-references')).toBeNull();
        expect(within(cards[0]).queryByText('Compare with')).toBeNull();
    });

    it('shows no reference face for a face named by a user', async () => {
        mockReferences('alice');
        renderPanel({
            asset: {
                ...asset,
                attributes: asset.attributes.map(a =>
                    a.id === 'attr-2' ? {...a, origin: 'human'} : a
                ),
            } as Asset,
        });

        const cards = await screen.findAllByTestId('face-card');
        expect(within(cards[1]).getByText('Named')).toBeTruthy();
        expect(screen.queryByTestId('face-references')).toBeNull();
        expect(screen.queryByText('Compare with')).toBeNull();
        expect(api.getAttributesOfDefinition).not.toHaveBeenCalled();
    });

    it('tells when the proposed person has no reference face to show', async () => {
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        expect(
            await within(cards[1]).findByText('No reference face available')
        ).toBeTruthy();
        expect(screen.queryByTestId('face-references')).toBeNull();
    });

    it('shows the reference faces of each person of the picker', async () => {
        mockReferences('bob');
        api.getAttributeEntities.mockResolvedValue({
            items: [
                {id: 'bob', value: 'Bob', status: 0},
                {id: 'dave', value: 'Dave', status: 0},
            ],
        });
        renderPanel();

        const cards = await screen.findAllByTestId('face-card');
        const trigger = within(cards[0]).getByRole('combobox');
        fireEvent.click(trigger);

        const bob = (await screen.findByText('Bob')).closest(
            '[cmdk-item]'
        ) as HTMLElement;
        await waitFor(() =>
            expect(within(bob).getAllByTestId('face-reference')).toHaveLength(2)
        );
        // Not links: clicking anywhere on the option picks the person
        expect(bob.querySelector('a')).toBeNull();
        expect(api.getAttributesOfDefinition).toHaveBeenCalledWith(
            expect.objectContaining({
                definition: 'def-1',
                value: 'bob',
                origin: 'human',
            }),
            expect.anything()
        );

        const dave = screen
            .getByText('Dave')
            .closest('[cmdk-item]') as HTMLElement;
        await waitFor(() =>
            expect(api.getAttributesOfDefinition).toHaveBeenCalledWith(
                expect.objectContaining({value: 'dave'}),
                expect.anything()
            )
        );
        expect(within(dave).queryByTestId('face-reference')).toBeNull();
        expect(
            within(dave).queryByText('No reference face available')
        ).toBeNull();
        expect(
            trigger.querySelector('[data-testid=face-references]')
        ).toBeNull();
    });
});
