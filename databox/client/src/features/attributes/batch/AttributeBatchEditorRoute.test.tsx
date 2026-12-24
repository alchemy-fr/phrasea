import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {act, cleanup, fireEvent, render, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {type AttributeDefinition, AttributeType} from '@/types/api';
import {AttributeBatchEditorRoute} from './AttributeBatchEditorRoute';

function definition(
    id: string,
    name: string,
    extra: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id,
        slug: id,
        name,
        type: AttributeType.Text,
        workspace: '/workspaces/ws',
        editable: true,
        editableInGui: true,
        canEdit: true,
        enabled: true,
        ...extra,
    } as unknown as AttributeDefinition;
}

const mocks = vi.hoisted(() => ({
    definitionList: {
        items: [] as unknown[],
        hasMore: false,
        loading: false,
        loadingMore: false,
        error: undefined,
        loadMore: () => {},
        loadAll: async () => {},
    },
}));

vi.mock('@/lib/api/assets', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/assets')>()),
    getAssetsByIds: async (ids: string[]) =>
        ids.map(id => ({
            id,
            name: id,
            workspace: {id: 'ws'},
            attributes: [],
        })),
}));
vi.mock('@/lib/api/metadata', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/metadata')>()),
    getAssetDataTemplates: async () => ({items: [], total: 0}),
}));
vi.mock('@/features/attributes/useAttributeDefinitionList', () => ({
    useAttributeDefinitionList: () => mocks.definitionList,
}));
vi.mock('@/components/modals/RouteDialog', async importOriginal => ({
    ...(await importOriginal<
        typeof import('@/components/modals/RouteDialog')
    >()),
    useCloseRoute: () => () => {},
}));
vi.mock('@alchemy/ui/modals/ModalProvider', async importOriginal => ({
    ...(await importOriginal<
        typeof import('@alchemy/ui/modals/ModalProvider')
    >()),
    useModals: () => ({openModal: () => {}}),
}));
vi.mock('@/features/assets/list/AssetThumb', () => ({
    AssetThumb: () => null,
}));
vi.mock('@/features/assets/player/FilePlayer', () => ({
    FilePlayer: () => null,
}));

const i18n = createI18n('en');

const title = () =>
    document.querySelector('[data-batch-values] h2')?.textContent;
const byId = (id: string) => document.getElementById(id) as HTMLInputElement;
const focused = () => document.activeElement as HTMLElement;
const listButton = (name: string) =>
    Array.from(document.querySelectorAll<HTMLElement>('aside button')).find(b =>
        b.textContent?.startsWith(name)
    )!;

/** Presses Tab on `el`, returns whether the browser behavior was kept */
function tab(el: Element, shiftKey = false): boolean {
    return fireEvent.keyDown(el, {key: 'Tab', shiftKey});
}

async function openEditor(definitions: AttributeDefinition[]) {
    mocks.definitionList.items = definitions;
    render(
        <I18nextProvider i18n={i18n}>
            <QueryClientProvider
                client={
                    new QueryClient({
                        defaultOptions: {queries: {retry: false}},
                    })
                }
            >
                <TooltipPrimitive.Provider>
                    <AttributeBatchEditorRoute />
                </TooltipPrimitive.Provider>
            </QueryClientProvider>
        </I18nextProvider>
    );
    await waitFor(() => expect(title()).toBeTruthy());
}

