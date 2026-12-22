import {describe, expect, it, vi} from 'vitest';
import {render, screen} from '@testing-library/react';
import {useEffect} from 'react';
import {I18nextProvider} from 'react-i18next';
import {Tooltip} from 'radix-ui';
import {createI18n} from '@/i18n';
import type {Asset} from '@/types/api';
import {SelectionProvider, useSelectionActions} from '../SelectionProvider';
import {SelectionActions} from './SelectionActions';

vi.mock('@/features/assets/actions/useAssetActions', () => ({
    useAssetActions: () => [
        [
            {id: 'download', label: 'Download', bulk: true, run: vi.fn()},
            {id: 'delete', label: 'Delete', bulk: true, run: vi.fn()},
        ],
    ],
}));
vi.mock('@/lib/auth/AuthProvider', () => ({
    useAuth: () => ({isAuthenticated: true}),
}));
vi.mock('@/features/baskets/BasketSwitcher', () => ({
    BasketSwitcher: () => null,
}));

const pages = [['a', 'b'].map(id => ({id}) as Asset)];
function SelectBoth() {
    const {selectAll} = useSelectionActions();
    useEffect(() => selectAll(pages), [selectAll]);

    return null;
}

describe('SelectionActions', () => {
    it('names its commands, whose text is hidden on most screens', () => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <Tooltip.Provider>
                    <SelectionProvider>
                        <SelectBoth />
                        <SelectionActions pages={pages} />
                    </SelectionProvider>
                </Tooltip.Provider>
            </I18nextProvider>
        );

        expect(screen.getByRole('checkbox', {name: 'Select all'})).toBeTruthy();
        expect(
            screen.getAllByRole('button').map(b => b.getAttribute('aria-label'))
        ).toEqual(['Download', 'Delete']);
    });
});
