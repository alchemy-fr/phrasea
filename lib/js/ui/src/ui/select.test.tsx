import {describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '../test/i18n';
import {SimpleSelect} from './select';

globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;
Element.prototype.scrollIntoView ??= () => {};

const options = [
    {value: 'low', label: 'Low definition - 600p'},
    {value: 'watermark', label: <b>Low definition - watermark</b>},
];

function renderSelect(value?: string) {
    const onValueChange = vi.fn();
    render(
        <I18nextProvider i18n={createI18n('en')}>
            <SimpleSelect
                value={value}
                onValueChange={onValueChange}
                options={options}
                placeholder="Choose"
            />
        </I18nextProvider>
    );

    return {onValueChange, trigger: screen.getAllByRole('combobox')[0]};
}

describe('SimpleSelect', () => {
    it('gives the whole text of the options, which may be truncated', () => {
        const {trigger} = renderSelect('watermark');
        expect(trigger.title).toBe('Low definition - watermark');

        fireEvent.click(trigger);
        expect(screen.getAllByRole('option').map(o => o.title)).toEqual([
            'Low definition - 600p',
            'Low definition - watermark',
        ]);
    });

    it('has no title without a value', () => {
        expect(renderSelect().trigger.hasAttribute('title')).toBe(false);
    });

    it('selects an option found with the search', () => {
        const {onValueChange, trigger} = renderSelect('low');
        fireEvent.click(trigger);
        fireEvent.change(screen.getByPlaceholderText('Search…'), {
            target: {value: 'water'},
        });
        const found = screen.getAllByRole('option');
        expect(found).toHaveLength(1);

        fireEvent.click(found[0]);
        expect(onValueChange).toHaveBeenCalledWith('watermark');
        expect(screen.queryAllByRole('option')).toHaveLength(0);
    });
});
