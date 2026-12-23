import {describe, expect, it} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {useState} from 'react';
import {Dialog, DialogContent, DialogTitle} from '../ui/dialog';
import {Input} from '../ui/input';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../ui/menu';
import {useFocusReturnOnUnmount} from './focusReturn';

/** A dialog without a trigger, as those of `openModal()` */
function Screen({onCloseAutoFocus}: {onCloseAutoFocus?: (e: Event) => void}) {
    const [open, setOpen] = useState(false);
    const [removed, setRemoved] = useState(false);

    return (
        <>
            {removed ? null : (
                <button type="button" onClick={() => setOpen(true)}>
                    open
                </button>
            )}
            <DropdownMenu>
                <DropdownMenuTrigger>menu</DropdownMenuTrigger>
                <DropdownMenuContent>
                    <DropdownMenuItem onSelect={() => setOpen(true)}>
                        open from the menu
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent
                    aria-describedby={undefined}
                    onCloseAutoFocus={onCloseAutoFocus}
                >
                    <DialogTitle>Title</DialogTitle>
                    <Input autoFocus aria-label="field" />
                    <button type="button" onClick={() => setRemoved(true)}>
                        remove
                    </button>
                </DialogContent>
            </Dialog>
        </>
    );
}

async function openFromButton() {
    const button = screen.getByText('open');
    button.focus();
    fireEvent.click(button);
    await waitFor(() =>
        expect(document.activeElement).toBe(screen.getByLabelText('field'))
    );
}

async function closeDialog(whileClosing?: () => void) {
    fireEvent.keyDown(document.activeElement!, {key: 'Escape'});
    whileClosing?.();
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    // Radix gives the focus back in a timeout
    await act(() => new Promise(resolve => setTimeout(resolve)));
}

describe('focus return of a dialog', () => {
    it('goes back to the button, even with an autoFocus field', async () => {
        render(<Screen />);
        await openFromButton();
        await closeDialog();

        expect(document.activeElement).toBe(screen.getByText('open'));
    });

    it('goes back to the trigger of the menu it was opened from', async () => {
        render(<Screen />);
        const trigger = screen.getByText('menu');
        trigger.focus();
        fireEvent.keyDown(trigger, {key: 'Enter'});
        const item = await screen.findByRole('menuitem');
        act(() => item.focus());
        fireEvent.click(item);
        await screen.findByRole('dialog');
        await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
        await closeDialog();

        expect(document.activeElement).toBe(trigger);
    });

    it('leaves the focus to the caller', async () => {
        render(<Screen onCloseAutoFocus={e => e.preventDefault()} />);
        await openFromButton();
        await closeDialog();

        expect(document.activeElement).not.toBe(screen.getByText('open'));
    });

    it('leaves the focus where it went while the dialog was closing', async () => {
        render(
            <>
                <Screen />
                <Input aria-label="other" />
            </>
        );
        await openFromButton();
        const other = screen.getByLabelText('other');
        await closeDialog(() => other.focus());

        expect(document.activeElement).toBe(other);
    });

    it('goes back to the button from a container around it', async () => {
        render(
            <div tabIndex={-1} data-testid="around">
                <Screen />
            </div>
        );
        await openFromButton();
        await closeDialog(() => screen.getByTestId('around').focus());

        expect(document.activeElement).toBe(screen.getByText('open'));
    });

    it('does nothing when the element is gone', async () => {
        render(<Screen />);
        await openFromButton();
        fireEvent.click(screen.getByText('remove'));
        await closeDialog();

        expect(document.activeElement).toBe(document.body);
    });
});

describe('useFocusReturnOnUnmount', () => {
    function Panel() {
        useFocusReturnOnUnmount();

        return <Input autoFocus aria-label="panel" />;
    }

    it('goes back to the element focused before', async () => {
        const {rerender} = render(<button type="button">open</button>);
        screen.getByText('open').focus();
        rerender(
            <>
                <button type="button">open</button>
                <Panel />
            </>
        );
        rerender(<button type="button">open</button>);
        await act(() => new Promise(resolve => setTimeout(resolve)));

        expect(document.activeElement).toBe(screen.getByText('open'));
    });
});
