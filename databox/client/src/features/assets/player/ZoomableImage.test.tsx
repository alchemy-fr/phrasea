import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {cleanup, fireEvent, render, screen} from '@testing-library/react';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {ZoomableImage} from './ZoomableImage';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (_key: string, defaultValue: string) => defaultValue,
    }),
}));

// A 4000×2000 image fitted in a 1000×800 viewport: laid out at 1000×500,
// shown at 25%
const viewport = {width: 1000, height: 800};

function renderImage() {
    const onContentClick = vi.fn();
    render(
        <TooltipPrimitive.Provider>
            <ZoomableImage
                src="https://s3/photo.jpg"
                alt="photo"
                onContentClick={onContentClick}
            />
        </TooltipPrimitive.Provider>
    );
    const img = screen.getByAltText('photo') as HTMLImageElement;
    fireEvent.load(img);

    return {
        onContentClick,
        img,
        container: screen.getByTestId('zoomable-image'),
        zoomLevel: () => screen.getByTestId('zoom-level').textContent,
        zone: () => screen.queryByTestId('zoom-zone'),
    };
}

type Point = [number, number];

function pointer(
    type: 'pointerDown' | 'pointerMove' | 'pointerUp',
    target: HTMLElement,
    [clientX, clientY]: Point,
    shiftKey = false
) {
    fireEvent[type](target, {
        button: 0,
        pointerId: 1,
        clientX,
        clientY,
        shiftKey,
    });
}

describe('ZoomableImage', () => {
    beforeEach(() => {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                disconnect() {}
            }
        );
        vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(
            viewport.width
        );
        vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(
            viewport.height
        );
        vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(
            1000
        );
        vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(
            500
        );
        vi.spyOn(
            HTMLImageElement.prototype,
            'naturalWidth',
            'get'
        ).mockReturnValue(4000);
        vi.spyOn(
            HTMLElement.prototype,
            'getBoundingClientRect'
        ).mockReturnValue({
            x: 0,
            y: 0,
            left: 0,
            top: 0,
            right: viewport.width,
            bottom: viewport.height,
            width: viewport.width,
            height: viewport.height,
            toJSON: () => ({}),
        });
        // Not implemented by jsdom
        HTMLElement.prototype.setPointerCapture = () => {};
    });

    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        Reflect.deleteProperty(HTMLElement.prototype, 'setPointerCapture');
    });

    it('zooms to the zone drawn over the fitted image', () => {
        const {container, img, zoomLevel, zone} = renderImage();
        expect(zoomLevel()).toBe('25%');

        // 250×200 around the center: 4 times
        pointer('pointerDown', container, [375, 300]);
        expect(zone()).toBeNull();
        pointer('pointerMove', container, [625, 500]);
        expect(zone()).not.toBeNull();
        expect(zone()!.style.left).toBe('375px');
        expect(zone()!.style.width).toBe('250px');
        pointer('pointerUp', container, [625, 500]);

        expect(zone()).toBeNull();
        expect(img.style.transform).toBe(
            'translate(0px, 0px) rotate(0deg) scale(4)'
        );
        expect(zoomLevel()).toBe('100%');
    });

    it('draws the zone dragged upwards and to the left', () => {
        const {container, zone} = renderImage();

        pointer('pointerDown', container, [600, 500]);
        pointer('pointerMove', container, [400, 300]);
        expect(zone()!.style.left).toBe('400px');
        expect(zone()!.style.top).toBe('300px');
        expect(zone()!.style.width).toBe('200px');
        expect(zone()!.style.height).toBe('200px');
    });

    it('takes a click without moving for a click on the content', () => {
        const {container, onContentClick, zoomLevel, zone} = renderImage();

        pointer('pointerDown', container, [500, 400]);
        pointer('pointerMove', container, [501, 401]);
        expect(zone()).toBeNull();
        pointer('pointerUp', container, [501, 401]);
        fireEvent.click(container);

        expect(onContentClick).toHaveBeenCalledTimes(1);
        expect(zoomLevel()).toBe('25%');
    });

    it('does not take the end of a zone for a click on the content', () => {
        const {container, onContentClick} = renderImage();

        pointer('pointerDown', container, [375, 300]);
        pointer('pointerMove', container, [625, 500]);
        pointer('pointerUp', container, [625, 500]);
        fireEvent.click(container);

        expect(onContentClick).not.toHaveBeenCalled();
    });

    it('cancels the zone on Escape', () => {
        const {container, zoomLevel, zone} = renderImage();

        pointer('pointerDown', container, [375, 300]);
        pointer('pointerMove', container, [625, 500]);
        fireEvent.keyDown(window, {key: 'Escape'});
        expect(zone()).toBeNull();
        pointer('pointerMove', container, [700, 600]);
        expect(zone()).toBeNull();
        pointer('pointerUp', container, [700, 600]);

        expect(zoomLevel()).toBe('25%');
    });

    it('pans the zoomed image, draws a zone with shift', () => {
        const {container, img, zoomLevel, zone} = renderImage();
        pointer('pointerDown', container, [375, 300]);
        pointer('pointerMove', container, [625, 500]);
        pointer('pointerUp', container, [625, 500]);
        expect(zoomLevel()).toBe('100%');

        pointer('pointerDown', container, [500, 400]);
        pointer('pointerMove', container, [600, 450]);
        expect(zone()).toBeNull();
        expect(img.style.transform).toBe(
            'translate(100px, 50px) rotate(0deg) scale(4)'
        );
        pointer('pointerUp', container, [600, 450]);

        // 100×100: 8 times more
        pointer('pointerDown', container, [400, 300], true);
        pointer('pointerMove', container, [500, 400], true);
        expect(zone()).not.toBeNull();
        pointer('pointerUp', container, [500, 400], true);

        expect(zone()).toBeNull();
        expect(zoomLevel()).toBe('800%');
    });
});
