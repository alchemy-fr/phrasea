import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, render, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {
    AssetTypeFilter,
    type Attribute,
    type AttributeDefinition,
} from '@/types/api';
import {NO_LOCALE} from '@/lib/utils/locale';
import {useAttributeEditor} from './useAttributeEditor';

const {api} = vi.hoisted(() => ({
    api: {getAttributeDefinitionsPage: vi.fn(), getAssetAttributes: vi.fn()},
}));

vi.mock('@/lib/api/metadata', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/metadata')>()),
    getAttributeDefinitionsPage: api.getAttributeDefinitionsPage,
}));

vi.mock('@/lib/api/assets', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/assets')>()),
    getAssetAttributes: api.getAssetAttributes,
}));

function definition(
    id: string,
    props: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id,
        slug: id,
        name: id,
        type: 'text',
        workspace: '/workspaces/ws',
        editable: true,
        editableInGui: true,
        canEdit: true,
        enabled: true,
        ...props,
    } as unknown as AttributeDefinition;
}

type Editor = ReturnType<typeof useAttributeEditor>;
type Options = Partial<Parameters<typeof useAttributeEditor>[0]>;

function Harness({
    onRender,
    options,
}: {
    onRender: (editor: Editor) => void;
    options?: Options;
}) {
    onRender(
        useAttributeEditor({
            workspaceId: 'ws',
            target: AssetTypeFilter.Asset,
            ...options,
        })
    );

    return null;
}

const i18n = createI18n('en');

function renderEditor(options?: Options) {
    const result = {current: undefined as unknown as Editor};
    render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={i18n}>
                <Harness
                    onRender={e => (result.current = e)}
                    options={options}
                />
            </I18nextProvider>
        </QueryClientProvider>
    );

    return result;
}

describe('useAttributeEditor', () => {
    it('keeps the edits when the next page of definitions comes', async () => {
        api.getAttributeDefinitionsPage.mockImplementation(
            async ({url}: {url?: string}) =>
                url
                    ? {items: [definition('d2')], total: 2}
                    : {items: [definition('d1')], total: 2, next: '/page-2'}
        );
        const result = renderEditor();
        await waitFor(() => expect(result.current.definitions.d1).toBeTruthy());
        expect(api.getAttributeDefinitionsPage).toHaveBeenCalledWith(
            expect.objectContaining({workspaceId: 'ws', limit: 100}),
            expect.anything()
        );

        act(() => {
            result.current.onChange('d1', NO_LOCALE, {id: 'n1', value: 'Hi'});
        });
        expect(result.current.hasMore).toBe(true);

        act(() => result.current.loadMore());
        await waitFor(() => expect(result.current.definitions.d2).toBeTruthy());

        expect(result.current.attributes.d1[NO_LOCALE]).toEqual({
            id: 'n1',
            value: 'Hi',
        });
        expect(result.current.attributes.d2).toEqual({});
        expect(result.current.dirty).toBe(true);
        expect(result.current.hasMore).toBe(false);
    });

    describe('limits', () => {
        const keywords = definition('keywords', {
            type: 'keyword',
            multiple: true,
            minEntries: 1,
            maxEntries: 2,
        } as Partial<AttributeDefinition>);
        const title = definition('title', {maxLength: 5});

        beforeEach(() => {
            vi.clearAllMocks();
            api.getAttributeDefinitionsPage.mockResolvedValue({
                items: [title, keywords],
                total: 2,
            });
        });

        it('asks for the mandatory attributes of a new asset', async () => {
            const editor = renderEditor();
            await waitFor(() =>
                expect(editor.current.definitions.keywords).toBeTruthy()
            );

            expect(editor.current.hasErrors).toBe(true);
            expect(editor.current.errors).toEqual({
                keywords: {
                    entries: 'This attribute is mandatory: 1 value at least',
                    localeEntries: {},
                    values: {},
                },
            });

            act(() => {
                editor.current.onChange('keywords', NO_LOCALE, [
                    {id: 'new-1', value: 'one'},
                ]);
            });
            expect(editor.current.hasErrors).toBe(false);

            act(() => {
                editor.current.onChange('title', NO_LOCALE, {
                    id: 'new-2',
                    value: 'Too long',
                });
            });
            expect(editor.current.hasErrors).toBe(true);
            expect(editor.current.errors.title.values['new-2']).toBe(
                'This value is too long: 8 characters, 5 at most'
            );
        });

        it('only judges what changed on an existing asset', async () => {
            api.getAssetAttributes.mockResolvedValue([
                {
                    id: 'x1',
                    definition: title,
                    value: 'Far too long',
                    origin: 'human',
                    multiple: false,
                },
            ] as unknown as Attribute[]);
            const editor = renderEditor({assetId: 'a1'});
            await waitFor(() =>
                expect(
                    editor.current.attributes.title?.[NO_LOCALE]
                ).toBeTruthy()
            );

            // Neither the value out of its limits, nor the mandatory attribute left empty
            expect(editor.current.hasErrors).toBe(false);

            act(() => {
                editor.current.onChange('keywords', NO_LOCALE, [
                    {id: 'new-1', value: 'one'},
                    {id: 'new-2', value: 'two'},
                    {id: 'new-3', value: 'three'},
                ]);
            });
            expect(editor.current.hasErrors).toBe(true);
            expect(editor.current.errors).toEqual({
                keywords: {
                    entries: undefined,
                    localeEntries: {
                        [NO_LOCALE]: 'Too many values: 3, 2 at most',
                    },
                    values: {},
                },
            });

            act(() => editor.current.reset());
            expect(editor.current.hasErrors).toBe(false);
        });

        it('loads every page of definitions on demand', async () => {
            api.getAttributeDefinitionsPage.mockImplementation(
                async ({url}: {url?: string}) =>
                    url === '/page-3'
                        ? {items: [keywords], total: 3}
                        : url === '/page-2'
                          ? {
                                items: [definition('d2')],
                                total: 3,
                                next: '/page-3',
                            }
                          : {items: [title], total: 3, next: '/page-2'}
            );
            const editor = renderEditor({allDefinitions: true});

            expect(editor.current.definitionsPending).toBe(true);
            await waitFor(() =>
                expect(editor.current.definitionsPending).toBe(false)
            );
            expect(Object.keys(editor.current.definitions)).toEqual([
                'title',
                'd2',
                'keywords',
            ]);
            expect(editor.current.hasErrors).toBe(true);
        });

        it('stops loading the definitions on a failed page', async () => {
            api.getAttributeDefinitionsPage.mockImplementation(
                async ({url}: {url?: string}) => {
                    if (url) {
                        throw new Error('down');
                    }

                    return {items: [title], total: 2, next: '/page-2'};
                }
            );
            const editor = renderEditor({allDefinitions: true});

            await waitFor(() =>
                expect(editor.current.definitionsPending).toBe(false)
            );
            expect(editor.current.hasMore).toBe(true);
            expect(api.getAttributeDefinitionsPage).toHaveBeenCalledTimes(2);
        });
    });
});
