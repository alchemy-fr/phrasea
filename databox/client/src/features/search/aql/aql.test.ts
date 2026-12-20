import {describe, expect, it} from 'vitest';
import {parseAQL, AQLSyntaxError} from './parser';
import {astToString, ConditionBuilder} from './serializer';
import {AQLLogical, AQLOperator} from './types';
import {getOperatorsForField, validateAST} from './validation';
import {AttributeType, type BuiltInAttribute} from '@/types/api';

function roundTrip(query: string): string {
    return astToString(parseAQL(query, true));
}

describe('AQL parser', () => {
    it('parses a simple equality', () => {
        const ast = parseAQL('title = "Hello"', true)!;
        expect(ast.expression).toEqual({
            leftOperand: {field: 'title'},
            operator: AQLOperator.EQ,
            rightOperand: {literal: 'Hello'},
        });
    });

    it('parses built-in fields, booleans, null and numbers', () => {
        expect(roundTrip('@deleted IS true')).toBe('@deleted IS true');
        expect(roundTrip('flag IS NOT false')).toBe('flag IS NOT false');
        expect(roundTrip('value IS null')).toBe('value IS null');
        expect(roundTrip('@size > 1024')).toBe('@size > 1024');
        expect(roundTrip('price <= 10.5')).toBe('price <= 10.5');
    });

    it('parses AND / OR / NOT with precedence', () => {
        const ast = parseAQL('a = 1 OR b = 2 AND c = 3', true)!;
        expect(ast.expression).toMatchObject({
            operator: AQLLogical.OR,
            conditions: [
                {operator: AQLOperator.EQ},
                {operator: AQLLogical.AND},
            ],
        });
        expect(roundTrip('(a IS 1 OR b IS 2) AND c IS 3')).toBe(
            '(a IS 1 OR b IS 2) AND c IS 3'
        );
        expect(roundTrip('NOT a IS 1')).toBe('NOT a IS 1');
    });

    it('parses IS ANY OF, IS NONE OF, HAS ALL OF, BETWEEN, IS [NOT] EMPTY', () => {
        expect(roundTrip('keyword IS ANY OF ("a", "b")')).toBe(
            'keyword IS ANY OF ("a", "b")'
        );
        expect(roundTrip('keyword IS NONE OF ("a")')).toBe(
            'keyword IS NONE OF ("a")'
        );
        expect(roundTrip('keyword HAS ALL OF ("a", "b")')).toBe(
            'keyword HAS ALL OF ("a", "b")'
        );
        expect(roundTrip('@createdAt BETWEEN "2020" AND "2021"')).toBe(
            '@createdAt BETWEEN "2020" AND "2021"'
        );
        expect(roundTrip('x NOT BETWEEN 1 AND 2')).toBe(
            'x NOT BETWEEN 1 AND 2'
        );
        expect(roundTrip('x IS EMPTY')).toBe('x IS EMPTY');
        expect(roundTrip('x IS NOT EMPTY')).toBe('x IS NOT EMPTY');
    });

    it('parses legacy operators as aliases', () => {
        expect(roundTrip('t = "a"')).toBe('t IS "a"');
        expect(roundTrip('t != "a"')).toBe('t IS NOT "a"');
        expect(roundTrip('keyword IN ("a", "b")')).toBe(
            'keyword IS ANY OF ("a", "b")'
        );
        expect(roundTrip('keyword HAS ANY OF ("a")')).toBe(
            'keyword IS ANY OF ("a")'
        );
        expect(roundTrip('keyword NOT IN ("a")')).toBe(
            'keyword IS NONE OF ("a")'
        );
        expect(roundTrip('keyword HAS NONE OF ("a")')).toBe(
            'keyword IS NONE OF ("a")'
        );
        expect(roundTrip('x IS MISSING')).toBe('x IS EMPTY');
        expect(roundTrip('x EXISTS')).toBe('x IS NOT EMPTY');
        expect(roundTrip('t is not other')).toBe('t IS NOT other');
    });

    it('parses text operators', () => {
        expect(roundTrip('t CONTAINS "a"')).toBe('t CONTAINS "a"');
        expect(roundTrip('t DOES NOT CONTAIN "a"')).toBe(
            't DOES NOT CONTAIN "a"'
        );
        expect(roundTrip('t MATCHES "a"')).toBe('t MATCHES "a"');
        expect(roundTrip('t DOES NOT MATCH "a"')).toBe('t DOES NOT MATCH "a"');
        expect(roundTrip('t STARTS WITH "a"')).toBe('t STARTS WITH "a"');
        expect(roundTrip('t DOES NOT START WITH "a"')).toBe(
            't DOES NOT START WITH "a"'
        );
        expect(roundTrip('t ENDS WITH "a"')).toBe('t ENDS WITH "a"');
        expect(roundTrip('t DOES NOT END WITH "a"')).toBe(
            't DOES NOT END WITH "a"'
        );
    });

    it('parses geo operators', () => {
        expect(roundTrip('loc WITHIN CIRCLE(48.8, 2.3, 1000)')).toBe(
            'loc WITHIN CIRCLE (48.8, 2.3, 1000)'
        );
        expect(roundTrip('loc WITHIN RECTANGLE(1, 2, 3, 4)')).toBe(
            'loc WITHIN RECTANGLE (1, 2, 3, 4)'
        );
    });

    it('parses negative numbers', () => {
        expect(roundTrip('loc WITHIN CIRCLE(-33.86, -70.65, "1km")')).toBe(
            'loc WITHIN CIRCLE (-33.86, -70.65, "1km")'
        );
        expect(parseAQL('n = -3', true)!.expression).toMatchObject({
            rightOperand: -3,
        });
        expect(parseAQL('n = 5 - -3', true)!.expression).toMatchObject({
            rightOperand: {operator: '-', leftOperand: 5, rightOperand: -3},
        });
        expect(parseAQL('n = 3-2', true)!.expression).toMatchObject({
            rightOperand: {operator: '-', leftOperand: 3, rightOperand: 2},
        });
        expect(
            parseAQL('t BETWEEN -10 AND -1', true)!.expression
        ).toMatchObject({operator: 'BETWEEN', rightOperand: [-10, -1]});
        expect(parseAQL('t IS -3', true)!.expression).toMatchObject({
            rightOperand: -3,
        });
        expect(parseAQL('n = - 3', false)).toBeUndefined();
    });

    it('parses functions and arithmetic', () => {
        expect(roundTrip('@createdAt > NOW() - 86400')).toBe(
            '@createdAt > NOW() - 86400'
        );
        expect(roundTrip('x IS (1 + 2) * 3')).toBe('x IS (1 + 2) * 3');
        expect(roundTrip('x IS DATE("2020-01-01", 1)')).toBe(
            'x IS DATE("2020-01-01", 1)'
        );
    });

    it('handles escaped quotes and single quotes', () => {
        expect(parseAQL('t = "a \\"b\\" c"', true)!.expression).toMatchObject({
            rightOperand: {literal: 'a "b" c'},
        });
        expect(roundTrip("t = 'abc'")).toBe('t IS "abc"');
    });

    it('parses entity references', () => {
        const ast = parseAQL('keyword = @<123:My keyword>', true)!;
        expect(ast.expression).toMatchObject({
            rightOperand: {type: 'entity', id: '123', label: 'My keyword'},
        });
        expect(astToString(ast)).toBe('keyword IS @<123:My keyword>');
    });

    it('rejects invalid input', () => {
        expect(() => parseAQL('title =', true)).toThrow(AQLSyntaxError);
        expect(() => parseAQL('= 1', true)).toThrow(AQLSyntaxError);
        expect(() => parseAQL('a = "unterminated', true)).toThrow(
            AQLSyntaxError
        );
        expect(parseAQL('a = ')).toBeUndefined();
        expect(() => parseAQL('a IS ANY OF "x"', true)).toThrow(AQLSyntaxError);
        expect(() => parseAQL('a HAS ALL OF', true)).toThrow(AQLSyntaxError);
        expect(() => parseAQL('a IS', true)).toThrow(AQLSyntaxError);
    });
});

