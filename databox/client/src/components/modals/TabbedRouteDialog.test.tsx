import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {UnsavedChangesGuard} from '@alchemy/ui/modals/UnsavedChangesGuard';
import {createI18n} from '@/i18n';
import {RouteHistoryProvider} from './RouteDialog';
import {DialogTab, TabbedRouteDialogShell} from './TabbedRouteDialog';
import {
    useUnsavedChangesPrompt,
    useUnsavedChangesStore,
} from '@alchemy/ui/navigation/unsavedChanges';
import {useRoutePath} from '@/lib/navigation/routePath';
import {useDocumentTitleStore} from '@/lib/navigation/documentTitle';

const nav = vi.hoisted(() => ({
    pathname: '/workspaces/1/manage/info',
    push: vi.fn(),
    prefetch: vi.fn(),
    // Stable, like Next's own
    router: {} as {push: unknown},
    renders: {info: 0, entities: 0} as Record<string, number>,
}));

vi.mock('next/navigation', () => ({
    usePathname: () => nav.pathname,
    useSearchParams: () => new URLSearchParams(),
    useRouter: () =>
        Object.assign(nav.router, {push: nav.push, prefetch: nav.prefetch}),
}));

type Props = {name: string};

function tabComponent(id: string) {
    return function Tab({name}: Props) {
        nav.renders[id] = (nav.renders[id] ?? 0) + 1;

        return (
            <span>
                {id} of {name}
            </span>
        );
    };
}

const tabs: DialogTab<Props>[] = [
    {id: 'info', title: 'Info', component: tabComponent('info')},
    {id: 'entities', title: 'Entities', component: tabComponent('entities')},
    {
        id: 'hidden',
        title: 'Hidden',
        component: tabComponent('hidden'),
        enabled: false,
    },
];

// Stable, as the manage shells provide it (`useMemo`)
const baseProps: Props = {name: 'ws'};

function DirtyTab() {
    useUnsavedChangesPrompt(true);

    return <span>dirty form</span>;
}

const dirtyTabs: DialogTab<Props>[] = [
    {id: 'info', title: 'Info', component: DirtyTab},
    {id: 'entities', title: 'Entities', component: tabComponent('entities')},
];

function PathTab() {
    const {segments, navigate} = useRoutePath();

    return (
        <button type="button" onClick={() => navigate(['l 2', 'manage'])}>
            path: {segments.join('|') || '-'}
        </button>
    );
}

const pathTabs: DialogTab<Props>[] = [
    {id: 'info', title: 'Info', component: tabComponent('info')},
    {id: 'entities', title: 'Entities', component: PathTab},
];

function Shell({tabList = tabs}: {tabList?: DialogTab<Props>[]}) {
    return (
        <RouteHistoryProvider>
            <TabbedRouteDialogShell
                title="Manage workspace"
                tabs={tabList}
                baseProps={baseProps}
                buildTabHref={tab => `/workspaces/1/manage/${tab}`}
            />
        </RouteHistoryProvider>
    );
}

function selectTab(name: string) {
    // Radix tabs activate on mouse down, not on click
    act(() =>
        fireEvent.mouseDown(screen.getByRole('tab', {name}), {button: 0})
    );
}

beforeEach(() => {
    nav.pathname = '/workspaces/1/manage/info';
    nav.push.mockClear();
    nav.renders = {};
    vi.restoreAllMocks();
    useUnsavedChangesStore.setState({dirty: {}, pending: null});
});

