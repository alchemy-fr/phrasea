import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Collection, Workspace} from '@/types/api';
import {Privacy} from '@/types/api';
import {useCollectionStore} from '../../collectionStore';
import {CollectionEditTab} from './CollectionEditTab';

vi.mock('sonner', () => ({toast: {success: vi.fn(), error: vi.fn()}}));

const api = vi.hoisted(() => ({putCollection: vi.fn()}));

vi.mock('@/lib/api/collections', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/collections')>()),
    ...api,
}));

// The workspace nested in a collection comes without its locales
const collection = {
    id: 'c1',
    name: 'Photos',
    translations: {name: {fr: 'Photos FR'}},
    privacy: Privacy.Secret,
    workspace: {id: 'ws', name: 'WS'},
} as unknown as Collection;

function workspace(enabledLocales: string[]): Workspace {
    return {id: 'ws', name: 'WS', enabledLocales} as unknown as Workspace;
}

const ensureWorkspaces = vi.fn(async () => undefined);
const refresh = vi.fn();

function renderTab(ws?: Workspace) {
    useCollectionStore.setState({
        workspacesById: ws ? {ws} : {},
        ensureWorkspaces,
    });

    return render(
        <I18nextProvider i18n={createI18n('en')}>
            <CollectionEditTab collection={collection} refresh={refresh} />
        </I18nextProvider>
    );
}

/** The name field, whichever locale tab is shown */
const nameField = () =>
    screen.getByLabelText('Name', {selector: 'input'}) as HTMLInputElement;

const openTab = (name: RegExp) =>
    fireEvent.mouseDown(screen.getByRole('tab', {name}), {button: 0});

describe('CollectionEditTab', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        useCollectionStore.setState({collections: {}, pagers: {}});
        api.putCollection.mockImplementation(
            async (_id: string, data: Partial<Collection>) => ({
                ...collection,
                ...data,
            })
        );
    });

    it('shows the translations of the name, one tab per workspace locale', async () => {
        renderTab(workspace(['fr', 'en']));

        expect(nameField().value).toBe('Photos');
        expect(screen.getAllByRole('tab')).toHaveLength(3);
        expect(screen.getByRole('tab', {name: /en/})).toBeTruthy();

        openTab(/fr/);

        await waitFor(() => expect(nameField().value).toBe('Photos FR'));
        expect(nameField().placeholder).toBe('Photos');
        expect(ensureWorkspaces).not.toHaveBeenCalled();
    });

    it('adds a translation, keeping the others and the default name', async () => {
        renderTab(workspace(['fr', 'en']));

        openTab(/en/);
        await waitFor(() => expect(nameField().value).toBe(''));
        fireEvent.change(nameField(), {target: {value: 'Pictures'}});
        fireEvent.click(screen.getByRole('button', {name: /Save/}));

        await waitFor(() => expect(refresh).toHaveBeenCalledTimes(1));
        expect(api.putCollection).toHaveBeenCalledTimes(1);
        const [id, data] = api.putCollection.mock.calls[0];
        expect(id).toBe('c1');
        expect(data).toMatchObject({
            name: 'Photos',
            translations: {name: {fr: 'Photos FR', en: 'Pictures'}},
        });
    });

    it('edits the default name alone when the workspace has no locale', async () => {
        renderTab(workspace([]));

        expect(screen.queryAllByRole('tab')).toHaveLength(0);
        fireEvent.change(nameField(), {target: {value: 'Images'}});
        fireEvent.click(screen.getByRole('button', {name: /Save/}));

        await waitFor(() => expect(refresh).toHaveBeenCalledTimes(1));
        expect(api.putCollection.mock.calls[0][1]).toMatchObject({
            name: 'Images',
            translations: {name: {fr: 'Photos FR'}},
        });
    });

    it('loads a workspace missing from the store, then shows its locales', () => {
        renderTab();

        expect(ensureWorkspaces).toHaveBeenCalledWith(['ws']);
        expect(screen.queryAllByRole('tab')).toHaveLength(0);
        expect(nameField().value).toBe('Photos');

        act(() =>
            useCollectionStore.setState({
                workspacesById: {ws: workspace(['fr', 'en'])},
            })
        );

        expect(screen.getAllByRole('tab')).toHaveLength(3);
    });
});
