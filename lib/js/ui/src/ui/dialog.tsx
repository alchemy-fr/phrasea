'use client';

import * as React from 'react';
import {Dialog as DialogPrimitive} from 'radix-ui';
import {XIcon} from 'lucide-react';
import {useTranslation} from 'react-i18next';
import {cn} from '../utils/cn';
import {FocusOrigin, useFocusReturn} from '../utils/focusReturn';
import {FieldRowBoundary} from './field-row';

export const Dialog = DialogPrimitive.Root;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogPortal = DialogPrimitive.Portal;
export const DialogClose = DialogPrimitive.Close;

/**
 * Marks a control that stays usable above an open modal (it must also be
 * stacked above the overlay and get `pointer-events: auto`, since the modal
 * disables them on the body): interacting with it does not dismiss the modal.
 */
export const KEEP_MODAL_OPEN_ATTR = 'data-keep-modal-open';

type OutsideEvent = CustomEvent<{originalEvent: Event}>;

export function keepModalOpenOn<E extends OutsideEvent>(
    handler?: (event: E) => void
) {
    return (event: E) => {
        if (
            event.target instanceof Element &&
            event.target.closest(`[${KEEP_MODAL_OPEN_ATTR}]`)
        ) {
            event.preventDefault();
            return;
        }
        handler?.(event);
    };
}

export function DialogOverlay({
    className,
    animateIn = true,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Overlay> & {
    animateIn?: boolean;
}) {
    return (
        <DialogPrimitive.Overlay
            data-slot="dialog-overlay"
            className={cn(
                'fixed inset-0 z-50 bg-black/50 backdrop-blur-[2px] data-[state=closed]:animate-out data-[state=closed]:fill-mode-forwards data-[state=closed]:fade-out-0',
                animateIn &&
                    'data-[state=open]:animate-in data-[state=open]:fade-in-0',
                className
            )}
            {...props}
        />
    );
}

export type DialogSize = 'sm' | 'md' | 'lg' | 'xl' | 'full';

const sizeClasses: Record<DialogSize, string> = {
    sm: 'sm:max-w-md',
    md: 'sm:max-w-xl',
    lg: 'sm:max-w-3xl',
    xl: 'sm:max-w-6xl',
    full: 'h-[100dvh] max-h-none w-screen max-w-none rounded-none border-0 sm:max-w-none',
};

export function DialogContent({
    className,
    children,
    hideClose = false,
    size = 'md',
    animateIn = true,
    overlayClassName,
    onInteractOutside,
    onCloseAutoFocus,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Content> & {
    hideClose?: boolean;
    overlayClassName?: string;
    size?: DialogSize;
    /** false: shows up at once, e.g. in place of another screen */
    animateIn?: boolean;
}) {
    const {t} = useTranslation();
    const focusReturn = useFocusReturn(onCloseAutoFocus);

    return (
        <DialogPortal>
            <DialogOverlay animateIn={animateIn} className={overlayClassName} />
            <DialogPrimitive.Content
                data-slot="dialog-content"
                className={cn(
                    'fixed top-1/2 left-1/2 z-50 grid w-full max-w-[calc(100%-2rem)] -translate-x-1/2 -translate-y-1/2 gap-4 rounded-lg border bg-background p-6 shadow-lg duration-200 data-[state=closed]:animate-out data-[state=closed]:fill-mode-forwards data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95',
                    animateIn &&
                        'data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95',
                    'max-h-[calc(100dvh-2rem)] overflow-hidden flex flex-col',
                    sizeClasses[size],
                    className
                )}
                onInteractOutside={keepModalOpenOn(onInteractOutside)}
                onCloseAutoFocus={focusReturn.onCloseAutoFocus}
                {...props}
            >
                <FocusOrigin onOpen={focusReturn.onOpen} />
                <FieldRowBoundary>{children}</FieldRowBoundary>
                {!hideClose ? (
                    <DialogPrimitive.Close className="absolute top-3 right-3 rounded-md p-1 opacity-70 transition-[opacity,background-color] hover:bg-accent hover:opacity-100 focus-visible:ring-2 focus-visible:ring-ring focus:outline-none disabled:pointer-events-none">
                        <XIcon className="size-4" />
                        <span className="sr-only">
                            {t('common.close', 'Close')}
                        </span>
                    </DialogPrimitive.Close>
                ) : null}
            </DialogPrimitive.Content>
        </DialogPortal>
    );
}

export function DialogHeader({
    className,
    ...props
}: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot="dialog-header"
            className={cn('flex flex-col gap-1.5 text-left', className)}
            {...props}
        />
    );
}

export function DialogBody({className, ...props}: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot="dialog-body"
            className={cn(
                // the vertical padding keeps the focus ring of the first and
                // last fields out of the scroll clipping
                '-mx-6 -my-1 min-h-0 flex-1 overflow-y-auto px-6 py-1',
                className
            )}
            {...props}
        />
    );
}

export function DialogFooter({
    className,
    ...props
}: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot="dialog-footer"
            className={cn(
                'flex flex-col-reverse gap-2 sm:flex-row sm:justify-end',
                className
            )}
            {...props}
        />
    );
}

export function DialogTitle({
    className,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Title>) {
    return (
        <DialogPrimitive.Title
            data-slot="dialog-title"
            className={cn('text-lg leading-none font-semibold', className)}
            {...props}
        />
    );
}

export function DialogDescription({
    className,
    ...props
}: React.ComponentProps<typeof DialogPrimitive.Description>) {
    return (
        <DialogPrimitive.Description
            data-slot="dialog-description"
            className={cn('text-sm text-muted-foreground', className)}
            {...props}
        />
    );
}
