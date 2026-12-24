import {afterEach, describe, expect, it, vi} from 'vitest';
import {cleanup, fireEvent, render} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {type AttributeDefinition, AttributeType} from '@/types/api';
import {focusableIn} from '@/features/attributes/editor/fieldTabbing';
import {MultiValueEditor, SingleValueEditor} from './AttributeBatchEditorRoute';

function definition(
    extra: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id: 'd1',
        slug: 'd1',
        name: 'Keywords',
        type: AttributeType.Text,
        workspace: '/workspaces/ws',
        editable: true,
        editableInGui: true,
        canEdit: true,
        enabled: true,
        multiple: true,
        ...extra,
    } as unknown as AttributeDefinition;
}

const i18n = createI18n('en');

function multiEditor(def: AttributeDefinition, onAdd: (v: unknown) => void) {
    return (
        <I18nextProvider i18n={i18n}>
            <TooltipPrimitive.Provider>
                <MultiValueEditor
                    definition={def}
                    distinct={[{key: '"one"', value: 'one', count: 1}]}
                    total={2}
                    onAdd={onAdd}
                    onRemove={() => {}}
                    onItem={() => {}}
                    formatValue={(_, value) => String(value)}
                />
            </TooltipPrimitive.Provider>
        </I18nextProvider>
    );
}

const field = () =>
    document.querySelector<HTMLElement>('[data-batch-field]') as HTMLElement;
const input = () => document.getElementById('batch-add-d1') as HTMLInputElement;

/** Presses Tab on `el`, returns whether the event was left to its next handlers */
function tab(el: HTMLElement, init: KeyboardEventInit = {}): boolean {
    el.focus();

    return fireEvent.keyDown(el, {key: 'Tab', ...init});
}

describe('MultiValueEditor', () => {
    afterEach(cleanup);

    it('marks the field taking the focus', () => {
        render(multiEditor(definition(), () => {}));

        expect(focusableIn(field())).toBe(input());
    });

    it('adds the typed value on Tab and lets the editor move on', () => {
        const onAdd = vi.fn();
        render(multiEditor(definition(), onAdd));

        fireEvent.change(input(), {target: {value: 'two'}});
        expect(tab(input())).toBe(true);

        expect(onAdd).toHaveBeenCalledTimes(1);
        expect(onAdd).toHaveBeenCalledWith('two');
        expect(input().value).toBe('');
    });

    it('adds the typed value on Shift+Tab as well', () => {
        const onAdd = vi.fn();
        render(multiEditor(definition(), onAdd));

        fireEvent.change(input(), {target: {value: 'two'}});
        expect(tab(input(), {shiftKey: true})).toBe(true);

        expect(onAdd).toHaveBeenCalledWith('two');
    });

    it('keeps the focus on a typed value out of the limits', () => {
        const onAdd = vi.fn();
        render(multiEditor(definition({maxLength: 3}), onAdd));

        fireEvent.change(input(), {target: {value: 'too long'}});
        expect(tab(input())).toBe(false);

        expect(onAdd).not.toHaveBeenCalled();
        expect(input().value).toBe('too long');
        expect(document.body.textContent).toContain('This value is too long');
    });

    it('adds the typed value once Tab leaves a field made of several controls', () => {
        const onAdd = vi.fn();
        render(multiEditor(definition({type: AttributeType.Color}), onAdd));
        const swatch = field().querySelector('button')!;

        fireEvent.change(input(), {target: {value: '#ff0000'}});
        tab(swatch);
        tab(input(), {shiftKey: true});
        expect(onAdd).not.toHaveBeenCalled();

        tab(input());
        expect(onAdd).toHaveBeenCalledWith('#ff0000');
    });

    it('leaves Tab alone without a typed value', () => {
        const onAdd = vi.fn();
        render(multiEditor(definition(), onAdd));

        expect(tab(input())).toBe(true);

        expect(onAdd).not.toHaveBeenCalled();
    });

    it('leaves Tab with a modifier alone', () => {
        const onAdd = vi.fn();
        render(multiEditor(definition({maxLength: 3}), onAdd));

        fireEvent.change(input(), {target: {value: 'too long'}});
        expect(tab(input(), {ctrlKey: true})).toBe(true);

        expect(onAdd).not.toHaveBeenCalled();
    });
});

describe('SingleValueEditor', () => {
    afterEach(cleanup);

    function singleEditor(def: AttributeDefinition) {
        return (
            <I18nextProvider i18n={i18n}>
                <SingleValueEditor
                    definition={def}
                    distinct={[]}
                    total={2}
                    onChange={() => {}}
                    onCommit={() => {}}
                    onItem={() => {}}
                />
            </I18nextProvider>
        );
    }

    it('marks the field taking the focus', () => {
        render(singleEditor(definition({multiple: false})));

        expect(focusableIn(field())).toBe(document.getElementById('batch-d1'));
    });

    it('has no field to focus when the attribute is locked', () => {
        render(singleEditor(definition({multiple: false, canEdit: false})));

        expect(focusableIn(field())).toBeUndefined();
    });
});
