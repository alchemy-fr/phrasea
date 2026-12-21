import {beforeEach, describe, expect, it, vi} from 'vitest';
import {act, fireEvent, render, screen, waitFor} from '@testing-library/react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Asset, AttributeRestoreResult} from '@/types/api';
import {RestoreAttributesDialog} from './RestoreAttributesDialog';

// Radix measures the checkboxes and radios
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;

const mocks = vi.hoisted(() => ({
    restoreAttributesAll: vi.fn(),
    success: vi.fn(),
}));
vi.mock('@/lib/api/attributeVersions', () => ({
    restoreAttributesAll: mocks.restoreAttributesAll,
}));
vi.mock('sonner', () => ({toast: {success: mocks.success, error: vi.fn()}}));

function result(
    over: Partial<AttributeRestoreResult> = {}
): AttributeRestoreResult {
    return {
        assets: 2,
        changes: 3,
        conflicts: 0,
        notEditable: 0,
        unchanged: 0,
        unavailable: 0,
        next: null,
        truncated: false,
        ...over,
    };
}

const assets = [{id: 'a1'}, {id: 'a2'}] as unknown as Asset[];

function renderDialog(props: Record<string, unknown> = {assets}) {
    const queryClient = new QueryClient();
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries');
    const onComplete = vi.fn();
    act(() => {
        render(
            <QueryClientProvider client={queryClient}>
                <I18nextProvider i18n={createI18n('en')}>
                    <RestoreAttributesDialog
                        open
                        onOpenChange={() => undefined}
                        onComplete={onComplete}
                        {...props}
                    />
                </I18nextProvider>
            </QueryClientProvider>
        );
    });

    return {invalidate, onComplete};
}

const submitButton = () =>
    screen.getByRole<HTMLButtonElement>('button', {name: 'Restore attributes'});

describe('RestoreAttributesDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('previews then restores the values of a date', async () => {
        mocks.restoreAttributesAll.mockResolvedValue(result());
        const {invalidate, onComplete} = renderDialog();

        expect(submitButton().disabled).toBe(true);
        fireEvent.change(screen.getByTestId('attribute-restore-date'), {
            target: {value: '2026-03-01T10:30'},
        });
        fireEvent.click(screen.getByRole('button', {name: 'Preview changes'}));

        await waitFor(() =>
            expect(
                screen.getByTestId('attribute-restore-summary').textContent
            ).toContain('3 attributes to restore on 2 assets')
        );
        const date = new Date('2026-03-01T10:30').toISOString();
        expect(mocks.restoreAttributesAll).toHaveBeenCalledWith({
            date,
            assets: ['a1', 'a2'],
            overwrite: false,
            dryRun: true,
        });
        expect(submitButton().disabled).toBe(false);

        fireEvent.click(submitButton());

        await waitFor(() => expect(onComplete).toHaveBeenCalled());
        expect(mocks.restoreAttributesAll).toHaveBeenLastCalledWith(
            {date, assets: ['a1', 'a2'], overwrite: false},
            expect.any(Function)
        );
        expect(mocks.success).toHaveBeenCalledWith('3 attributes restored');
        expect(invalidate).toHaveBeenCalledWith({
            queryKey: ['attribute-versions'],
        });
    });

    it('offers to overwrite the values changed since', async () => {
        mocks.restoreAttributesAll
            .mockResolvedValueOnce(
                result({changes: 0, assets: 0, conflicts: 2, unavailable: 1})
            )
            .mockResolvedValueOnce(result({changes: 2, conflicts: 2}));
        renderDialog({versionIds: ['v1']});

        // Undoing versions previews at once
        await waitFor(() =>
            expect(
                screen.getByTestId('attribute-restore-summary').textContent
            ).toContain('2 attributes changed since')
        );
        expect(
            screen.getByTestId('attribute-restore-summary').textContent
        ).toContain('history broken by a change made outside of it');
        expect(screen.queryByTestId('attribute-restore-date')).toBeNull();
        expect(submitButton().disabled).toBe(true);

        fireEvent.click(screen.getByTestId('attribute-restore-overwrite'));

        await waitFor(() => expect(submitButton().disabled).toBe(false));
        expect(mocks.restoreAttributesAll).toHaveBeenLastCalledWith({
            versionIds: ['v1'],
            overwrite: true,
            dryRun: true,
        });
    });

    it('forgets the preview of another date', async () => {
        mocks.restoreAttributesAll.mockResolvedValue(result());
        renderDialog();
        const input = screen.getByTestId('attribute-restore-date');
        fireEvent.change(input, {target: {value: '2026-03-01T10:30'}});
        fireEvent.click(screen.getByRole('button', {name: 'Preview changes'}));
        await waitFor(() => expect(submitButton().disabled).toBe(false));

        fireEvent.change(input, {target: {value: '2026-02-01T10:30'}});

        expect(submitButton().disabled).toBe(true);
        expect(screen.queryByTestId('attribute-restore-summary')).toBeNull();
    });
});
