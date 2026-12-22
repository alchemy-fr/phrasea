import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {ModalProvider} from '@alchemy/ui/modals/ModalProvider';
import {RoutePathProvider} from '@/lib/navigation/routePath';
import type {AttributeDefinition, Workspace} from '@/types/api';
import {AssetType, AttributeType} from '@/types/api';
import {AttributeDefinitionsTab} from './AttributeDefinitionsTab';

const {router, auth, toast} = vi.hoisted(() => ({
    router: {push: vi.fn()},
    auth: {roles: [] as string[]},
    toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()},
}));

vi.mock('next/navigation', () => ({
    usePathname: () => '/workspaces/ws/manage/attributes',
    useRouter: () => router,
}));

vi.mock('sonner', () => ({toast}));

vi.mock('@/lib/auth/AuthProvider', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/auth/AuthProvider')>()),
    useAuth: () => ({hasRole: (role: string) => auth.roles.includes(role)}),
}));

// Ace is not for jsdom: a plain textarea stands in for the template editors
vi.mock('@/components/form/code/CodeEditor', () => ({
    CodeEditor: ({
        value,
        onChange,
    }: {
        value: string;
        onChange: (v: string) => void;
    }) => <textarea value={value} onChange={e => onChange(e.target.value)} />,
}));

const api = vi.hoisted(() => ({
    getAttributeDefinitionsPage: vi.fn(),
    getAttributeDefinition: vi.fn(),
    getAttributeFieldTypes: vi.fn(),
    getAttributePolicies: vi.fn(),
    getMetadataTags: vi.fn(),
    putAttributeDefinition: vi.fn(),
    duplicateAttributeDefinition: vi.fn(),
}));

vi.mock('@/lib/api/metadata', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/api/metadata')>()),
    ...api,
}));

function definition(
    type: AttributeType,
    aiPrompt: string | null = null
): AttributeDefinition {
    return {
        '@id': '/attribute-definitions/a1',
        'id': 'a1',
        'name': 'Description',
        'slug': 'description',
        type,
        'enabled': true,
        'editable': true,
        'policy': null,
        'entityList': null,
        'translations': {},
        'target': AssetType.Asset,
        'multiple': false,
        'translatable': false,
        'fillFromName': false,
        'useAsName': false,
        aiPrompt,
    } as unknown as AttributeDefinition;
}

beforeAll(() => {
    globalThis.IntersectionObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    } as unknown as typeof IntersectionObserver;
});

function renderTab(
    d: AttributeDefinition,
    navigate: (segments: string[]) => void = () => undefined
) {
    api.getAttributeDefinitionsPage.mockResolvedValue({
        total: 1,
        items: [d],
    });
    api.getAttributeDefinition.mockResolvedValue(d);

    return render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={createI18n('en')}>
                <ModalProvider>
                    <RoutePathProvider value={{segments: ['a1'], navigate}}>
                        <AttributeDefinitionsTab
                            workspace={
                                {
                                    id: 'ws',
                                    name: 'Workspace',
                                } as unknown as Workspace
                            }
                            refresh={() => undefined}
                        />
                    </RoutePathProvider>
                </ModalProvider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

const aiPromptField = () =>
    screen.queryByPlaceholderText(
        'Describe the picture in two or three sentences'
    ) as HTMLTextAreaElement | null;

describe('AttributeDefinitionsTab AI prompt', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.getAttributeFieldTypes.mockResolvedValue([]);
        api.getAttributePolicies.mockResolvedValue({total: 0, items: []});
        api.getMetadataTags.mockResolvedValue([]);
        api.putAttributeDefinition.mockImplementation(
            async (_id: string, data: Partial<AttributeDefinition>) => ({
                ...definition(AttributeType.Textarea),
                ...data,
            })
        );
    });

    it('edits the AI prompt of a supported type', async () => {
        renderTab(definition(AttributeType.Textarea, 'Describe it'));

        await waitFor(() => expect(aiPromptField()?.value).toBe('Describe it'));
        fireEvent.change(aiPromptField()!, {
            target: {value: '  Describe the cat  '},
        });
        fireEvent.click(screen.getByRole('button', {name: /Save/}));

        await waitFor(() =>
            expect(api.putAttributeDefinition).toHaveBeenCalledTimes(1)
        );
        expect(api.putAttributeDefinition.mock.calls[0][1]).toMatchObject({
            aiPrompt: 'Describe the cat',
        });
    });

    it('removes an emptied AI prompt', async () => {
        renderTab(definition(AttributeType.Keyword, 'Main subject'));

        await waitFor(() =>
            expect(aiPromptField()?.value).toBe('Main subject')
        );
        fireEvent.change(aiPromptField()!, {target: {value: ' '}});
        fireEvent.click(screen.getByRole('button', {name: /Save/}));

        await waitFor(() =>
            expect(api.putAttributeDefinition).toHaveBeenCalledTimes(1)
        );
        expect(api.putAttributeDefinition.mock.calls[0][1].aiPrompt).toBe(null);
    });

    it('hides the AI prompt of the types the describer cannot fill', async () => {
        renderTab(definition(AttributeType.GeoPoint));

        await waitFor(() => expect(screen.getByText('Slug')).toBeTruthy());
        expect(aiPromptField()).toBe(null);

        fireEvent.click(screen.getByRole('button', {name: /Save/}));
        await waitFor(() =>
            expect(api.putAttributeDefinition).toHaveBeenCalledTimes(1)
        );
        expect(api.putAttributeDefinition.mock.calls[0][1]).not.toHaveProperty(
            'aiPrompt',
            expect.anything()
        );
    });
});

