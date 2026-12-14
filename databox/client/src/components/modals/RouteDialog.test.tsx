import React from 'react';
import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, render, screen} from '@testing-library/react';
import {RouteDialog, RouteHistoryProvider, useCloseRoute} from './RouteDialog';
import {modalExitDuration} from '@alchemy/ui/modals/ModalProvider';
import {
    useUnsavedChangesPrompt,
    useUnsavedChangesStore,
} from '@alchemy/ui/navigation/unsavedChanges';

const nav = vi.hoisted(() => ({
    pathname: '/assets',
    search: '',
    push: vi.fn(),
    prefetch: vi.fn(),
}));

vi.mock('next/navigation', () => ({
    usePathname: () => nav.pathname,
    useSearchParams: () => new URLSearchParams(nav.search),
    useRouter: () => ({push: nav.push, prefetch: nav.prefetch}),
}));

function Closer({
    onReady,
    dirty = false,
    screen,
}: {
    onReady: (close: () => void) => void;
    dirty?: boolean;
    screen?: string;
}) {
    onReady(useCloseRoute(screen));
    useUnsavedChangesPrompt(dirty);

    return null;
}

/** Renders the screen at `nav`, with the dialog mounted or not. */
function harness(
    dialog: boolean,
    onReady: (close: () => void) => void,
    dirty?: boolean,
    screen?: string
) {
    return (
        <RouteHistoryProvider>
            {dialog ? (
                <Closer onReady={onReady} dirty={dirty} screen={screen} />
            ) : null}
        </RouteHistoryProvider>
    );
}

function navigate(
    rerender: (ui: React.ReactElement) => void,
    url: string,
    dialog: boolean,
    onReady: (close: () => void) => void,
    screen?: string
) {
    const [pathname, search = ''] = url.split('?');
    nav.pathname = pathname;
    nav.search = search;
    act(() => rerender(harness(dialog, onReady, undefined, screen)));
}

beforeEach(() => {
    nav.pathname = '/assets';
    nav.search = '';
    nav.push.mockClear();
});

