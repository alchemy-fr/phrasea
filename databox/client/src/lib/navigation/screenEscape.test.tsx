import {afterEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen} from '@testing-library/react';
import {useEffect, useState} from 'react';
import {Dialog, DialogContent, DialogTitle} from '@alchemy/ui/ui/dialog';
import {useIsScreenEscape} from './screenEscape';

function Viewer({onClose}: {onClose: () => void}) {
    const isScreenEscape = useIsScreenEscape();
    const [open, setOpen] = useState(true);
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (isScreenEscape(e)) {
                onClose();
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [isScreenEscape, onClose]);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle>Download</DialogTitle>
            </DialogContent>
        </Dialog>
    );
}

let fullscreenElement: Element | null = null;
Object.defineProperty(document, 'fullscreenElement', {
    configurable: true,
    get: () => fullscreenElement,
});

function setFullscreen(element: Element | null) {
    fullscreenElement = element;
    fireEvent(document, new Event('fullscreenchange'));
}

const press = (init: object = {}) =>
    fireEvent.keyDown(document.body, {key: 'Escape', ...init});
const release = () => fireEvent.keyUp(document.body, {key: 'Escape'});

/** The viewer, its dialog closed by a first Escape */
function renderViewer() {
    const onClose = vi.fn();
    render(<Viewer onClose={onClose} />);
    press();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(onClose).not.toHaveBeenCalled();
    release();

    return onClose;
}

afterEach(() => {
    fullscreenElement = null;
});

describe('useIsScreenEscape', () => {
    it('leaves to a dialog the Escape closing it', () => {
        const onClose = renderViewer();
        press();

        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('ignores a key held down', () => {
        const onClose = renderViewer();
        press({repeat: true});

        expect(onClose).not.toHaveBeenCalled();
    });

    it('ignores the Escape leaving the full screen, before or after it', () => {
        const onClose = renderViewer();
        setFullscreen(document.body);
        press();
        expect(onClose).not.toHaveBeenCalled();

        setFullscreen(null);
        press();
        expect(onClose).not.toHaveBeenCalled();

        release();
        press();
        expect(onClose).toHaveBeenCalledTimes(1);
    });
});
