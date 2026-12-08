import {describe, expect, it} from 'vitest';
import {
    canDecodeAudio,
    MAX_DECODED_AUDIO_BYTES,
    peaksFromChannel,
} from './audioWaveform';

describe('canDecodeAudio', () => {
    it('accepts files up to the limit', () => {
        expect(canDecodeAudio(0)).toBe(true);
        expect(canDecodeAudio(MAX_DECODED_AUDIO_BYTES)).toBe(true);
        expect(canDecodeAudio(MAX_DECODED_AUDIO_BYTES + 1)).toBe(false);
    });

    it('refuses a file of unknown size', () => {
        expect(canDecodeAudio(null)).toBe(false);
        expect(canDecodeAudio(undefined)).toBe(false);
        expect(canDecodeAudio()).toBe(false);
    });
});

describe('peaksFromChannel', () => {
    it('keeps the highest absolute sample of each slice', () => {
        expect(
            peaksFromChannel(
                Float32Array.from([0.1, -0.5, 0.25, 0.2, -0.75, 0.5]),
                3
            )
        ).toEqual([0.5, 0.25, 0.75]);
    });

    it('spreads uneven slices over the whole channel', () => {
        const peaks = peaksFromChannel([0, 0, 0, 0, 0, 0, 1], 3);

        expect(peaks).toHaveLength(3);
        expect(peaks[2]).toBe(1);
    });

    it('gives a flat waveform for silence', () => {
        expect(peaksFromChannel(new Float32Array(100), 10)).toEqual(
            new Array(10).fill(0)
        );
    });

    it('gives one peak per sample when there are fewer than asked', () => {
        expect(peaksFromChannel([0.5, -1], 1000)).toEqual([0.5, 1]);
        expect(peaksFromChannel([], 1000)).toEqual([]);
    });
});
