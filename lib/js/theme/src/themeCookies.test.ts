import {afterEach, describe, expect, it} from 'vitest';
import {
    APPEARANCE_COOKIE,
    dropHostThemeCookies,
    readThemeCookies,
    THEME_COOKIE,
    writeThemeCookie,
} from './themeCookies';

function clearCookies() {
    for (const part of document.cookie.split(';')) {
        const name = part.split('=')[0].trim();
        if (name) {
            document.cookie = `${name}=; path=/; max-age=0`;
        }
    }
}

describe('theme cookies', () => {
    afterEach(() => {
        delete (document as {cookie?: string}).cookie;
        clearCookies();
    });

    it('reads the shared choices', () => {
        expect(
            readThemeCookies(
                'a=1; phrasea_appearance=dark;phrasea_theme=ocean; b'
            )
        ).toEqual({appearance: 'dark', theme: 'ocean'});
        expect(
            readThemeCookies('phrasea_theme=default; phrasea_theme2=mono')
        ).toEqual({theme: 'default'});
        expect(readThemeCookies('phrasea_theme=custom')).toEqual({
            theme: 'custom',
        });
        expect(readThemeCookies('')).toEqual({});
    });

    it('leaves out the invalid values', () => {
        expect(
            readThemeCookies('phrasea_appearance=sepia; phrasea_theme=midnight')
        ).toEqual({});
        expect(readThemeCookies('phrasea_appearance=; phrasea_theme=')).toEqual(
            {}
        );
    });

    it('writes a cookie that the current page reads back', () => {
        writeThemeCookie(APPEARANCE_COOKIE, 'light');
        writeThemeCookie(THEME_COOKIE, 'mono');
        expect(readThemeCookies()).toEqual({
            appearance: 'light',
            theme: 'mono',
        });
    });

    function recordWrites(): string[] {
        const written: string[] = [];
        Object.defineProperty(document, 'cookie', {
            configurable: true,
            get: () => '',
            set: (value: string) => written.push(value),
        });

        return written;
    }

    it('sets the cookie on the given parent domain, for a year', () => {
        const written = recordWrites();
        writeThemeCookie(THEME_COOKIE, 'ocean', 'phrasea.local');
        writeThemeCookie(THEME_COOKIE, 'mono');
        expect(written).toEqual([
            'phrasea_theme=; path=/; max-age=0',
            'phrasea_theme=ocean; path=/; max-age=31536000; samesite=lax; domain=phrasea.local',
            'phrasea_theme=mono; path=/; max-age=31536000; samesite=lax',
        ]);
    });

    it('expires the choices limited to the current host', () => {
        const written = recordWrites();
        dropHostThemeCookies();
        expect(written).toEqual([
            'phrasea_appearance=; path=/; max-age=0',
            'phrasea_theme=; path=/; max-age=0',
        ]);
    });

    it('removes them from the cookies of the page', () => {
        document.cookie = 'phrasea_theme=mono; path=/';
        document.cookie = 'phrasea_appearance=dark; path=/';
        dropHostThemeCookies();
        expect(readThemeCookies()).toEqual({});
    });
});
