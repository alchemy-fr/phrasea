import type {ThemeColorToken} from './customTheme';

/** What WCAG 2 (1.4.3, level AA) asks of a text of normal size */
export const MIN_TEXT_CONTRAST = 4.5;

export type ColorPair = {
    foreground: ThemeColorToken;
    background: ThemeColorToken;
};

export type WeakPair = ColorPair & {ratio: number};

/** The texts and what the interface writes them on */
export const TEXT_PAIRS: ColorPair[] = [
    {foreground: 'foreground', background: 'background'},
    {foreground: 'muted-foreground', background: 'background'},
    {foreground: 'primary', background: 'background'},
    {foreground: 'card-foreground', background: 'card'},
    {foreground: 'popover-foreground', background: 'popover'},
    {foreground: 'primary-foreground', background: 'primary'},
    {foreground: 'secondary-foreground', background: 'secondary'},
    {foreground: 'muted-foreground', background: 'muted'},
    {foreground: 'accent-foreground', background: 'accent'},
    {foreground: 'destructive-foreground', background: 'destructive'},
    {foreground: 'warning-foreground', background: 'warning'},
    {foreground: 'success-foreground', background: 'success'},
    {foreground: 'sidebar-foreground', background: 'sidebar'},
];

/** WCAG relative luminance of a `#rrggbb` color */
function luminance(hex: string): number {
    const [r, g, b] = [1, 3, 5].map(i => {
        const channel = parseInt(hex.slice(i, i + 2), 16) / 255;

        return channel <= 0.04045
            ? channel / 12.92
            : ((channel + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** WCAG contrast ratio of two `#rrggbb` colors, from 1 to 21 */
export function contrastRatio(a: string, b: string): number {
    const [lighter, darker] = [luminance(a), luminance(b)].sort(
        (x, y) => y - x
    );

    return (lighter + 0.05) / (darker + 0.05);
}

/** The texts of a palette which are hard to read on their background */
export function weakPairs(
    palette: Record<ThemeColorToken, string>
): WeakPair[] {
    return TEXT_PAIRS.map(pair => ({
        ...pair,
        ratio: contrastRatio(
            palette[pair.foreground],
            palette[pair.background]
        ),
    })).filter(({ratio}) => ratio < MIN_TEXT_CONTRAST);
}
