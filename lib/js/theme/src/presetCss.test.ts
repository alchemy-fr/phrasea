// @vitest-environment node
import {readFileSync} from 'node:fs';
import {describe, expect, it} from 'vitest';
import {presetCssVars} from './presetCss';
import {themePresets} from './presets';
import {THEME_COLOR_TOKENS} from './customTheme';

const themesCss = readFileSync(
    new URL('../styles/themes.css', import.meta.url),
    'utf8'
);

describe('presetCssVars', () => {
    it('reads the palettes and the style of a preset', () => {
        const light = presetCssVars(themesCss, 'ocean', 'light');
        const dark = presetCssVars(themesCss, 'ocean', 'dark');
        expect(light?.['--primary']).toBe('oklch(0.525 0.14 220)');
        expect(light?.['--radius']).toBe('0.75rem');
        expect(light?.['--font-sans']).toBe(
            "var(--font-inter), system-ui, -apple-system, 'Segoe UI', sans-serif"
        );
        expect(dark?.['--primary']).toBe('oklch(0.75 0.13 205)');
        expect(dark).not.toHaveProperty('--radius');
    });

    it('tells the light block from the dark one, whatever their order', () => {
        const css = `/* [data-theme='a'] { --x: 0; } */
.dark[data-theme='a'] { --x: 2; }
[data-theme="a"] {
    --x: 1;
    --y:
        a,
        b;
    color: red;
}`;
        expect(presetCssVars(css, 'a', 'light')).toEqual({
            '--x': '1',
            '--y': 'a, b',
        });
        expect(presetCssVars(css, 'a', 'dark')).toEqual({'--x': '2'});
    });

    it('finds nothing for an unknown or invalid id', () => {
        expect(presetCssVars(themesCss, 'midnight', 'light')).toBeNull();
        expect(presetCssVars(themesCss, "ocean'],*", 'light')).toBeNull();
    });

    it('finds both palettes of every preset', () => {
        for (const {id} of themePresets) {
            for (const mode of ['light', 'dark'] as const) {
                const vars = presetCssVars(themesCss, id, mode);
                for (const token of THEME_COLOR_TOKENS) {
                    expect(vars, `${id} ${mode}`).toHaveProperty(`--${token}`);
                }
            }
            expect(presetCssVars(themesCss, id, 'light'), id).toHaveProperty(
                '--font-sans'
            );
        }
    });
});