describe('AttributeDefinitionsTab type change', () => {
    const fieldTypes = [
        {name: 'boolean', displayName: 'Boolean', changeableTo: ['text']},
        {
            name: 'entity',
            displayName: 'Entity',
            changeableTo: ['keyword', 'text'],
        },
        {
            name: 'keyword',
            displayName: 'Keyword',
            changeableTo: ['entity', 'text'],
        },
        {name: 'number', displayName: 'Number', changeableTo: ['text']},
        {
            name: 'text',
            displayName: 'Text',
            changeableTo: ['entity', 'keyword'],
        },
        {name: 'locked', displayName: 'Locked', changeableTo: []},
    ];

    beforeAll(() => {
        globalThis.ResizeObserver ??= class {
            observe() {}
            unobserve() {}
            disconnect() {}
        } as unknown as typeof ResizeObserver;
        Element.prototype.scrollIntoView ??= () => undefined;
    });

    beforeEach(() => {
        vi.clearAllMocks();
        api.getAttributeFieldTypes.mockResolvedValue(fieldTypes);
        api.getAttributePolicies.mockResolvedValue({total: 0, items: []});
        api.getMetadataTags.mockResolvedValue([]);
        api.putAttributeDefinition.mockImplementation(
            async (_id: string, data: Partial<AttributeDefinition>) => ({
                ...definition(AttributeType.Text),
                ...data,
            })
        );
    });

    const typeSelect = (label: string) =>
        waitFor(() => {
            const select = screen
                .getAllByRole('combobox')
                .find(c => c.textContent === label);
            expect(select).toBeTruthy();

            return select as HTMLButtonElement;
        });

    const changeType = async (from: string, to: string) => {
        fireEvent.click(await typeSelect(from));
        fireEvent.click(await screen.findByRole('option', {name: to}));
        await typeSelect(to);
    };

    const save = () =>
        fireEvent.click(screen.getByRole('button', {name: /Save/}));

    const confirmButton = () =>
        screen.getByRole('button', {name: 'Change the type'});

    it('only offers the types the values can be converted to', async () => {
        renderTab(definition(AttributeType.Text));

        await screen.findByText(
            'Only the types the existing values can be converted to are offered.'
        );
        const select = await typeSelect('Text');
        expect(select.disabled).toBe(false);
        fireEvent.click(select);

        await screen.findByRole('option', {name: 'Keyword'});
        expect(screen.getAllByRole('option').map(o => o.textContent)).toEqual([
            'Entity',
            'Keyword',
            'Text',
        ]);
    });

    it('locks a type that cannot be changed', async () => {
        renderTab(definition('locked' as AttributeType));

        await screen.findByText('This type cannot be changed');
        expect((await typeSelect('Locked')).disabled).toBe(true);
    });

    it('confirms a type change, reindexing the assets by default', async () => {
        renderTab(definition(AttributeType.Text));

        await changeType('Text', 'Keyword');
        save();

        const dialog = await screen.findByRole('dialog');
        expect(dialog.textContent).toContain(
            'The existing values are kept and read in the new type.'
        );
        const reindex = screen.getByRole('checkbox', {
            name: /Reindex the assets now/,
        });
        expect(reindex.getAttribute('aria-checked')).toBe('true');
        expect(api.putAttributeDefinition).not.toHaveBeenCalled();

        fireEvent.click(confirmButton());

        await waitFor(() =>
            expect(api.putAttributeDefinition).toHaveBeenCalledTimes(1)
        );
        expect(api.putAttributeDefinition.mock.calls[0][1]).toMatchObject({
            type: 'keyword',
            reindexAssets: true,
        });
    });

    it('sends the declined reindexation', async () => {
        renderTab(definition(AttributeType.Text));

        await changeType('Text', 'Keyword');
        save();

        fireEvent.click(
            await screen.findByRole('checkbox', {
                name: /Reindex the assets now/,
            })
        );
        await screen.findByText(
            'Search, facets and sorting on this attribute stay incomplete until the next full reindex.'
        );
        fireEvent.click(confirmButton());

        await waitFor(() =>
            expect(api.putAttributeDefinition).toHaveBeenCalledTimes(1)
        );
        expect(api.putAttributeDefinition.mock.calls[0][1]).toMatchObject({
            type: 'keyword',
            reindexAssets: false,
        });
    });

    it('describes the conversion to entities', async () => {
        renderTab(definition(AttributeType.Text));

        await changeType('Text', 'Entity');
        save();

        expect((await screen.findByRole('dialog')).textContent).toContain(
            'The existing values become entities of the chosen list, created when missing.'
        );
    });

    it('does not save a cancelled type change', async () => {
        renderTab(definition(AttributeType.Text));

        await changeType('Text', 'Keyword');
        save();

        await screen.findByRole('dialog');
        fireEvent.click(screen.getByRole('button', {name: 'Cancel'}));

        await waitFor(() => expect(screen.queryByRole('dialog')).toBe(null));
        expect(api.putAttributeDefinition).not.toHaveBeenCalled();
        await typeSelect('Keyword');
    });

    it('saves without confirmation when the type is unchanged', async () => {
        renderTab(definition(AttributeType.Text));

        await typeSelect('Text');
        save();

        await waitFor(() =>
            expect(api.putAttributeDefinition).toHaveBeenCalledTimes(1)
        );
        expect(screen.queryByRole('dialog')).toBe(null);
        expect(api.putAttributeDefinition.mock.calls[0][1]).not.toHaveProperty(
            'reindexAssets'
        );
    });
});

