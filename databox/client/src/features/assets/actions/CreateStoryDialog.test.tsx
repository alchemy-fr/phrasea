import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Asset, Workspace} from '@/types/api';
import {
    pagerKey,
    useCollectionStore,
    type CollectionNode,
} from '@/features/collections/collectionStore';
import {CreateStoryDialog, defaultStoryDestination} from './CreateStoryDialog';

const postAsset = vi.fn();
vi.mock('@/lib/api/assets', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/assets')>()),
    postAsset: (...args: unknown[]) => postAsset(...args),
}));

function workspace(createAsset: boolean): Workspace {
    return {
        id: 'w1',
        name: 'WS w1',
        capabilities: {createAsset, createCollection: false},
    } as unknown as Workspace;
}

function node(id: string, createAsset: boolean): CollectionNode {
    return {
        id,
        name: `Col ${id}`,
        workspaceId: 'w1',
        capabilities: {createAsset, createCollection: false},
    } as unknown as CollectionNode;
}

function asset(referenceCollection?: object): Asset {
    return {
        id: 'a1',
        name: 'Asset 1',
        workspace: {id: 'w1', name: 'WS w1'},
        referenceCollection,
    } as unknown as Asset;
}

const inCollection = asset({id: 'c1', name: 'Col c1'});
const inStory = asset({id: 's1', name: 'Story', storyAsset: {id: 'story'}});

function setStore(
    nodes: CollectionNode[],
    workspaceCreateAsset: boolean
): void {
    const ws = workspace(workspaceCreateAsset);
    useCollectionStore.setState({
        workspaces: [ws],
        workspacesById: {w1: ws},
        workspacesLoaded: true,
        collections: Object.fromEntries(nodes.map(n => [n.id, n])),
        pagers: {
            [pagerKey('w1')]: {
                ids: nodes.map(n => n.id),
                loading: false,
                loaded: true,
            },
        },
        loadChildren: vi.fn(async () => undefined),
    });
}

function renderDialog(assets: Asset[]) {
    act(() => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <CreateStoryDialog
                    open
                    onOpenChange={() => undefined}
                    assets={assets}
                />
            </I18nextProvider>
        );
    });
    act(() => {
        fireEvent.change(screen.getByTestId('create-story-name'), {
            target: {value: 'My story'},
        });
    });
}

function submitButton() {
    return screen.getByRole<HTMLButtonElement>('button', {name: 'Create'});
}

function selectionText() {
    return screen.getByTestId('tree-picker-selection').textContent;
}

async function submit() {
    expect(submitButton().disabled).toBe(false);
    act(() => {
        fireEvent.click(submitButton());
    });
    await waitFor(() => expect(postAsset).toHaveBeenCalledTimes(1));

    return postAsset.mock.calls[0][0];
}

describe('CreateStoryDialog', () => {
    beforeEach(() => {
        postAsset.mockReset();
        postAsset.mockResolvedValue({id: 'story', name: 'My story'});
    });

    it('creates the story in the collection of the assets by default', async () => {
        setStore([node('c1', true)], false);
        renderDialog([inCollection]);

        expect(selectionText()).toBe('WS w1Col c1');
        const payload = await submit();
        expect(payload).toMatchObject({
            name: 'My story',
            isStory: true,
            storyAssets: ['a1'],
            collection: '/collections/c1',
        });
        expect(payload).not.toHaveProperty('workspace');
    });

    it('requires another destination when the user cannot create in the default one', () => {
        setStore([node('c1', false)], false);
        renderDialog([inCollection]);

        expect(selectionText()).toBe('No destination selected');
        expect(
            screen.getByText('The story is created where you can add assets.')
        ).toBeTruthy();
        expect(submitButton().disabled).toBe(true);
        expect(
            screen.getByTestId<HTMLButtonElement>('tree-picker-collection')
                .disabled
        ).toBe(true);
        expect(
            screen.getByTestId<HTMLButtonElement>('tree-picker-workspace')
                .disabled
        ).toBe(true);
    });

    it('defaults to the workspace when the first asset belongs to a story', async () => {
        setStore([], true);
        renderDialog([inStory]);

        const payload = await submit();
        expect(payload).toMatchObject({workspace: '/workspaces/w1'});
        expect(payload).not.toHaveProperty('collection');
    });

    it('creates the story in the chosen destination', async () => {
        setStore([node('c1', false), node('c2', true)], false);
        renderDialog([inCollection]);
        expect(submitButton().disabled).toBe(true);

        act(() => {
            fireEvent.click(screen.getByText('Col c2'));
        });

        expect(selectionText()).toBe('WS w1Col c2');
        expect(await submit()).toMatchObject({collection: '/collections/c2'});
    });
});

describe('defaultStoryDestination', () => {
    it('is the workspace root for an asset without reference collection', () => {
        expect(defaultStoryDestination([asset()])).toEqual({
            iri: '/workspaces/w1',
            workspaceId: 'w1',
            label: 'WS w1',
        });
    });
});
