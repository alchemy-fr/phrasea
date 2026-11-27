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

vi.mock('next/navigation', () => ({
    usePathname: () => '/workspaces/ws/manage/attributes',
}));

vi.mock('sonner', () => ({toast: {success: vi.fn(), error: vi.fn()}}));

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

function renderTab(d: AttributeDefinition) {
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
                    <RoutePathProvider
                        value={{segments: ['a1'], navigate: () => undefined}}
                    >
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
