import type {ThemeMode} from './presets';

const COMMENT_RE = /\/\*[\s\S]*?\*\//g;

const PRESET_ID_RE = /^[a-z0-9-]+$/;

/**
 * The custom properties a preset of styles/themes.css declares for a mode:
 * its light palette and its style under `[data-theme='<id>']`, its dark
 * palette under `.dark[data-theme='<id>']`. The palettes are only written
 * there: this reads them for the pages that do not load that stylesheet.
 * Null when it has no such block.
 */
export function presetCssVars(
    themesCss: string,
    id: string,
    mode: ThemeMode
): Record<string, string> | null {
    if (!PRESET_ID_RE.test(id)) {
        return null;
    }
    const selector = `${mode === 'dark' ? '\\.dark' : ''}\\[data-theme=(['"])${id}\\1\\]`;
    // A light block is not preceded by `.dark`
    const match = themesCss
        .replace(COMMENT_RE, '')
        .match(new RegExp(`(?:^|[\\s},])${selector}\\s*\\{([^}]*)\\}`));
    if (!match) {
        return null;
    }

    const vars: Record<string, string> = {};
    for (const declaration of match[2].split(';')) {
        const colon = declaration.indexOf(':');
        if (colon === -1) {
            continue;
        }
        const name = declaration.slice(0, colon).trim();
        const value = declaration
            .slice(colon + 1)
            .replace(/\s+/g, ' ')
            .trim();
        if (name.startsWith('--') && value) {
            vars[name] = value;
        }
    }

    return vars;
}