describe('useCloseRoute', () => {
    it('pushes the screen the dialog was opened from', () => {
        let close!: () => void;
        const onReady = (c: () => void) => (close = c);
        nav.search = 'query=cats';
        const {rerender} = render(harness(false, onReady));

        navigate(rerender, '/assets/1/manage/info', true, onReady);
        act(() => close());

        expect(nav.push).toHaveBeenCalledWith('/assets?query=cats', {
            scroll: false,
        });
    });

    it('keeps that destination when the dialog mirrors its tab in the URL', () => {
        let close!: () => void;
        const onReady = (c: () => void) => (close = c);
        const {rerender} = render(harness(false, onReady));

        navigate(rerender, '/assets/1/manage/info', true, onReady);
        // Switching tab rewrites the URL under the open dialog
        navigate(rerender, '/assets/1/manage/edit', true, onReady);
        act(() => close());

        expect(nav.push).toHaveBeenCalledWith('/assets', {scroll: false});
    });

    it('asks before dropping unsaved changes', async () => {
        let close!: () => void;
        nav.pathname = '/assets/1/manage/info';
        render(harness(true, c => (close = c), true));

        act(() => close());
        const first = useUnsavedChangesStore.getState().pending;
        expect(first).not.toBeNull();
        await act(async () => first!.resolve(false));
        expect(nav.push).not.toHaveBeenCalled();

        act(() => close());
        await act(async () =>
            useUnsavedChangesStore.getState().pending!.resolve(true)
        );
        expect(nav.push).toHaveBeenCalledWith('/assets', {scroll: false});
    });

    it.each<[string, string | undefined]>([
        ['its own URL', undefined],
        ['the viewer key', '/assets'],
    ])(
        'goes back to the last search a viewer was opened from (%s)',
        (_, key) => {
            let close!: () => void;
            const onReady = (c: () => void) => (close = c);
            // The router writes the URL to the history once the new screen is
            // rendered: the viewer mounts while the browser still shows the search
            const searchAt = (search: string) => {
                window.history.replaceState(null, '', `/assets?${search}`);
                navigate(rerender, `/assets?${search}`, false, onReady, key);
            };
            const {rerender} = render(harness(false, onReady));
            try {
                searchAt('q=cats');
                navigate(rerender, '/assets/1/_', true, onReady, key);
                act(() => close());
                expect(nav.push).toHaveBeenLastCalledWith('/assets?q=cats', {
                    scroll: false,
                });

                searchAt('q=dogs');
                navigate(rerender, '/assets/2/_', true, onReady, key);
                act(() => close());
                expect(nav.push).toHaveBeenLastCalledWith('/assets?q=dogs', {
                    scroll: false,
                });
            } finally {
                window.history.replaceState(null, '', '/');
            }
        }
    );

    it('never ties the search to a viewer still mounted over it', () => {
        let close!: () => void;
        const onReady = (c: () => void) => (close = c);
        const {rerender} = render(harness(false, onReady));

        navigate(rerender, '/assets?q=cats', false, onReady, '/assets');
        navigate(rerender, '/assets/1/_', true, onReady, '/assets');
        // The viewer is still there when the search shows up
        navigate(rerender, '/assets?q=dogs', true, onReady, '/assets');
        navigate(rerender, '/assets?q=dogs', false, onReady, '/assets');
        navigate(rerender, '/assets/2/_', true, onReady, '/assets');
        act(() => close());

        expect(nav.push).toHaveBeenLastCalledWith('/assets?q=dogs', {
            scroll: false,
        });
    });

    it('falls back to the assets screen when opened from a direct link', () => {
        let close!: () => void;
        nav.pathname = '/assets/1/manage/info';
        render(harness(true, c => (close = c)));
        act(() => close());

        expect(nav.push).toHaveBeenCalledWith('/assets', {scroll: false});
    });
});

/** The app at `nav.pathname`: the search screen, or one of two dialogs. */
function App() {
    const path = nav.pathname;
    const dialog = path.startsWith('/assets/a/manage')
        ? '/assets/a/manage'
        : path.startsWith('/files/f/manage')
          ? '/files/f/manage'
          : null;

    return (
        <RouteHistoryProvider>
            {dialog ? (
                // A different route remounts the dialog, as Next does
                <RouteDialog key={dialog} routeKey={dialog}>
                    {dialog}
                </RouteDialog>
            ) : null}
        </RouteHistoryProvider>
    );
}

