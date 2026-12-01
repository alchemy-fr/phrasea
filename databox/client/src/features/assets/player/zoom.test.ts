import {describe, expect, it} from 'vitest';
import {
    clampOffset,
    fitScale,
    initialView,
    MAX_ZOOM,
    nextZoomStep,
    toScale,
    toZoom,
    wheelFactor,
    zoomToRect,
    zoomView,
    type ZoomMetrics,
} from './zoom';

// A 4000×2000 image fitted in a 1000×800 viewport: laid out at 1000×500
const large: ZoomMetrics = {cw: 1000, ch: 800, fw: 1000, fh: 500, nw: 4000};
// A 200×100 image, smaller than the viewport: laid out at its natural size
const small: ZoomMetrics = {cw: 1000, ch: 800, fw: 200, fh: 100, nw: 200};

describe('fitScale', () => {
    it('is 1 without rotation, the layout already fits', () => {
        expect(fitScale(large, 0)).toBe(1);
        expect(fitScale(small, 0)).toBe(1);
    });

    it('fits the rotated image in the viewport', () => {
        // Rotated: 500×1000, the height is bound to 800
        expect(fitScale(large, 90)).toBeCloseTo(0.8);
        expect(fitScale(large, -90)).toBeCloseTo(0.8);
        expect(fitScale(large, 180)).toBe(1);
    });

    it('never enlarges beyond the natural size', () => {
        expect(fitScale(small, 90)).toBe(1);
    });
});

describe('toZoom / toScale', () => {
    it('relates the scale to the natural size', () => {
        expect(toZoom(large, 1)).toBe(0.25);
        expect(toScale(large, 1)).toBe(4);
        expect(toZoom(small, 1)).toBe(1);
    });
});

describe('zoomView', () => {
    it('keeps the point under the pointer in place', () => {
        const v = zoomView(large, initialView, 2, {x: 100, y: 50});
        expect(v.scale).toBe(2);
        // The image point under the pointer was 100px right of its center,
        // it is now 200px right of it
        expect(v.x).toBe(-100);
        expect(v.y).toBe(-50);
    });

    it('does not go below the fitted scale nor beyond the max zoom', () => {
        expect(zoomView(large, initialView, 0.1).scale).toBe(1);
        expect(zoomView(large, initialView, 1000).scale).toBe(
            toScale(large, MAX_ZOOM)
        );
    });
});

describe('clampOffset', () => {
    it('centers a side smaller than the viewport', () => {
        expect(clampOffset(large, {...initialView, x: 50, y: 50})).toEqual(
            initialView
        );
    });

    it('pans a larger side until its edge', () => {
        // 2000×1000 in 1000×800: 500px of margin horizontally, 100 vertically
        const v = clampOffset(large, {
            ...initialView,
            scale: 2,
            x: 900,
            y: -900,
        });
        expect(v.x).toBe(500);
        expect(v.y).toBe(-100);
    });
});

