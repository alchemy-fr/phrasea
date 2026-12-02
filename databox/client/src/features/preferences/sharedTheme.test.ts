import {describe, expect, it} from 'vitest';
import {resolveSharedThemeChoice} from './sharedTheme';

describe('resolveSharedThemeChoice', () => {
    it('keeps the shared choice and saves it in the preference', () => {
        expect(resolveSharedThemeChoice('dark', 'light')).toEqual({
            persist: 'dark',
        });
        expect(resolveSharedThemeChoice('ocean', undefined)).toEqual({
            persist: 'ocean',
        });
        expect(resolveSharedThemeChoice('default', 'mono')).toEqual({
            persist: 'default',
        });
    });

    it('applies the preference in a browser without shared choice', () => {
        expect(resolveSharedThemeChoice(undefined, 'dark')).toEqual({
            apply: 'dark',
        });
    });

    it('does nothing when they agree or when there is no choice at all', () => {
        expect(resolveSharedThemeChoice('mono', 'mono')).toEqual({});
        expect(resolveSharedThemeChoice(undefined, undefined)).toEqual({});
    });
});
