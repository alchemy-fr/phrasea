'use client';

import * as React from 'react';
import {cn} from '../utils/cn';
import {FieldRowProvider, useFieldAria, useFieldRow} from './field-row';

// The browser clips the picker icon of a native date/time field when the field
// is narrower than its content.
const dateTimeTypes = new Set([
    'date',
    'datetime-local',
    'time',
    'month',
    'week',
]);

export function Input({
    className,
    type,
    ...props
}: React.ComponentProps<'input'>) {
    const aria = useFieldAria(props);

    return (
        <input
            type={type}
            data-slot="input"
            className={cn(
                'flex h-9 w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-colors outline-none file:border-0 file:bg-transparent file:text-sm file:font-medium placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring/60 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/30',
                type && dateTimeTypes.has(type) && 'min-w-max',
                className
            )}
            {...props}
            {...aria}
        />
    );
}

export function Textarea({
    className,
    ...props
}: React.ComponentProps<'textarea'>) {
    const aria = useFieldAria(props);

    return (
        <textarea
            data-slot="textarea"
            className={cn(
                'flex min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring/60 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive',
                className
            )}
            {...props}
            {...aria}
        />
    );
}

export function Label({className, ...props}: React.ComponentProps<'label'>) {
    return (
        <label
            data-slot="label"
            className={cn(
                'flex items-center gap-2 text-sm font-medium leading-none peer-disabled:cursor-not-allowed peer-disabled:opacity-50',
                className
            )}
            {...props}
        />
    );
}

export function FieldError({
    id,
    children,
}: {
    id?: string;
    children?: React.ReactNode;
}) {
    if (!children) {
        return null;
    }

    return (
        <p id={id} className="mt-1 text-xs text-destructive">
            {children}
        </p>
    );
}

export function FieldHelp({
    id,
    children,
}: {
    id?: string;
    children?: React.ReactNode;
}) {
    if (!children) {
        return null;
    }

    return (
        <p id={id} className="mt-1 text-xs text-muted-foreground">
            {children}
        </p>
    );
}

/**
 * A label and its field. Without `htmlFor`, the label names the fields inside
 * which have no name of their own; the error and the help describe them.
 */
export function FormRow({
    label,
    htmlFor,
    error,
    help,
    children,
    className,
    inline,
    'data-testid': testId,
}: {
    'label'?: React.ReactNode;
    'htmlFor'?: string;
    'error'?: React.ReactNode;
    'help'?: React.ReactNode;
    'children': React.ReactNode;
    'className'?: string;
    'inline'?: boolean;
    'data-testid'?: string;
}) {
    const id = React.useId();
    const parent = useFieldRow();
    const labelId = `${id}-label`;
    const errorId = `${id}-error`;
    const helpId = `${id}-help`;
    const ownLabelId = htmlFor ? undefined : labelId;
    const describedBy = [error ? errorId : null, help ? helpId : null]
        .filter(Boolean)
        .join(' ');

    return (
        <div
            data-testid={testId}
            className={cn(
                'mb-4',
                inline && 'flex items-center gap-3',
                className
            )}
        >
            {label ? (
                <Label
                    id={labelId}
                    htmlFor={htmlFor}
                    className={cn(!inline && 'mb-1.5')}
                >
                    {label}
                </Label>
            ) : null}
            <FieldRowProvider
                labelId={label ? ownLabelId : parent?.labelId}
                describedBy={describedBy || parent?.describedBy}
            >
                {children}
            </FieldRowProvider>
            <FieldError id={errorId}>{error}</FieldError>
            <FieldHelp id={helpId}>{help}</FieldHelp>
        </div>
    );
}
