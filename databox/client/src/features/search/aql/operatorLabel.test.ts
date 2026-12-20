import {describe, expect, it} from 'vitest';
import {createI18n} from '@/i18n';
import {
    getLogicalLabel,
    getOperatorArgLabel,
    getOperatorLabel,
} from './operatorLabel';
import {AQLLogical, AQLOperator, RawType} from './types';
import {getOperatorArgNames} from './validation';

const t = ((_key: string, defaultValue: string) =>
    defaultValue) as unknown as Parameters<typeof getOperatorLabel>[0];

describe('getOperatorLabel', () => {
    it('uses words for text fields', () => {
        expect(getOperatorLabel(t, AQLOperator.EQ, RawType.String)).toBe('Is');
        expect(getOperatorLabel(t, AQLOperator.IN, RawType.String)).toBe(
            'Is any of'
        );
        expect(getOperatorLabel(t, AQLOperator.MISSING, RawType.String)).toBe(
            'Is empty'
        );
    });

    it('uses symbols for numbers', () => {
        expect(getOperatorLabel(t, AQLOperator.EQ, RawType.Number)).toBe('=');
        expect(getOperatorLabel(t, AQLOperator.NEQ, RawType.Number)).toBe('≠');
        expect(getOperatorLabel(t, AQLOperator.LTE, RawType.Number)).toBe('≤');
    });

    it('uses dates vocabulary', () => {
        expect(getOperatorLabel(t, AQLOperator.LT, RawType.Date)).toBe(
            'Is before'
        );
        expect(getOperatorLabel(t, AQLOperator.GTE, RawType.DateTime)).toBe(
            'Is on or after'
        );
        expect(getOperatorLabel(t, AQLOperator.BETWEEN, RawType.Date)).toBe(
            'Is within'
        );
    });
});

describe('getLogicalLabel', () => {
    const labels = (lng: string) =>
        [AQLLogical.AND, AQLLogical.OR, AQLLogical.NOT].map(operator =>
            getLogicalLabel(createI18n(lng).t, operator)
        );

    it('translates the keywords', () => {
        expect(labels('en')).toEqual(['AND', 'OR', 'NOT']);
        expect(labels('fr')).toEqual(['ET', 'OU', 'NON']);
    });
});

describe('getOperatorArgLabel', () => {
    const labels = (lng: string, operator: AQLOperator) =>
        getOperatorArgNames(operator)!.map(name =>
            getOperatorArgLabel(createI18n(lng).t, name)
        );

    it('names the arguments of the operators', () => {
        expect(labels('en', AQLOperator.BETWEEN)).toEqual(['From', 'To']);
        expect(labels('fr', AQLOperator.BETWEEN)).toEqual(['De', 'À']);
        expect(labels('fr', AQLOperator.WITHIN_CIRCLE)).toEqual([
            'Latitude',
            'Longitude',
            'Rayon',
        ]);
        expect(labels('fr', AQLOperator.WITHIN_RECTANGLE)).toEqual([
            'Latitude haut gauche',
            'Longitude haut gauche',
            'Latitude bas droite',
            'Longitude bas droite',
        ]);
    });
});
