// @vitest-environment node
import {readFileSync} from 'node:fs';
import {describe, expect, it} from 'vitest';
import {contrastRatio, weakPairs} from './contrast';
import {
    baseThemeColors,
    THEME_COLOR_TOKENS,
    type ThemeColorToken,
} from './customTheme';
import {presetCssVars} from './presetCss';
import {themePresets, type ThemeMode} from './presets';

const themesCss = readFileSync(
    new URL('../styles/themes.css', import.meta.url),
    'utf8'
);
const baseCss = readFileSync(
    new URL('../../ui/styles/base.css', import.meta.url),
    'utf8'
);

type Lab = [l: number, a: number, b: number];

function parseOklch(value: string): Lab {
    const [l, c, h] = value
        .match(/^oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)$/)!
        .slice(1)
        .map(Number);
    const angle = (h * Math.PI) / 180;

    return [l, c * Math.cos(angle), c * Math.sin(angle)];
}

/** sRGB hex of an OKLab color, clipped to the gamut */
function toHex([lightness, a, b]: Lab): string {
    const l = (lightness + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m = (lightness - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s = (lightness - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const linear = [
        4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
        -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
        -0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s,
    ];

    return `#${linear
        .map(value => {
            const v = Math.min(1, Math.max(0, value));
            const channel =
                v <= 0.0031308 ? 12.92 * v : 1.055 * v ** (1 / 2.4) - 0.055;

            return Math.round(channel * 255)
                .toString(16)
                .padStart(2, '0');
        })
        .join('')}`;
}

/** The declarations of the base palette, not matched by `presetCssVars` */
function baseCssVars(mode: ThemeMode): Record<string, string> {
    const block = themesCss.match(
        mode === 'dark' ? /\n\.dark \{([^}]*)\}/ : /:root \{([^}]*)\}/
    )![1];

    return Object.fromEntries(
        [...block.matchAll(/(--[\w-]+): ([^;]+);/g)].map(m => [m[1], m[2]])
    );
}

const modes: ThemeMode[] = ['light', 'dark'];
const palettes = ['default', ...themePresets.map(p => p.id)].flatMap(id =>
    modes.map(mode => {
        const vars =
            id === 'default'
                ? baseCssVars(mode)
                : presetCssVars(themesCss, id, mode)!;
        const colors = Object.fromEntries(
            THEME_COLOR_TOKENS.map(t => [t, parseOklch(vars[`--${t}`])])
        ) as Record<ThemeColorToken, Lab>;

        return {id, mode, colors};
    })
);

function toHexPalette(colors: Record<ThemeColorToken, Lab>) {
    return Object.fromEntries(
        THEME_COLOR_TOKENS.map(t => [t, toHex(colors[t])])
    ) as Record<ThemeColorToken, string>;
}

describe('contrastRatio', () => {
    it('follows the WCAG formula, whatever the order', () => {
        expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5);
        expect(contrastRatio('#ffffff', '#ffffff')).toBe(1);
        expect(contrastRatio('#777777', '#ffffff')).toBeCloseTo(4.48, 2);
        expect(contrastRatio('#ffffff', '#777777')).toBeCloseTo(4.48, 2);
    });
});

describe('weakPairs', () => {
    it('tells the text, its background and their ratio', () => {
        const [pair, ...others] = weakPairs({
            ...baseThemeColors.light,
            'warning-foreground': '#ffffff',
        });

        expect(others).toEqual([]);
        expect(pair).toMatchObject({
            foreground: 'warning-foreground',
            background: 'warning',
        });
        expect(pair.ratio).toBeLessThan(3);
    });

    it.each(palettes)('finds none in $id ($mode)', ({colors}) => {
        expect(weakPairs(toHexPalette(colors))).toEqual([]);
    });

    it.each(modes)('finds none in the hex base palette (%s)', mode => {
        expect(weakPairs(baseThemeColors[mode])).toEqual([]);
    });
});

describe('the outline of the checkboxes, radios and switches', () => {
    const share =
        Number(
            baseCss.match(
                /--color-control-border: color-mix\(\s*in oklab,\s*var\(--foreground\) (\d+)%,\s*var\(--background\)\s*\)/
            )![1]
        ) / 100;

    it.each(palettes)('stands out in $id ($mode)', ({colors}) => {
        const outline = toHex(
            colors.foreground.map(
                (v, i) => share * v + (1 - share) * colors.background[i]
            ) as Lab
        );
        for (const surface of ['background', 'card', 'popover'] as const) {
            expect(
                contrastRatio(outline, toHex(colors[surface])),
                surface
            ).toBeGreaterThanOrEqual(3);
        }
    });
});

describe('baseThemeColors', () => {
    it.each(modes)('is the base palette of the stylesheet (%s)', mode => {
        const {colors} = palettes.find(
            p => p.id === 'default' && p.mode === mode
        )!;

        expect(baseThemeColors[mode]).toEqual(toHexPalette(colors));
    });
});

describe('the swatches of the presets', () => {
    it.each(themePresets)('are the colors of $id', ({id, swatch}) => {
        const {colors} = palettes.find(p => p.id === id && p.mode === 'light')!;

        expect(swatch).toEqual([
            toHex(colors.background),
            toHex(colors.primary),
        ]);
    });
});