describe('AttributeDefinitionsTab duplication', () => {
    const copy = {
        ...definition(AttributeType.Text),
        id: 'a2',
        name: 'Description (copy)',
    } as AttributeDefinition;

    beforeEach(() => {
        vi.clearAllMocks();
        auth.roles = [];
        api.getAttributeFieldTypes.mockResolvedValue([]);
        api.getAttributePolicies.mockResolvedValue({total: 0, items: []});
        api.getMetadataTags.mockResolvedValue([]);
        api.duplicateAttributeDefinition.mockImplementation(
            async (_id: string, {copyValues}: {copyValues: boolean}) => ({
                ...copy,
                ...(copyValues ? {valuesCopyTaskId: 't1'} : {}),
            })
        );
    });

    const openDialog = async (navigate?: (segments: string[]) => void) => {
        renderTab(definition(AttributeType.Text), navigate);
        // Keyboard: jsdom has no pointer events
        fireEvent.keyDown(await screen.findByTestId('definition-menu'), {
            key: 'Enter',
        });
        fireEvent.click(await screen.findByTestId('definition-duplicate'));

        return await screen.findByRole('dialog');
    };

    const copyValuesBox = () =>
        screen.getByRole('checkbox', {name: /Copy the asset values/});

    const confirmDuplicate = () =>
        fireEvent.click(screen.getByRole('button', {name: 'Duplicate'}));

    it('does not copy the values by default', async () => {
        const navigate = vi.fn();
        const dialog = await openDialog(navigate);

        expect(dialog.textContent).toContain('Duplicate "Description"?');
        expect(copyValuesBox().getAttribute('aria-checked')).toBe('false');
        expect(api.duplicateAttributeDefinition).not.toHaveBeenCalled();

        confirmDuplicate();

        await waitFor(() => expect(navigate).toHaveBeenCalledWith(['a2']));
        expect(api.duplicateAttributeDefinition.mock.calls).toEqual([
            ['a1', {copyValues: false}],
        ]);
        expect(toast.success).toHaveBeenCalledWith('Copy created');
        expect(toast.info).not.toHaveBeenCalled();
    });

    it('copies the values on demand, without link to the task', async () => {
        await openDialog();
        fireEvent.click(copyValuesBox());
        confirmDuplicate();

        await waitFor(() =>
            expect(toast.success).toHaveBeenCalledWith('Copy created')
        );
        expect(api.duplicateAttributeDefinition.mock.calls).toEqual([
            ['a1', {copyValues: true}],
        ]);
        expect(toast.info).toHaveBeenCalledTimes(1);
        expect(toast.info).toHaveBeenCalledWith(
            'Copying the asset values in the background',
            undefined
        );
    });

    it.each(['admin', 'databox-admin'])(
        'links the task for the role %s',
        async role => {
            auth.roles = [role];
            await openDialog();
            fireEvent.click(copyValuesBox());
            confirmDuplicate();

            await waitFor(() => expect(toast.info).toHaveBeenCalledTimes(1));
            const {action} = toast.info.mock.calls[0][1];
            expect(action.label).toBe('View the task');
            action.onClick();
            expect(router.push).toHaveBeenCalledWith('/admin/tasks/t1');
        }
    );

    it('duplicates nothing when cancelled', async () => {
        const navigate = vi.fn();
        await openDialog(navigate);
        fireEvent.click(copyValuesBox());
        fireEvent.click(screen.getByRole('button', {name: 'Cancel'}));

        await waitFor(() => expect(screen.queryByRole('dialog')).toBe(null));
        expect(api.duplicateAttributeDefinition).not.toHaveBeenCalled();
        expect(navigate).not.toHaveBeenCalled();
        expect(toast.success).not.toHaveBeenCalled();
    });
});
