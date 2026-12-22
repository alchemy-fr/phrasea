import {describe, expect, it} from 'vitest';
import {render, screen} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {AsyncCombobox} from '../form/AsyncCombobox';
import {Checkbox, LabeledControl} from './controls';
import {FormRow, Input, Textarea} from './input';
import {Popover, PopoverContent, PopoverTrigger} from './overlays';
import {SimpleSelect} from './select';

const select = {
    value: undefined,
    onValueChange: () => undefined,
    options: [{value: 'a', label: 'A'}],
};

describe('FormRow', () => {
    it('names its fields', () => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <FormRow label="Text">
                    <Input />
                </FormRow>
                <FormRow label="Long text">
                    <Textarea />
                </FormRow>
                <FormRow label="List">
                    <SimpleSelect {...select} />
                </FormRow>
                <FormRow label="Search">
                    <AsyncCombobox
                        queryKey={['x']}
                        loadOptions={async () => []}
                        value={undefined}
                        onChange={() => undefined}
                        placeholder="Pick one"
                    />
                </FormRow>
            </QueryClientProvider>
        );

        expect(screen.getByRole('textbox', {name: 'Text'})).toBeTruthy();
        expect(screen.getByRole('textbox', {name: 'Long text'})).toBeTruthy();
        expect(screen.getByRole('combobox', {name: 'List'})).toBeTruthy();
        expect(screen.getByRole('combobox', {name: 'Search'})).toBeTruthy();
    });

    it('describes its fields with its help and its error', () => {
        render(
            <FormRow label="Text" help="Some help" error="Wrong">
                <Input />
            </FormRow>
        );
        const ids = screen
            .getByRole('textbox')
            .getAttribute('aria-describedby')!
            .split(' ');

        expect(
            ids.map(id => document.getElementById(id)?.textContent).sort()
        ).toEqual(['Some help', 'Wrong']);
    });

    it('leaves the name a field already has', () => {
        render(
            <FormRow label="Row">
                <Input aria-label="Own" />
                <LabeledControl label="Option">
                    <Checkbox />
                </LabeledControl>
            </FormRow>
        );

        expect(screen.getByRole('textbox', {name: 'Own'})).toBeTruthy();
        expect(screen.getByRole('checkbox', {name: 'Option'})).toBeTruthy();
    });

    it('keeps the label targeting a field by its id', () => {
        render(
            <FormRow label="Row" htmlFor="target">
                <Input id="target" />
            </FormRow>
        );

        expect(screen.getByLabelText('Row').id).toBe('target');
    });

    it('does not name what a popover shows', () => {
        render(
            <FormRow label="Row">
                <Popover open>
                    <PopoverTrigger>open</PopoverTrigger>
                    <PopoverContent>
                        <Input placeholder="Filter" />
                    </PopoverContent>
                </Popover>
            </FormRow>
        );

        expect(
            screen.getByRole('textbox').getAttribute('aria-labelledby')
        ).toBe(null);
    });
});

describe('a combobox without a label', () => {
    it('falls back on its placeholder', () => {
        render(<SimpleSelect {...select} placeholder="Pick one" />);

        expect(screen.getByRole('combobox', {name: 'Pick one'})).toBeTruthy();
    });
});