describe('AttributeBatchEditorRoute', () => {
    const definitions = [
        definition('d1', 'Title'),
        definition('d2', 'Description'),
        definition('d3', 'Keywords', {multiple: true, maxLength: 5}),
        definition('d4', 'Locked', {canEdit: false}),
    ];

    beforeEach(() => {
        sessionStorage.setItem('dbx.batch-edit', JSON.stringify(['a1', 'a2']));
        const Observer = class {
            observe() {}
            unobserve() {}
            disconnect() {}
        };
        vi.stubGlobal('IntersectionObserver', Observer);
        vi.stubGlobal('ResizeObserver', Observer);
    });

    afterEach(() => {
        cleanup();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        sessionStorage.clear();
    });

    it('labels the button selecting every asset without its shortcut', async () => {
        await openEditor(definitions);

        const button = Array.from(document.querySelectorAll('button')).find(b =>
            b.textContent?.includes('Select all')
        )!;
        expect(button.textContent?.trim()).toBe('Select all');
    });

    it('focuses the field of the current attribute when it opens', async () => {
        await openEditor(definitions);

        expect(title()).toBe('Description');
        expect(focused()).toBe(byId('batch-d2'));
        expect(listButton('Description').getAttribute('aria-current')).toBe(
            'true'
        );
        expect(listButton('Title').getAttribute('aria-current')).toBeNull();
    });

    it('moves to the field of the next attribute on Tab', async () => {
        await openEditor(definitions);

        expect(tab(focused())).toBe(false);
        expect(title()).toBe('Keywords');
        expect(focused()).toBe(byId('batch-add-d3'));

        // Over the attribute the user cannot edit, back to the first one
        expect(tab(focused())).toBe(false);
        expect(title()).toBe('Title');
        expect(focused()).toBe(byId('batch-d1'));

        expect(tab(focused(), true)).toBe(false);
        expect(title()).toBe('Keywords');
        expect(focused()).toBe(byId('batch-add-d3'));
    });

    it('moves on from the body as well', async () => {
        await openEditor(definitions);
        focused().blur();

        expect(tab(document.body)).toBe(false);
        expect(title()).toBe('Keywords');
        expect(focused()).toBe(byId('batch-add-d3'));
    });

    it('focuses the field of an attribute picked in the list', async () => {
        await openEditor(definitions);

        fireEvent.click(listButton('Title'));
        expect(title()).toBe('Title');
        expect(focused()).toBe(byId('batch-d1'));
    });

    it('drops the focus request of an attribute without a field', async () => {
        await openEditor(definitions);

        fireEvent.click(listButton('Locked'));
        expect(title()).toBe('Locked');
        const undo = document.querySelector<HTMLElement>(
            'button[aria-label="Undo"]'
        )!;
        // Its tooltip opens on focus
        act(() => undo.focus());

        fireEvent.click(undo);
        expect(title()).toBe('Description');
        expect(focused()).toBe(undo);
    });

    it('does not move the focus on undo', async () => {
        await openEditor(definitions);
        tab(focused());
        expect(title()).toBe('Keywords');
        const undo = document.querySelector<HTMLElement>(
            'button[aria-label="Undo"]'
        )!;
        // Its tooltip opens on focus
        act(() => undo.focus());

        fireEvent.click(undo);
        expect(title()).toBe('Description');
        expect(focused()).toBe(undo);
    });

    it('leaves Tab to what is rendered out of the editor', async () => {
        await openEditor(definitions);
        const outside = document.createElement('input');
        document.body.appendChild(outside);
        outside.focus();

        expect(tab(outside)).toBe(true);
        expect(title()).toBe('Description');
        expect(focused()).toBe(outside);

        outside.remove();
    });

    it('applies the value being typed to its own attribute before moving', async () => {
        await openEditor(definitions);
        vi.useFakeTimers();

        fireEvent.change(byId('batch-d2'), {target: {value: 'typed'}});
        tab(focused());
        expect(title()).toBe('Keywords');
        act(() => {
            vi.advanceTimersByTime(1000);
        });
        expect(
            document.querySelector('[data-batch-values] ul')?.textContent
        ).toBe('');
        expect(listButton('Description').textContent).toBe('Descriptiontyped');

        tab(focused(), true);
        expect(title()).toBe('Description');
        expect(byId('batch-d2').value).toBe('typed');
    });

    it('applies the value being typed when the focus leaves the field', async () => {
        await openEditor(definitions);

        fireEvent.change(byId('batch-d2'), {target: {value: 'typed'}});
        fireEvent.blur(byId('batch-d2'));

        expect(listButton('Description').textContent).toBe('Descriptiontyped');
    });

    it('adds the typed value of a multi-valued attribute on Tab', async () => {
        await openEditor(definitions);
        tab(focused());

        fireEvent.change(byId('batch-add-d3'), {target: {value: 'one'}});
        expect(tab(focused())).toBe(false);
        expect(title()).toBe('Title');
        expect(focused()).toBe(byId('batch-d1'));

        tab(focused(), true);
        expect(title()).toBe('Keywords');
        expect(
            document.querySelector('[data-batch-values] ul')?.textContent
        ).toContain('one');
        // The typed value does not follow the user from an attribute to another
        expect(byId('batch-add-d3').value).toBe('');
    });

    it('stays in the field of a multi-valued attribute on a value out of its limits', async () => {
        await openEditor(definitions);
        tab(focused());

        fireEvent.change(byId('batch-add-d3'), {target: {value: 'too long'}});
        expect(tab(focused())).toBe(false);
        expect(title()).toBe('Keywords');
        expect(focused()).toBe(byId('batch-add-d3'));
        expect(byId('batch-add-d3').value).toBe('too long');
    });

    it('keeps Tab in a field made of several controls', async () => {
        await openEditor([
            definition('d1', 'Title'),
            definition('d5', 'Tint', {type: AttributeType.Color}),
        ]);
        expect(title()).toBe('Tint');
        const hex = byId('batch-d5');
        const swatch = document.querySelector<HTMLElement>(
            '[data-batch-field] button'
        )!;
        // The field to type in, not the swatch laid before it
        expect(focused()).toBe(hex);

        expect(tab(hex, true)).toBe(true);
        swatch.focus();
        expect(tab(swatch)).toBe(true);
        expect(title()).toBe('Tint');

        // Out of its first and last controls, to another attribute
        expect(tab(swatch, true)).toBe(false);
        expect(title()).toBe('Title');
        tab(focused());
        expect(title()).toBe('Tint');
        expect(tab(focused())).toBe(false);
        expect(title()).toBe('Title');
    });

    it('keeps the focus in the field of the only attribute to edit', async () => {
        await openEditor([definitions[2], definitions[3]]);
        expect(title()).toBe('Locked');
        fireEvent.click(listButton('Keywords'));
        const undo = document.querySelector<HTMLButtonElement>(
            'button[aria-label="Undo"]'
        )!;
        fireEvent.click(undo);
        fireEvent.click(document.querySelector('button[aria-label="Redo"]')!);
        expect(title()).toBe('Keywords');
        expect(focused()).not.toBe(byId('batch-add-d3'));

        expect(tab(document.body)).toBe(false);
        expect(title()).toBe('Keywords');
        expect(focused()).toBe(byId('batch-add-d3'));
    });
});