describe('RouteDialog', () => {
    it('does not bounce between a dialog and the one opened from it', () => {
        vi.useFakeTimers();
        try {
            const {rerender} = render(<App />);
            const go = (url: string) => {
                const [pathname, search = ''] = url.split('?');
                nav.pathname = pathname;
                nav.search = search;
                act(() => rerender(<App />));
            };
            const closeAndFollow = () => {
                nav.push.mockClear();
                act(() => screen.getByRole('button', {name: 'Close'}).click());
                act(() => vi.advanceTimersByTime(modalExitDuration));
                expect(nav.push).toHaveBeenCalledOnce();
                const target = nav.push.mock.calls[0][0] as string;
                go(target);

                return target;
            };

            go('/assets?query=cats');
            go('/assets/a/manage/open');
            go('/files/f/manage/info');

            expect(closeAndFollow()).toBe('/assets/a/manage/open');
            expect(closeAndFollow()).toBe('/assets?query=cats');
        } finally {
            vi.useRealTimers();
        }
    });

    it('leaves right away for another dialog, after the exit animation for the page', () => {
        vi.useFakeTimers();
        try {
            const {rerender} = render(<App />);
            const go = (url: string) => {
                const [pathname, search = ''] = url.split('?');
                nav.pathname = pathname;
                nav.search = search;
                act(() => rerender(<App />));
            };
            const close = () => {
                nav.push.mockClear();
                act(() => screen.getByRole('button', {name: 'Close'}).click());
            };

            go('/assets?query=cats');
            go('/assets/a/manage/open');
            go('/files/f/manage/info');

            // Nothing uncovers the page underneath before the dialog shows up
            close();
            expect(nav.push).toHaveBeenCalledExactlyOnceWith(
                '/assets/a/manage/open',
                {scroll: false}
            );
            go('/assets/a/manage/open');

            close();
            expect(nav.push).not.toHaveBeenCalled();
            act(() => vi.advanceTimersByTime(modalExitDuration));
            expect(nav.push).toHaveBeenCalledExactlyOnceWith(
                '/assets?query=cats',
                {scroll: false}
            );
        } finally {
            vi.useRealTimers();
        }
    });

    it('only shows on its own URLs when it stays mounted in the page', () => {
        vi.useFakeTimers();
        try {
            // Loaded directly, the dialog is the page: a screen of the
            // `@modal` slot opens over it without unmounting it
            const page = () => (
                <RouteHistoryProvider>
                    <RouteDialog routeKey="/workflows">run</RouteDialog>
                </RouteHistoryProvider>
            );
            nav.pathname = '/workflows/w1';
            const {rerender} = render(page());
            const go = (url: string) => {
                nav.pathname = url;
                act(() => rerender(page()));
                act(() => vi.advanceTimersByTime(modalExitDuration));
            };
            expect(screen.getByRole('dialog')).toBeTruthy();

            go('/assets/a/_');
            expect(screen.queryByRole('dialog')).toBeNull();

            go('/workflows/w1/jobs/j');
            expect(screen.getByRole('dialog')).toBeTruthy();
            expect(nav.push).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });
});

/**
 * The app at `nav.pathname`: the search screen, the asset viewer — which keeps
 * its instance while it moves between its own URLs — or the file dialog.
 */
function ViewerApp({onReady}: {onReady: (close: () => void) => void}) {
    const path = nav.pathname;

    return (
        <RouteHistoryProvider>
            {path.startsWith('/files/f/manage') ? (
                <RouteDialog routeKey="/files/f/manage">file</RouteDialog>
            ) : path.startsWith('/assets/') ? (
                <Closer onReady={onReady} screen="/assets" />
            ) : null}
        </RouteHistoryProvider>
    );
}

describe('asset viewer', () => {
    it.each<[string, string[]]>([
        ['as opened', []],
        ['after moving to another asset', ['/assets/2/_']],
        ['after changing rendition', ['/assets/1/r1']],
    ])(
        'closes to the search after the dialog of a file opened from it (%s)',
        (_, moves) => {
            vi.useFakeTimers();
            try {
                let close!: () => void;
                const onReady = (c: () => void) => (close = c);
                const {rerender} = render(<ViewerApp onReady={onReady} />);
                const go = (url: string) => {
                    const [pathname, search = ''] = url.split('?');
                    nav.pathname = pathname;
                    nav.search = search;
                    act(() => rerender(<ViewerApp onReady={onReady} />));
                };

                go('/assets?q=cats');
                go('/assets/1/_');
                // Shallow: the same viewer shows another URL
                moves.forEach(go);
                const viewerUrl = moves.at(-1) ?? '/assets/1/_';
                go('/files/f/manage/info');

                act(() => screen.getByRole('button', {name: 'Close'}).click());
                act(() => vi.advanceTimersByTime(modalExitDuration));
                expect(nav.push).toHaveBeenLastCalledWith(viewerUrl, {
                    scroll: false,
                });
                go(viewerUrl);

                act(() => close());
                expect(nav.push).toHaveBeenLastCalledWith('/assets?q=cats', {
                    scroll: false,
                });
            } finally {
                vi.useRealTimers();
            }
        }
    );
});
