import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import type {EntityList} from '@/types/api';
import {createI18n} from '@/i18n';
import {
    ExportHierarchyDialog,
    ImportHierarchyFormatDialog,
} from './HierarchyFormatDialogs';

const api = vi.hoisted(() => ({
    exportEntityHierarchy: vi.fn(),
    exportEntityList: vi.fn(),
}));
vi.mock('@/lib/api/metadata', () => api);
vi.mock('@alchemy/next-ui/utils/misc', () => ({downloadUrl: vi.fn()}));

globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;
Element.prototype.scrollIntoView ??= () => {};
URL.createObjectURL ??= () => 'blob:';

const list = {id: 'l1', name: 'Geo', isHierarchy: true} as EntityList;
const modal = {open: true, onOpenChange: () => {}, modalIndex: 0};

function pickTabulated() {
    fireEvent.click(screen.getByRole('radio', {name: 'Tabulated text'}));
}

describe('hierarchy format dialogs', () => {
    beforeEach(() => {
        const file = {blob: new Blob(), filename: 'geo.csv'};
        api.exportEntityHierarchy.mockReset().mockResolvedValue(file);
        api.exportEntityList.mockReset().mockResolvedValue(file);
    });

    it('exports the CSV, or the tabulated text', async () => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <ExportHierarchyDialog {...modal} list={list} />
            </I18nextProvider>
        );
        fireEvent.click(screen.getByRole('button', {name: /export/i}));
        await waitFor(() =>
            expect(api.exportEntityHierarchy).toHaveBeenCalledWith('l1')
        );

        pickTabulated();
        fireEvent.click(screen.getByRole('button', {name: /export/i}));
        await waitFor(() =>
            expect(api.exportEntityList).toHaveBeenCalledWith('l1', {
                format: 'thesaurus',
            })
        );
    });

    it('hands the chosen format to the import', async () => {
        const onChoose = vi.fn();
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <ImportHierarchyFormatDialog
                    {...modal}
                    list={list}
                    onChoose={onChoose}
                />
            </I18nextProvider>
        );
        pickTabulated();
        fireEvent.click(screen.getByRole('button', {name: /continue/i}));
        await waitFor(() => expect(onChoose).toHaveBeenCalledWith('thesaurus'));
    });
});
