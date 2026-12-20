import {describe, expect, it} from 'vitest';
import {createI18n} from '@/i18n';
import en from '@/i18n/locales/en.json';
import fr from '@/i18n/locales/fr.json';
import {AttributeType} from '@/types/api';
import {getAttributeTypeLabel} from './typeLabel';

const translations: Record<string, Record<string, string>> = {en, fr};

describe('getAttributeTypeLabel', () => {
    it.each(['en', 'fr'])('names every type (%s)', lng => {
        const {t} = createI18n(lng);
        const names = Object.entries(translations[lng])
            .filter(([key]) => key.startsWith('attribute.type.'))
            .map(([, name]) => name);

        expect(
            Object.values(AttributeType)
                .map(type => getAttributeTypeLabel(t, type))
                .sort()
        ).toEqual(names.sort());
    });

    it('gives a type it does not know as is', () => {
        expect(
            getAttributeTypeLabel(
                createI18n('fr').t,
                'hologram' as AttributeType
            )
        ).toBe('hologram');
    });
});
