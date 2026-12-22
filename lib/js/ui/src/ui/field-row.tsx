'use client';

import * as React from 'react';

type FieldRow = {
    /** Element naming the fields of the row */
    labelId?: string;
    /** Error and help of the row */
    describedBy?: string;
};

type FieldAria = {
    'id'?: string;
    /**
     * Names a combobox without any label. To leave out for a native field,
     * whose placeholder is a name already.
     */
    'placeholder'?: string;
    'aria-label'?: string;
    'aria-labelledby'?: string;
    'aria-describedby'?: string;
};

const FieldRowContext = React.createContext<FieldRow | null>(null);

export function FieldRowProvider({
    labelId,
    describedBy,
    children,
}: FieldRow & {children: React.ReactNode}) {
    const value = React.useMemo(
        () => ({labelId, describedBy}),
        [labelId, describedBy]
    );

    return (
        <FieldRowContext.Provider value={value}>
            {children}
        </FieldRowContext.Provider>
    );
}

/**
 * What is inside is not a field of the row around it. For the portaled
 * contents, which the context goes through, and the controls which have a
 * label of their own.
 */
export function FieldRowBoundary({children}: {children: React.ReactNode}) {
    return (
        <FieldRowContext.Provider value={null}>
            {children}
        </FieldRowContext.Provider>
    );
}

export function useFieldRow(): FieldRow | null {
    return React.useContext(FieldRowContext);
}

/**
 * ARIA attributes of a field, given its own props: the label of the `FormRow`
 * around names it, unless it has a name (or an `id`, which a label targets)
 * already.
 */
export function useFieldAria(
    props: FieldAria
): Pick<FieldAria, 'aria-label' | 'aria-labelledby' | 'aria-describedby'> {
    const row = useFieldRow();
    const named = props.id || props['aria-label'] || props['aria-labelledby'];
    const labelledby = named ? props['aria-labelledby'] : row?.labelId;

    return {
        'aria-label':
            props['aria-label'] ??
            (named || labelledby ? undefined : props.placeholder),
        'aria-labelledby': labelledby,
        'aria-describedby': props['aria-describedby'] ?? row?.describedBy,
    };
}
