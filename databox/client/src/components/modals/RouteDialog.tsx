'use client';

import {
    createContext,
    PropsWithChildren,
    ReactNode,
    RefObject,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import {usePathname, useRouter, useSearchParams} from 'next/navigation';
import {PrefetchKind} from 'next/dist/client/components/router-reducer/router-reducer-types';
import {Dialog, DialogContent, DialogSize} from '@alchemy/ui/ui/dialog';
import {modalExitDuration} from '@alchemy/ui/modals/ModalProvider';
import {pathOf, RouteOrigins} from './routeOrigins';
import {isStackedRoute, routes} from '@/lib/routes';
import {
    askDiscardChanges,
    hasUnsavedChanges,
    UnsavedChangesScope,
    useUnsavedChangesChildScope,
} from '@alchemy/ui/navigation/unsavedChanges';

type RouteHistory = {
    /** URL of the screen the app is on, updated after every navigation */
    lastUrl: RefObject<string | undefined>;
    origins: RouteOrigins;
};

const RouteHistoryContext = createContext<RouteHistory | null>(null);

/**
 * Where the dialog currently open sends the user when it closes. Held by the
 * dialog itself, which outlives the screens it contains: a tab page remounts
 * on every tab change.
 */
const ReturnUrl = createContext<string | null>(null);

/** URL of the screen the enclosing `RouteDialog` was opened from */
export function useRouteDialogOrigin(): string {
    return useContext(ReturnUrl) ?? routes.assets();
}

/** Closes the enclosing `RouteDialog`, see `useCloseRouteDialog` */
const CloseDialog = createContext<((url?: string) => void) | null>(null);

/**
 * Closes the enclosing `RouteDialog` (with its exit animation) for `url`, or
 * for where it closes to by default. The screen at `url` takes over the
 * dialog's origin: closing it leads where the dialog would have.
 */
export function useCloseRouteDialog(): (url?: string) => void {
    const close = useContext(CloseDialog);
    if (!close) {
        throw new Error('useCloseRouteDialog must be used in a RouteDialog');
    }

    return close;
}

/**
 * Tracks the navigation so that a screen bound to a route knows where to send
 * the user when it closes.
 *
 * Must wrap both the page and the `@modal` slot: `lastUrl` is written in an
 * effect, so a screen mounting reads — during its own render, before that
 * effect runs — the URL displayed before it.
 */
export function RouteHistoryProvider({children}: PropsWithChildren) {
    const pathname = usePathname();
    const params = useSearchParams();
    const lastUrl = useRef<string | undefined>(undefined);
    const [origins] = useState(() => new RouteOrigins());
    const history = useMemo(() => ({lastUrl, origins}), [origins]);
    const query = params.toString();

    useEffect(() => {
        lastUrl.current = query ? `${pathname}?${query}` : pathname;
    }, [pathname, query]);

    return (
        <RouteHistoryContext.Provider value={history}>
            {children}
        </RouteHistoryContext.Provider>
    );
}

/**
 * Origin of the route screen identified by `screen` (null: not a screen, do
 * nothing) displayed at `pathname`, resolved once when it mounts.
 */
function useScreenOrigin(
    screen: string | null,
    pathname: string | null
): string {
    const history = useContext(RouteHistoryContext);
    const [origin] = useState(() =>
        screen !== null && history
            ? history.origins.resolve(
                  screen,
                  history.lastUrl.current,
                  pathname ?? screen
              )
            : routes.assets()
    );

    useEffect(() => {
        if (screen !== null && pathname !== null) {
            history?.origins.register(pathname, screen);
        }
    }, [history, pathname, screen]);

    return origin;
}

/**
 * Leaves the route a screen is bound to, for the screen it was opened from —
 * as a push, not a back: it stays in the history, so the browser back button
 * reopens it and the forward entries are left alone.
 *
 * `screen` is the URL prefix shared by every URL of that screen (like
 * `RouteDialog`'s `routeKey`). A viewer that navigates between its own URLs —
 * the asset viewer switching asset or rendition — must pass it: every URL it
 * moves to under that prefix is then tied to it, so that a screen opened from
 * any of them and closed back reopens it with its own origin, instead of
 * taking that screen for its origin. `screen` itself is never tied to it.
 */
export function useCloseRoute(screen?: string): () => void {
    const router = useRouter();
    const openedFrom = useOpenedFrom(screen);
    // Inside a dialog: only its own forms are lost
    const scope = useContext(UnsavedChangesScope);

    // The payload the client router kept for the screen underneath is not
    // reliably there any more once that screen came from a client navigation
    // (a search): closing would wait for a server round trip, behind the
    // navigation progress bar. A full prefetch has it ready.
    useEffect(() => {
        router.prefetch(openedFrom, {kind: PrefetchKind.FULL});
    }, [router, openedFrom]);

    return useCallback(
        () =>
            whenLeaving(scope, () => {
                // The screen underneath is still mounted: keep it where it was
                router.push(openedFrom, {scroll: false});
            }),
        [router, openedFrom, scope]
    );
}

/**
 * The enclosing dialog's origin, or — for route screens that are not wrapped
 * in a `RouteDialog` (viewers) — the origin of the screen this component
 * mounted on: `screen`, defaulting to the URL it mounted on.
 */
function useOpenedFrom(screen?: string): string {
    const fromDialog = useContext(ReturnUrl);
    // Not `window.location`: on a client-side navigation, the screen renders
    // before the router writes its URL to the history — it would read the URL
    // of the screen it was opened from, and take it for its own. Only the URL
    // the screen mounted on is kept.
    const pathname = usePathname();
    const [mountPath] = useState(() => (fromDialog === null ? pathname : null));
    const key = mountPath === null ? null : (screen ?? mountPath);
    // The URLs the screen moves to on its own (shallow) belong to it as well,
    // but never `screen` itself: for the asset viewer, that is the search it
    // was opened from
    const ownPath =
        key !== null &&
        (pathname === mountPath || pathname.startsWith(`${key}/`))
            ? pathname
            : mountPath;
    const own = useScreenOrigin(key, ownPath);

    return fromDialog ?? own;
}

/**
 * Dialog bound to a route: closing it leaves the route, once the exit
 * animation had a chance to play — right away when it leads to another screen
 * of the `@modal` slot, which then replaces it.
 */
export function RouteDialog({
    children,
    routeKey,
    size = 'lg',
    className,
    hideClose,
    closeOnEscape = true,
    onClose,
    closeTo,
}: {
    children: ReactNode;
    /**
     * URL prefix shared by all the URLs of this dialog (e.g. without the tab).
     * Defaults to the URL it opened on.
     */
    routeKey?: string;
    size?: DialogSize;
    className?: string;
    hideClose?: boolean;
    closeOnEscape?: boolean;
    onClose?: () => void;
    /**
     * Where closing leads, given the screen the dialog was opened from
     * (default: that screen).
     */
    closeTo?: (origin: string) => string;
}) {
    const router = useRouter();
    const pathname = usePathname();
    const history = useContext(RouteHistoryContext);
    const [screen] = useState(() => routeKey ?? pathname);
    // Rendered in the `children` slot (direct load), the dialog is not
    // replaced when another screen of the `@modal` slot opens: it must only
    // show on its own URLs
    const onScreen = pathname === screen || pathname.startsWith(`${screen}/`);
    const returnUrl = useScreenOrigin(screen, pathname);
    // In place of another screen of the `@modal` slot (e.g. the asset viewer
    // a run is opened from), already gone: an enter animation would uncover
    // the page underneath
    const [replacesScreen] = useState(() => {
        const previous = history?.lastUrl.current;

        return !!previous && isStackedRoute(pathOf(previous));
    });
    const [open, setOpen] = useState(true);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    const scope = useUnsavedChangesChildScope();

    // Leaving through the browser back button unmounts us mid-animation:
    // the pending navigation would then fire a second one.
    useEffect(() => () => clearTimeout(timer.current), []);

    const close = useCallback(
        (target?: string) =>
            whenLeaving(scope, () => {
                const url = target ?? closeTo?.(returnUrl) ?? returnUrl;
                if (pathOf(url) !== pathOf(returnUrl)) {
                    history?.origins.handOver(
                        pathOf(url),
                        window.location.pathname,
                        returnUrl
                    );
                }
                onClose?.();
                if (isStackedRoute(pathOf(url))) {
                    // Another screen of the `@modal` slot takes our place: an
                    // exit animation would uncover the page underneath before
                    // it shows up
                    router.push(url, {scroll: false});

                    return;
                }
                setOpen(false);
                timer.current = setTimeout(
                    () => router.push(url, {scroll: false}),
                    modalExitDuration
                );
            }),
        [router, returnUrl, onClose, closeTo, history, scope]
    );

    return (
        <Dialog open={open && onScreen} onOpenChange={o => !o && close()}>
            <DialogContent
                data-testid="route-dialog"
                size={size}
                className={className}
                hideClose={hideClose}
                animateIn={!replacesScreen}
                onEscapeKeyDown={e => {
                    if (!closeOnEscape) {
                        e.preventDefault();
                    }
                }}
            >
                <ReturnUrl.Provider value={returnUrl}>
                    <CloseDialog.Provider value={close}>
                        <UnsavedChangesScope.Provider value={scope}>
                            {children}
                        </UnsavedChangesScope.Provider>
                    </CloseDialog.Provider>
                </ReturnUrl.Provider>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Runs `leave` once the forms of `scope` may be dropped: right away when none
 * is dirty (synchronously), after the user confirmed otherwise.
 */
function whenLeaving(scope: string, leave: () => void): void {
    if (!hasUnsavedChanges(scope)) {
        leave();

        return;
    }
    void askDiscardChanges().then(discard => discard && leave());
}
