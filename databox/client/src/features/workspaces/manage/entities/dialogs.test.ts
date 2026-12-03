import {describe, expect, it} from 'vitest';
import {previewLines} from './dialogs';

describe('previewLines', () => {
    const lines = (n: number) =>
        Array.from({length: n}, (_, i) => `line ${i + 1}`).join('\n');

    it('keeps a text of up to 50 lines', () => {
        expect(previewLines(lines(50))).toBeUndefined();
    });

    it('cuts a longer text after 50 lines', () => {
        expect(previewLines(lines(51))).toBe(`${lines(50)}\n...`);
        expect(previewLines(lines(51).replaceAll('\n', '\r\n'))).toBe(
            `${lines(50)}\n...`
        );
    });
});