describe('zoomToRect', () => {
    it('fills the viewport with a centered rectangle', () => {
        // 250×200 in 1000×800: 4 times
        const v = zoomToRect(large, initialView, {
            x1: -125,
            y1: -100,
            x2: 125,
            y2: 100,
        });
        expect(v).toEqual({...initialView, scale: 4});
    });

    it('brings the center of the rectangle to the center', () => {
        // Centered on (225, 100), 4 times: 4000×2000, which pans by 1500
        // horizontally and 600 vertically at most
        const v = zoomToRect(large, initialView, {
            x1: 350,
            y1: 200,
            x2: 100,
            y2: 0,
        });
        expect(v.scale).toBe(4);
        expect(v.x).toBe(-900);
        expect(v.y).toBe(-400);
    });

    it('starts from the current view', () => {
        // Zoomed 2 times, panned 100 to the left: the rectangle centered on
        // the viewport shows the image point 100 right of its center
        const v = zoomToRect(
            large,
            {...initialView, scale: 2, x: -100},
            {x1: -125, y1: -100, x2: 125, y2: 100}
        );
        expect(v.scale).toBe(8);
        expect(v.x).toBe(-400);
        expect(v.y).toBe(0);
    });

    it('keeps the image on screen', () => {
        // Centered on (375, 300): -1200 vertically, beyond the 600 allowed
        const v = zoomToRect(large, initialView, {
            x1: 250,
            y1: 200,
            x2: 500,
            y2: 400,
        });
        expect(v.x).toBe(-1500);
        expect(v.y).toBe(-600);
    });

    it('frames the larger side, relatively to the viewport', () => {
        // 500×40: the width is bound to the viewport
        expect(
            zoomToRect(large, initialView, {x1: 0, y1: 0, x2: 500, y2: 40})
                .scale
        ).toBe(2);
    });

    it('does not go beyond the max zoom nor below the fitted scale', () => {
        expect(
            zoomToRect(large, initialView, {x1: 0, y1: 0, x2: 1, y2: 1}).scale
        ).toBe(toScale(large, MAX_ZOOM));
        expect(
            zoomToRect(
                large,
                {...initialView, scale: 2},
                {x1: -2000, y1: -1600, x2: 2000, y2: 1600}
            ).scale
        ).toBe(1);
        expect(
            zoomToRect(small, initialView, {x1: 0, y1: 0, x2: 10, y2: 10}).scale
        ).toBe(toScale(small, MAX_ZOOM));
    });

    it('leaves the view unchanged for a flat rectangle', () => {
        const view = {...initialView, scale: 2, x: 10};
        expect(zoomToRect(large, view, {x1: 0, y1: 0, x2: 0, y2: 50})).toBe(
            view
        );
        expect(zoomToRect(large, view, {x1: 0, y1: 5, x2: 50, y2: 5})).toBe(
            view
        );
    });

    it('works in screen coordinates under rotation', () => {
        const rotated = {...initialView, rotation: 90, scale: 0.8};
        const v = zoomToRect(large, rotated, {
            x1: 100,
            y1: 0,
            x2: 350,
            y2: 200,
        });
        expect(v.rotation).toBe(90);
        expect(v.scale).toBeCloseTo(3.2);
        // Rotated, the image is 1600×3200 on screen: 300 of horizontal
        // margin, 1200 vertically
        expect(v.x).toBeCloseTo(-300);
        expect(v.y).toBeCloseTo(-400);
    });
});

describe('nextZoomStep', () => {
    it('steps through the levels, fit included', () => {
        expect(nextZoomStep(0.25, 0.25, 1)).toBe(0.5);
        expect(nextZoomStep(0.3, 0.3, 1)).toBe(0.5);
        expect(nextZoomStep(0.6, 0.3, -1)).toBe(0.5);
        expect(nextZoomStep(0.45, 0.3, -1)).toBe(0.3);
    });

    it('stops at both ends', () => {
        expect(nextZoomStep(0.3, 0.3, -1)).toBeUndefined();
        expect(nextZoomStep(MAX_ZOOM, 0.3, 1)).toBeUndefined();
    });

    it('tolerates a level close to a step', () => {
        expect(nextZoomStep(0.999, 0.25, 1)).toBe(1.5);
        expect(nextZoomStep(1.001, 0.25, -1)).toBe(0.75);
    });
});

describe('wheelFactor', () => {
    it('zooms in when scrolling up, out when scrolling down', () => {
        expect(
            wheelFactor({deltaY: -100, deltaMode: 0, ctrlKey: false})
        ).toBeGreaterThan(1);
        expect(
            wheelFactor({deltaY: 100, deltaMode: 0, ctrlKey: false})
        ).toBeLessThan(1);
    });

    it('is proportional to the delta, bounded per event', () => {
        const small = wheelFactor({deltaY: -4, deltaMode: 0, ctrlKey: false});
        const notch = wheelFactor({deltaY: -100, deltaMode: 0, ctrlKey: false});
        const huge = wheelFactor({deltaY: -1000, deltaMode: 0, ctrlKey: false});
        expect(small).toBeLessThan(notch);
        expect(huge).toBe(notch);
    });

    it('reads line deltas as pixels', () => {
        expect(wheelFactor({deltaY: -3, deltaMode: 1, ctrlKey: false})).toBe(
            wheelFactor({deltaY: -48, deltaMode: 0, ctrlKey: false})
        );
    });
});
