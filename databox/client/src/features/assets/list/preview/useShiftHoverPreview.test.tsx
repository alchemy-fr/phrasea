import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {act, cleanup, fireEvent, render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Asset} from '@/types/api';
import {usePreferencesStore} from '@/features/preferences/store';
import {PreviewProvider} from './PreviewProvider';
import {useShiftHoverPreview} from './useShiftHoverPreview';

vi.mock('@/lib/api/http', () => ({
    api: {put: vi.fn(() => Promise.resolve()), get: vi.fn()},
}));
vi.mock('@/features/assets/player/FilePlayer', () => ({
    FilePlayer: () => <div data-testid="player" />,
}));
vi.mock('@/features/attributes/AttributeList', () => ({
    AttributeList: () => <div data-testid="attributes" />,
}));

const asset = {
    id: '1',
    name: 'Asset 1',
    preview: {file: {id: 'f-1', url: 'http://x/f', type: 'image/png'}},
    capabilities: {},
} as unknown as Asset;

function Item() {
    const handlers = useShiftHoverPreview(asset);

    return <div data-testid="item" {...handlers} />;
}

function renderItem() {
    return render(
        <I18nextProvider i18n={createI18n('en')}>
            <PreviewProvider>
                <Item />
            </PreviewProvider>
        </I18nextProvider>
    );
}

const flush = () => act(() => vi.advanceTimersByTime(150));
const previewShown = () => screen.queryByText('Asset 1') !== null;

describe('useShiftHoverPreview', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        usePreferencesStore.setState({preferences: {}, authenticated: true});
    });
    afterEach(() => {
        cleanup();
        vi.useRealTimers();
    });

    it('opens nothing on a plain hover', () => {
        renderItem();
        const item = screen.getByTestId('item');
        fireEvent.mouseOver(item);
        fireEvent.mouseMove(item);
        flush();
        expect(previewShown()).toBe(false);
    });

    it('opens on hover with Shift held and closes on leave', () => {
        renderItem();
        const item = screen.getByTestId('item');
        fireEvent.mouseOver(item, {shiftKey: true});
        flush();
        expect(previewShown()).toBe(true);

        fireEvent.mouseLeave(item);
        flush();
        expect(previewShown()).toBe(false);
    });

    it('follows Shift pressed and released during the hover', () => {
        renderItem();
        const item = screen.getByTestId('item');
        fireEvent.mouseOver(item);
        flush();
        expect(previewShown()).toBe(false);

        fireEvent.keyDown(window, {key: 'Shift'});
        flush();
        expect(previewShown()).toBe(true);

        fireEvent.keyUp(window, {key: 'Shift'});
        flush();
        expect(previewShown()).toBe(false);

        // Keys pressed once the pointer is gone do nothing
        fireEvent.mouseLeave(item);
        fireEvent.keyDown(window, {key: 'Shift'});
        flush();
        expect(previewShown()).toBe(false);
    });

    it('catches up with Shift on mouse move and closes on blur', () => {
        renderItem();
        const item = screen.getByTestId('item');
        fireEvent.mouseOver(item);
        fireEvent.mouseMove(item, {shiftKey: true});
        flush();
        expect(previewShown()).toBe(true);

        fireEvent.blur(window);
        flush();
        expect(previewShown()).toBe(false);
    });

    it('opens nothing when the preview is disabled in the display preferences', () => {
        usePreferencesStore.setState({
            preferences: {display: {displayPreview: false} as any},
            authenticated: true,
        });
        renderItem();
        const item = screen.getByTestId('item');
        fireEvent.mouseOver(item, {shiftKey: true});
        fireEvent.keyDown(window, {key: 'Shift'});
        flush();
        expect(previewShown()).toBe(false);
    });
});
