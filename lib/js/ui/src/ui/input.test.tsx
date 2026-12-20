import {describe, expect, it} from 'vitest';
import {render} from '@testing-library/react';
import type {ReactElement} from 'react';
import {Input} from './input';

function classesOf(element: ReactElement): string[] {
    const {container} = render(element);

    return container.querySelector('input')!.className.split(' ');
}

describe('Input', () => {
    it('never gets narrower than the content of a date field', () => {
        const classes = classesOf(<Input type="datetime-local" />);

        expect(classes).toContain('min-w-max');
        expect(classes).not.toContain('min-w-0');
    });

    it('lets a text field shrink', () => {
        const classes = classesOf(<Input type="text" />);

        expect(classes).toContain('min-w-0');
        expect(classes).not.toContain('min-w-max');
    });

    it('keeps the min width given by the caller', () => {
        const classes = classesOf(<Input type="date" className="min-w-0" />);

        expect(classes).toContain('min-w-0');
        expect(classes).not.toContain('min-w-max');
    });
});
