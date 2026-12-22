import {beforeEach, describe, expect, it, vi} from 'vitest';
import type {PropsWithChildren, ReactElement} from 'react';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {ModalProvider} from '@alchemy/ui/modals/ModalProvider';
import {createI18n} from '@/i18n';
import {ThemeEditorScreen} from './ThemeEditorScreen';

const api = vi.hoisted(() => ({putClientTheme: vi.fn()}));
vi.mock('./api', () => ({
    getClientTheme: async () => null,
    putClientTheme: api.putClientTheme,
    deleteClientTheme: vi.fn(),
}));
vi.mock('@/lib/auth/RequireAuth', () => ({
    RequireAuth: ({children}: PropsWithChildren) => children,
}));
vi.mock('@/lib/auth/AuthProvider', () => ({
    AppRole: {},
    useAuth: () => ({hasRole: () => true}),
}));
vi.mock('@/lib/config/ConfigProvider', () => ({useConfig: () => ({})}));
vi.mock('./ThemeFontFields', () => ({ThemeFontFields: () => null}));

const Provider = QueryClientProvider as unknown as (
    props: PropsWithChildren<{client: QueryClient}>
) => ReactElement;

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        }
    );
    api.putClientTheme.mockReset();
    api.putClientTheme.mockImplementation(async theme => theme);
});

describe('ThemeEditorScreen', () => {
    it('tells the colors hard to read, and still saves them', async () => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <Provider client={new QueryClient()}>
                    <ModalProvider>
                        <ThemeEditorScreen />
                    </ModalProvider>
                </Provider>
            </I18nextProvider>
        );
        const field = await screen.findByRole('textbox', {
            name: 'Text on primary, hex code',
        });
        expect(screen.queryByTestId('theme-weak-pairs')).toBeNull();
        expect(field.getAttribute('aria-describedby')).toBeNull();

        fireEvent.change(
            screen.getByRole('textbox', {name: 'Primary, hex code'}),
            {target: {value: '#ffffff'}}
        );
        fireEvent.change(field, {target: {value: '#eeeeee'}});

        expect(
            document.getElementById(field.getAttribute('aria-describedby')!)
                ?.textContent
        ).toBe('Contrast 1.16:1 on "Primary", below 4.5:1');
        expect(screen.getByTestId('theme-weak-pairs').textContent).toBe(
            '2 color pairs are hard to read'
        );

        fireEvent.click(screen.getByTestId('theme-save'));
        await waitFor(() => expect(api.putClientTheme).toHaveBeenCalled());
        expect(api.putClientTheme.mock.calls[0][0].colors).toMatchObject({
            'primary': '#ffffff',
            'primary-foreground': '#eeeeee',
        });
    });
});