describe('operators of a field', () => {
    const builtIn = (slug: string) =>
        ({
            id: slug,
            slug,
            name: slug,
            type: AttributeType.Keyword,
            builtIn: true,
        }) as unknown as BuiltInAttribute;

    it('only compares a phrase to the images', () => {
        const index = {'@visual': builtIn('@visual')};
        expect(getOperatorsForField(index['@visual'])).toEqual([
            AQLOperator.EQ,
        ]);
        expect(() =>
            validateAST(parseAQL('@visual = "a cat"', true)!, index)
        ).not.toThrow();
        expect(() =>
            validateAST(parseAQL('@visual CONTAINS "a cat"', true)!, index)
        ).toThrow();
    });

    it('depends on the type of the other fields', () => {
        expect(getOperatorsForField(builtIn('@extension'))).toContain(
            AQLOperator.CONTAINS
        );
    });
});

describe('ConditionBuilder', () => {
    it('reads values back from a query', () => {
        const b = ConditionBuilder.fromQuery(
            'keyword',
            parseAQL('keyword IN ("a", "b") OR keyword IS MISSING')
        );
        expect(b.getValues()).toEqual(['a', 'b']);
        expect(b.includeMissing).toBe(true);
        expect(b.toggleValue('a').toString()).toBe(
            'keyword IS "b" OR keyword IS EMPTY'
        );
    });

    it('serializes numbers and booleans', () => {
        expect(new ConditionBuilder('@privacy', [1, 2]).toString()).toBe(
            '@privacy IS ANY OF (1, 2)'
        );
        expect(new ConditionBuilder('flag', [true]).toString()).toBe(
            'flag IS true'
        );
    });
});
