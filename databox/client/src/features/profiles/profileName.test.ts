import {describe, expect, it} from 'vitest';
import type {TFunction} from 'i18next';
import {profileName} from './profileName';

const t = ((_key: string, defaultValue: string) =>
    defaultValue) as unknown as TFunction;

describe('profileName', () => {
    it('returns the name of the profile', () => {
        expect(profileName({name: ' Mine '}, t)).toBe('Mine');
    });

    it.each([null, undefined, '', '   '])(
        'labels a profile without name (%j)',
        name => {
            expect(profileName({name}, t)).toBe('Untitled profile');
        }
    );
});
