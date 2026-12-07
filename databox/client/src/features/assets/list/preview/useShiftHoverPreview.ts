import {MouseEvent, useCallback, useEffect, useRef, useState} from 'react';
import type {Asset} from '@/types/api';
import {usePreview} from './PreviewProvider';

/**
 * Handlers opening the hover preview while the pointer is over an element
 * with Shift held down: hovering alone opens nothing. Pressing Shift over the
 * element opens it, releasing Shift, leaving the element or the window losing
 * focus closes it (a locked preview stays, as with the file type chip).
 */
export function useShiftHoverPreview(asset: Asset) {
    const preview = usePreview();
    const latest = useRef({preview, asset});
    useEffect(() => {
        latest.current = {preview, asset};
    });
    const [hovered, setHovered] = useState<HTMLElement | null>(null);
    const opened = useRef(false);

    const show = useCallback((anchor: HTMLElement) => {
        const {preview, asset} = latest.current;
        opened.current = true;
        preview.onEnter(asset, anchor);
    }, []);
    const hide = useCallback(() => {
        const {preview, asset} = latest.current;
        if (opened.current) {
            opened.current = false;
            preview.onLeave(asset);
        }
    }, []);
    // Stable: the preview context changes as the preview opens, which must
    // not count as leaving
    useEffect(() => hide, [hide]);

    useEffect(() => {
        if (!hovered) {
            return;
        }
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Shift' && !opened.current) {
                show(hovered);
            }
        };
        const onKeyUp = (e: KeyboardEvent) => {
            if (e.key === 'Shift') {
                hide();
            }
        };
        window.addEventListener('keydown', onKeyDown);
        window.addEventListener('keyup', onKeyUp);
        window.addEventListener('blur', hide);

        return () => {
            window.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('keyup', onKeyUp);
            window.removeEventListener('blur', hide);
        };
    }, [hovered, show, hide]);

    // Fired on entering the element and each of its children: coming back
    // from the file type chip, whose own leave schedules the closing
    const onMouseOver = useCallback(
        (e: MouseEvent<HTMLElement>) => {
            const anchor = e.currentTarget;
            setHovered(anchor);
            if (e.shiftKey) {
                show(anchor);
            }
        },
        [show]
    );

    // Catches up with a Shift pressed or released while the window had no
    // focus, which fired no key event here
    const onMouseMove = useCallback(
        (e: MouseEvent<HTMLElement>) => {
            if (e.shiftKey) {
                if (!opened.current) {
                    show(e.currentTarget);
                }
            } else {
                hide();
            }
        },
        [show, hide]
    );

    const onMouseLeave = useCallback(() => {
        setHovered(null);
        hide();
    }, [hide]);

    return {onMouseOver, onMouseMove, onMouseLeave};
}
