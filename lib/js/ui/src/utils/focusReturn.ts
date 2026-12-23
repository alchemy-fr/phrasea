import {useCallback, useEffect, useRef, useState} from 'react';

/**
 * The element to focus again once the screen being opened closes: the active
 * one. An item of a menu is gone by then: the trigger of the menu (which names
 * it) stands for it, up to the first menu for a submenu.
 */
export function getFocusOrigin(): HTMLElement | null {
    if (typeof document === 'undefined') {
        return null;
    }
    let element = document.activeElement;
    for (
        let menu = element?.closest('[role=menu]');
        menu;
        menu = element?.closest('[role=menu]')
    ) {
        const triggerId = menu.getAttribute('aria-labelledby');
        element = triggerId ? document.getElementById(triggerId) : null;
    }

    return element instanceof HTMLElement && element !== document.body
        ? element
        : null;
}

/** Whether the element took the focus: it may be gone, disabled or hidden */
function focusAgain(element: HTMLElement | null): boolean {
    if (!element?.isConnected) {
        return false;
    }
    element.focus({preventScroll: true});

    return document.activeElement === element;
}

/**
 * Whether the focus went elsewhere while the screen opened from the element
 * was closing. A container of the element does not count: a focus trap around
 * it falls back on its own content when the focused node is removed.
 */
function focusMovedAwayFrom(origin: HTMLElement | null): boolean {
    const active = document.activeElement;

    return (
        !!active &&
        active !== document.body &&
        !(origin && active.contains(origin))
    );
}

/**
 * Reads the focused element on its first render. Must be a child of the
 * content of the dialog: the component around it also renders while the dialog
 * is closed, and an `autoFocus` field takes the focus before the effects.
 */
export function FocusOrigin({
    onOpen,
}: {
    onOpen: (origin: HTMLElement | null) => void;
}): null {
    useState(() => onOpen(getFocusOrigin()));

    return null;
}

/**
 * Gives the focus back to the element a dialog was opened from. Radix does it
 * for a dialog with a trigger only, which the imperative ones do not have.
 * `onOpen` goes to a `FocusOrigin`, `onCloseAutoFocus` to the Radix content.
 * Radix calls the latter in a timeout after the content is unmounted: what
 * the user focused in between keeps the focus.
 */
export function useFocusReturn(
    onCloseAutoFocus: ((event: Event) => void) | undefined
) {
    const origin = useRef<HTMLElement | null>(null);
    const onOpen = useCallback((element: HTMLElement | null) => {
        origin.current = element;
    }, []);

    return {
        onOpen,
        onCloseAutoFocus: (event: Event) => {
            onCloseAutoFocus?.(event);
            if (event.defaultPrevented) {
                return;
            }
            if (
                focusMovedAwayFrom(origin.current) ||
                focusAgain(origin.current)
            ) {
                event.preventDefault();
            }
        },
    };
}

/**
 * Same for a screen that is not a Radix dialog: the element focused when the
 * component first rendered gets the focus back once it is unmounted, unless
 * something else took it.
 */
export function useFocusReturnOnUnmount(): void {
    const [origin] = useState(getFocusOrigin);
    const mounted = useRef(false);

    useEffect(() => {
        mounted.current = true;

        return () => {
            mounted.current = false;
            // What replaces the screen focuses its own content first
            setTimeout(() => {
                const active = document.activeElement;
                if (!mounted.current && (!active || active === document.body)) {
                    focusAgain(origin);
                }
            });
        };
    }, [origin]);
}