describe('TabbedRouteDialogShell', () => {
    it('names the screen after its tab, while it is shown', () => {
        const title = () =>
            useDocumentTitleStore.getState().screens.map(s => s.label);
        const {rerender} = render(<Shell />);
        expect(title()).toEqual(['Info – Manage workspace']);

        nav.pathname = '/workspaces/1/manage/entities';
        rerender(<Shell />);
        expect(title()).toEqual(['Entities – Manage workspace']);

        nav.pathname = '/assets';
        rerender(<Shell />);
        expect(title()).toEqual([]);
    });

    it('does not re-render the tabs already visited when switching', () => {
        const {rerender} = render(<Shell />);
        const go = (tab: string) => {
            nav.pathname = `/workspaces/1/manage/${tab}`;
            act(() => rerender(<Shell />));
        };

        go('entities');
        go('info');
        go('entities');

        // Each tab rendered once, when first shown
        expect(nav.renders).toEqual({info: 1, entities: 1});
    });

    it('switches tabs with a history entry, without navigating', () => {
        const pushState = vi
            .spyOn(window.history, 'pushState')
            .mockImplementation(() => {});
        act(() => {
            render(<Shell />);
        });

        selectTab('Entities');

        expect(pushState).toHaveBeenCalledOnce();
        // `null`: Next ignores (does not sync) states carrying its own markers
        expect(pushState.mock.calls[0][0]).toBeNull();
        expect(pushState.mock.calls[0][2]).toBe(
            '/workspaces/1/manage/entities'
        );
        expect(nav.push).not.toHaveBeenCalled();
    });

    it('shows the tab of the URL and keeps visited tabs mounted', () => {
        const {rerender} = render(<Shell />);
        expect(screen.getByTestId('dialog-tab-info').hidden).toBe(false);
        expect(screen.queryByTestId('dialog-tab-entities')).toBeNull();

        // Next syncs usePathname with the pushed URL
        nav.pathname = '/workspaces/1/manage/entities';
        act(() => rerender(<Shell />));
        expect(screen.getByTestId('dialog-tab-entities').hidden).toBe(false);
        expect(screen.getByTestId('dialog-tab-info').hidden).toBe(true);

        // Back to info: shown again, not remounted
        const infoNode = screen.getByTestId('dialog-tab-info').firstChild;
        nav.pathname = '/workspaces/1/manage/info';
        act(() => rerender(<Shell />));
        expect(screen.getByTestId('dialog-tab-info').hidden).toBe(false);
        expect(screen.getByTestId('dialog-tab-info').firstChild).toBe(infoNode);
    });

    it('leaves out disabled tabs, even when the URL points at one', () => {
        nav.pathname = '/workspaces/1/manage/hidden';
        render(<Shell />);

        expect(screen.queryByRole('tab', {name: 'Hidden'})).toBeNull();
        expect(screen.getByTestId('dialog-tab-info').hidden).toBe(false);
    });

    it('does not select a tab on focus, but on Enter', () => {
        const pushState = vi
            .spyOn(window.history, 'pushState')
            .mockImplementation(() => {});
        render(<Shell />);
        const tab = screen.getByRole('tab', {name: 'Entities'});

        act(() => tab.focus());
        expect(pushState).not.toHaveBeenCalled();

        act(() => {
            fireEvent.keyDown(tab, {key: 'Enter'});
        });
        expect(pushState).toHaveBeenCalledOnce();
        expect(pushState.mock.calls[0][2]).toBe(
            '/workspaces/1/manage/entities'
        );
    });

    // Before any test discards changes: a discard lets every navigation
    // through for a second
    it('keeps editing: the prompt closes and does not come back', async () => {
        const pushState = vi
            .spyOn(window.history, 'pushState')
            .mockImplementation(() => {});
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <Shell tabList={dirtyTabs} />
                <UnsavedChangesGuard />
            </I18nextProvider>
        );

        selectTab('Entities');
        expect(screen.getByTestId('unsaved-changes-dialog')).toBeTruthy();

        act(() => {
            fireEvent.click(screen.getByRole('button', {name: 'Keep editing'}));
        });
        // The prompt gives the focus back to the tab once unmounted, in a
        // timeout
        await act(async () => {
            await new Promise(resolve => setTimeout(resolve, 50));
        });

        expect(screen.queryByTestId('unsaved-changes-dialog')).toBeNull();
        expect(useUnsavedChangesStore.getState().pending).toBeNull();
        expect(document.activeElement).toBe(
            screen.getByRole('tab', {name: 'Entities'})
        );
        expect(
            screen
                .getByRole('tab', {name: 'Info'})
                .getAttribute('aria-selected')
        ).toBe('true');
        expect(pushState).not.toHaveBeenCalled();
    });

    it('asks before leaving a tab holding unsaved changes', async () => {
        const pushState = vi
            .spyOn(window.history, 'pushState')
            .mockImplementation(() => {});
        const {rerender} = render(<Shell tabList={dirtyTabs} />);

        selectTab('Entities');
        const {pending} = useUnsavedChangesStore.getState();
        expect(pending).not.toBeNull();

        // Kept editing: stays on the tab
        await act(async () => pending!.resolve(false));
        expect(pushState).not.toHaveBeenCalled();

        selectTab('Entities');
        await act(async () =>
            useUnsavedChangesStore.getState().pending!.resolve(true)
        );
        expect(pushState).toHaveBeenCalledOnce();
        expect(pushState.mock.calls[0][2]).toBe(
            '/workspaces/1/manage/entities'
        );

        // Discarded: the tab is dropped, and its changes with it
        nav.pathname = '/workspaces/1/manage/entities';
        act(() => rerender(<Shell tabList={dirtyTabs} />));
        expect(screen.queryByTestId('dialog-tab-info')).toBeNull();
        expect(useUnsavedChangesStore.getState().dirty).toEqual({});
    });

    it('gives each tab the URL below it, and restores it', () => {
        const pushState = vi
            .spyOn(window.history, 'pushState')
            .mockImplementation(() => {});
        nav.pathname = '/workspaces/1/manage/entities/l1';
        const {rerender} = render(<Shell tabList={pathTabs} />);
        expect(screen.getByText('path: l1')).toBeTruthy();

        // The tab changes its own path (encoded)
        act(() => fireEvent.click(screen.getByText('path: l1')));
        expect(pushState.mock.calls[0][2]).toBe(
            '/workspaces/1/manage/entities/l%202/manage'
        );
        nav.pathname = '/workspaces/1/manage/entities/l%202/manage';
        act(() => rerender(<Shell tabList={pathTabs} />));
        expect(screen.getByText('path: l 2|manage')).toBeTruthy();

        // Another tab: the hidden one keeps its path…
        nav.pathname = '/workspaces/1/manage/info';
        act(() => rerender(<Shell tabList={pathTabs} />));
        expect(screen.getByText('path: l 2|manage')).toBeTruthy();

        // …and gets it back in the URL when selected again
        selectTab('Entities');
        expect(pushState.mock.calls[1][2]).toBe(
            '/workspaces/1/manage/entities/l%202/manage'
        );
    });
});
