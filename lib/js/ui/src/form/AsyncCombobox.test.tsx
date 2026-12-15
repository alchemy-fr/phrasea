import {afterEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import type {ComponentProps} from 'react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '../test/i18n';
import {AsyncCombobox, type ComboOption} from './AsyncCombobox';

// cmdk needs them, jsdom has none
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;
Element.prototype.scrollIntoView ??= () => {};

// The sentinel of the infinite scroll: `reachEnd()` makes it visible
let observers: IntersectionObserverCallback[] = [];
globalThis.IntersectionObserver = class {
    constructor(cb: IntersectionObserverCallback) {
        observers.push(cb);
    }
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof IntersectionObserver;

function reachEnd() {
    act(() =>
        observers.forEach(cb =>
            cb(
                [{isIntersecting: true} as IntersectionObserverEntry],
                {} as IntersectionObserver
            )
        )
    );
}

afterEach(() => {
    observers = [];
});

const sizes: ComboOption = {value: 'sizes', label: 'Sizes'};

type Props = Partial<ComponentProps<typeof AsyncCombobox>>;

function renderCombobox(
    props: Props = {},
    queryClient = new QueryClient({
        defaultOptions: {queries: {retry: false}},
    })
) {
    const onChange = vi.fn();
    const result = render(
        <QueryClientProvider client={queryClient}>
            <I18nextProvider i18n={createI18n('en')}>
                <AsyncCombobox
                    queryKey={['test']}
                    loadOptions={async () => [sizes]}
                    value={undefined}
                    onChange={onChange}
                    createLabel={q => (q ? `Create "${q}"` : 'Create new')}
                    {...(props as object)}
                />
            </I18nextProvider>
        </QueryClientProvider>
    );

    return {onChange, unmount: result.unmount};
}

async function openList() {
    fireEvent.click(screen.getByRole('combobox'));
    await screen.findByText('Sizes');
}

describe('AsyncCombobox', () => {
    it('offers the creation only from a typed term by default', async () => {
        renderCombobox({onCreate: vi.fn()});
        await openList();

        expect(screen.queryByText('Create new')).toBeNull();

        fireEvent.change(screen.getByPlaceholderText('Search…'), {
            target: {value: 'x'},
        });
        expect(await screen.findByText('Create "x"')).toBeTruthy();
    });

    it('creates with an empty search when createWithoutQuery is set', async () => {
        const created: ComboOption = {value: 'faces', label: 'Faces'};
        const onCreate = vi.fn(async () => created);
        const {onChange} = renderCombobox({onCreate, createWithoutQuery: true});
        await openList();

        fireEvent.click(screen.getByText('Create new'));

        expect(onCreate).toHaveBeenCalledWith('');
        await waitFor(() =>
            expect(onChange).toHaveBeenCalledWith('faces', created)
        );
    });

    it('creates once, with the entries disabled while creating', async () => {
        const created: ComboOption = {value: 'x', label: 'x'};
        let resolve!: (opt: ComboOption) => void;
        const onCreate = vi.fn(
            () => new Promise<ComboOption>(r => (resolve = r))
        );
        const {onChange} = renderCombobox({onCreate});
        await openList();
        fireEvent.change(screen.getByPlaceholderText('Search…'), {
            target: {value: 'x'},
        });

        const entry = (await screen.findByText('Create "x"')).closest(
            '[cmdk-item]'
        )!;
        fireEvent.click(entry);
        fireEvent.click(entry);

        expect(onCreate).toHaveBeenCalledTimes(1);
        expect(entry.getAttribute('aria-disabled')).toBe('true');
        expect(
            screen
                .getByText('Sizes')
                .closest('[cmdk-item]')!
                .getAttribute('aria-disabled')
        ).toBe('true');

        await act(async () => resolve(created));

        expect(onChange).toHaveBeenCalledTimes(1);
        expect(onChange).toHaveBeenCalledWith('x', created);
    });

    it('lets the creation be retried with the same term after a failure', async () => {
        // The failure still propagates out of the combobox, unhandled
        const unhandled = vi.fn();
        const listeners = process.listeners('unhandledRejection');
        process.removeAllListeners('unhandledRejection');
        process.on('unhandledRejection', unhandled);
        try {
            const onCreate = vi.fn(async () => {
                throw new Error('Nope');
            });
            renderCombobox({onCreate});
            await openList();
            fireEvent.change(screen.getByPlaceholderText('Search…'), {
                target: {value: 'x'},
            });

            fireEvent.click(await screen.findByText('Create "x"'));
            await waitFor(() => expect(unhandled).toHaveBeenCalledTimes(1));

            const entry = screen
                .getByText('Create "x"')
                .closest('[cmdk-item]')!;
            expect(entry.getAttribute('aria-disabled')).toBe('false');
            expect(
                (screen.getByPlaceholderText('Search…') as HTMLInputElement)
                    .value
            ).toBe('x');

            fireEvent.click(entry);
            await waitFor(() => expect(unhandled).toHaveBeenCalledTimes(2));
            expect(onCreate).toHaveBeenCalledTimes(2);
        } finally {
            process.removeAllListeners('unhandledRejection');
            listeners.forEach(l => process.on('unhandledRejection', l));
        }
    });

    it('shows renderOption in the open list and render as the selected value', async () => {
        const option: ComboOption = {
            value: 'sizes',
            label: 'Sizes',
            render: <span data-testid="selected-render">Sizes</span>,
            renderOption: <span data-testid="list-render">Sizes in list</span>,
        };
        renderCombobox({
            value: 'sizes',
            loadOptions: async () => [option],
            resolveValue: async () => option,
        });

        expect(await screen.findByTestId('selected-render')).toBeTruthy();
        expect(screen.queryByTestId('list-render')).toBeNull();

        const trigger = screen.getByRole('combobox');
        fireEvent.click(trigger);

        const listed = await screen.findByTestId('list-render');
        expect(listed.closest('[cmdk-item]')).toBeTruthy();
        expect(trigger.querySelector('[data-testid=list-render]')).toBeNull();
        expect(
            trigger.querySelector('[data-testid=selected-render]')
        ).toBeTruthy();
    });
});

describe('AsyncCombobox with pages', () => {
    const option = (v: string): ComboOption => ({
        value: v,
        label: `Option ${v}`,
    });

    it('loads the next page when scrolling to the end', async () => {
        const loadPage = vi.fn(
            async (_q: string, _s: AbortSignal, cursor?: string) =>
                cursor
                    ? {options: [option('3')]}
                    : {options: [option('1'), option('2')], next: 'p2'}
        );
        renderCombobox({loadPage, loadOptions: undefined});
        fireEvent.click(screen.getByRole('combobox'));
        await screen.findByText('Option 2');
        expect(screen.queryByText('Option 3')).toBeNull();

        reachEnd();

        expect(await screen.findByText('Option 3')).toBeTruthy();
        expect(loadPage.mock.calls.map(c => c[2])).toEqual([undefined, 'p2']);
    });

    it('goes on to the next page when one shows nothing', async () => {
        const loadPage = vi.fn(
            async (_q: string, _s: AbortSignal, cursor?: string) =>
                cursor ? {options: [option('9')]} : {options: [], next: 'p2'}
        );
        renderCombobox({loadPage, loadOptions: undefined});
        fireEvent.click(screen.getByRole('combobox'));

        expect(await screen.findByText('Option 9')).toBeTruthy();
        expect(loadPage).toHaveBeenCalledTimes(2);
    });

    it('resolves the labels of the selected values in one call', async () => {
        const resolveValues = vi.fn(async (values: string[]) =>
            values.map(option)
        );
        renderCombobox({
            multiple: true,
            value: ['a', 'b', 'c'],
            loadPage: async () => ({options: []}),
            loadOptions: undefined,
            resolveValues,
        } as Props);

        expect(await screen.findByText('Option c')).toBeTruthy();
        expect(screen.getByText('Option a')).toBeTruthy();
        expect(resolveValues).toHaveBeenCalledTimes(1);
        expect(resolveValues).toHaveBeenCalledWith(['a', 'b', 'c']);
    });

    it('shows the label of the selected value when remounted with a cached resolution', async () => {
        const resolveValue = vi.fn(async (v: string) => option(v));
        const queryClient = new QueryClient({
            defaultOptions: {queries: {retry: false, staleTime: Infinity}},
        });
        const props = {
            value: 'a',
            loadPage: async () => ({options: []}),
            loadOptions: undefined,
            resolveValue,
        } as Props;

        const {unmount} = renderCombobox(props, queryClient);
        expect(await screen.findByText('Option a')).toBeTruthy();
        unmount();

        renderCombobox(props, queryClient);
        expect(await screen.findByText('Option a')).toBeTruthy();
        expect(resolveValue).toHaveBeenCalledTimes(1);
    });
});
