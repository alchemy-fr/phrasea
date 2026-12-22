'use client';

import {useCallback, useEffect, useRef} from 'react';

/** How long the key that left the full screen may take to come, in ms */
const fullscreenExitDelay = 500;

/**
 * Tells whether an Escape is meant for the screen, that it then closes: one
 * press closes a single level. It is not when:
 * - something above handled it already (a dialog, a menu…): it may be closed by
 *   the time a listener on `window` gets the key;
 * - it leaves the full screen of a player: the browser does it by itself, and
 *   depends on the browser whether the page gets the key, before or after;
 * - the key is held down since it closed something else.
 */
export function useIsScreenEscape(): (e: KeyboardEvent) => boolean {
    const leftFullscreenAt = useRef<number>(undefined);

    useEffect(() => {
        const onFullscreenChange = () => {
            leftFullscreenAt.current = document.fullscreenElement
                ? undefined
                : Date.now();
        };
        const onKeyUp = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                leftFullscreenAt.current = undefined;
            }
        };
        document.addEventListener('fullscreenchange', onFullscreenChange);
        window.addEventListener('keyup', onKeyUp);

        return () => {
            document.removeEventListener(
                'fullscreenchange',
                onFullscreenChange
            );
            window.removeEventListener('keyup', onKeyUp);
        };
    }, []);

    return useCallback(
        (e: KeyboardEvent) =>
            e.key === 'Escape' &&
            !e.defaultPrevented &&
            !e.repeat &&
            !document.fullscreenElement &&
            (leftFullscreenAt.current === undefined ||
                Date.now() - leftFullscreenAt.current > fullscreenExitDelay),
        []
    );
}
