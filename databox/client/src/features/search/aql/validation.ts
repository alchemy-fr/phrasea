import {AttributeDefinitionOrBuiltIn, AttributeType} from '@/types/api';
import {
    AQLCondition,
    AQLLogical,
    AQLOperator,
    AQLQueryAST,
    AQLValueExpr,
    isCondition,
    isField,
    isLiteral,
    isLogical,
    RawType,
} from './types';
import {valueToString} from './serializer';
import {BuiltInAttribute, SCORE_BASED_ATTRIBUTES} from '../searchState';

export type DefinitionIndex = Record<string, AttributeDefinitionOrBuiltIn>;

export const rawTypeMap: Record<AttributeType, RawType> = {
    [AttributeType.Boolean]: RawType.Boolean,
    [AttributeType.Code]: RawType.String,
    [AttributeType.CollectionPath]: RawType.String,
    [AttributeType.Story]: RawType.String,
    [AttributeType.Asset]: RawType.String,
    [AttributeType.Color]: RawType.String,
    [AttributeType.DateTime]: RawType.DateTime,
    [AttributeType.Date]: RawType.Date,
    [AttributeType.Duration]: RawType.Number,
    [AttributeType.Entity]: RawType.String,
    [AttributeType.GeoPoint]: RawType.GeoPoint,
    [AttributeType.Html]: RawType.String,
    [AttributeType.Id]: RawType.Id,
    [AttributeType.Ip]: RawType.String,
    [AttributeType.Json]: RawType.String,
    [AttributeType.Keyword]: RawType.Keyword,
    [AttributeType.Number]: RawType.Number,
    [AttributeType.Privacy]: RawType.Number,
    [AttributeType.AssetStatus]: RawType.Number,
    [AttributeType.Rendition]: RawType.String,
    [AttributeType.FileSize]: RawType.Number,
    [AttributeType.FileType]: RawType.Keyword,
    [AttributeType.FileFamily]: RawType.Keyword,
    [AttributeType.Text]: RawType.String,
    [AttributeType.Textarea]: RawType.String,
    [AttributeType.User]: RawType.Id,
    [AttributeType.WebVtt]: RawType.String,
    [AttributeType.Workspace]: RawType.String,
};

/** What a validation error is about, by code */
export type AQLValidationErrorDetails =
    | {code: 'unknown_field'; params: {field: string}}
    | {
          code: 'field_type';
          params: {definition: AttributeDefinitionOrBuiltIn; rawType: RawType};
      }
    | {code: 'value_type'; params: {value: string; rawType: RawType}}
    | {code: 'score_field_combined'; params: {field: string}}
    | {
          code: 'operator';
          params: {
              definition: AttributeDefinitionOrBuiltIn;
              rawType: RawType;
              operator: AQLOperator;
          };
      };

/** The `message` is for the logs: see `getAQLErrorMessage` for the users */
export class AQLValidationError extends Error {
    name = 'AQLValidationError';

    constructor(
        message: string,
        public readonly details: AQLValidationErrorDetails
    ) {
        super(message);
    }
}

/** Operators allowed for each raw type */
export function getOperatorsForType(
    type: AttributeType | undefined
): AQLOperator[] {
    const raw = type ? rawTypeMap[type] : undefined;
    const base = [
        AQLOperator.EQ,
        AQLOperator.NEQ,
        AQLOperator.IN,
        AQLOperator.NOT_IN,
        AQLOperator.HAS_ALL_OF,
        AQLOperator.EXISTS,
        AQLOperator.MISSING,
    ];
    switch (raw) {
        case RawType.String:
            return [
                ...base,
                AQLOperator.CONTAINS,
                AQLOperator.NOT_CONTAINS,
                AQLOperator.MATCHES,
                AQLOperator.NOT_MATCHES,
                AQLOperator.STARTS_WITH,
                AQLOperator.NOT_STARTS_WITH,
                AQLOperator.ENDS_WITH,
                AQLOperator.NOT_ENDS_WITH,
            ];
        case RawType.Keyword:
            return [
                ...base,
                AQLOperator.CONTAINS,
                AQLOperator.NOT_CONTAINS,
                AQLOperator.STARTS_WITH,
                AQLOperator.NOT_STARTS_WITH,
                AQLOperator.ENDS_WITH,
                AQLOperator.NOT_ENDS_WITH,
            ];
        case RawType.Number:
        case RawType.Date:
        case RawType.DateTime:
            return [
                ...base,
                AQLOperator.GT,
                AQLOperator.GTE,
                AQLOperator.LT,
                AQLOperator.LTE,
                AQLOperator.BETWEEN,
                AQLOperator.NOT_BETWEEN,
            ];
        case RawType.GeoPoint:
            return [
                AQLOperator.WITHIN_CIRCLE,
                AQLOperator.WITHIN_RECTANGLE,
                AQLOperator.EXISTS,
                AQLOperator.MISSING,
            ];
        case RawType.Boolean:
            return [
                AQLOperator.EQ,
                AQLOperator.NEQ,
                AQLOperator.EXISTS,
                AQLOperator.MISSING,
            ];
        default:
            return Object.values(AQLOperator);
    }
}

/** Operators allowed on a field: a phrase is only compared to the images */
export function getOperatorsForField(
    definition: AttributeDefinitionOrBuiltIn | undefined
): AQLOperator[] {
    return definition?.builtIn && definition.slug === BuiltInAttribute.Visual
        ? [AQLOperator.EQ]
        : getOperatorsForType(definition?.type);
}

/** Number of right operands for an operator: a number, `true` for variadic, 0 for none */
export function getOperatorArity(operator: AQLOperator): number | true {
    switch (operator) {
        case AQLOperator.IN:
        case AQLOperator.NOT_IN:
        case AQLOperator.HAS_ALL_OF:
            return true;
        case AQLOperator.BETWEEN:
        case AQLOperator.NOT_BETWEEN:
            return 2;
        case AQLOperator.WITHIN_CIRCLE:
            return 3;
        case AQLOperator.WITHIN_RECTANGLE:
            return 4;
        case AQLOperator.EXISTS:
        case AQLOperator.MISSING:
            return 0;
        default:
            return 1;
    }
}

export type AQLOperatorArgName =
    | 'from'
    | 'to'
    | 'lat'
    | 'lng'
    | 'radius'
    | 'topLeftLat'
    | 'topLeftLng'
    | 'bottomRightLat'
    | 'bottomRightLng';

export function getOperatorArgNames(
    operator: AQLOperator
): AQLOperatorArgName[] | undefined {
    switch (operator) {
        case AQLOperator.WITHIN_CIRCLE:
            return ['lat', 'lng', 'radius'];
        case AQLOperator.WITHIN_RECTANGLE:
            return [
                'topLeftLat',
                'topLeftLng',
                'bottomRightLat',
                'bottomRightLng',
            ];
        case AQLOperator.BETWEEN:
        case AQLOperator.NOT_BETWEEN:
            return ['from', 'to'];
        default:
            return undefined;
    }
}

function resolveField(
    node: unknown,
    index: DefinitionIndex
): AttributeDefinitionOrBuiltIn | undefined {
    if (isField(node)) {
        const def = index[node.field];
        if (!def) {
            throw new AQLValidationError(
                `Field "${node.field}" does not exist`,
                {code: 'unknown_field', params: {field: node.field}}
            );
        }

        return def;
    }

    return undefined;
}

function validateValueType(
    node: AQLValueExpr | AQLValueExpr[] | undefined,
    type: RawType,
    index: DefinitionIndex
): void {
    if (node === undefined) {
        return;
    }
    if (Array.isArray(node)) {
        node.forEach(n => validateValueType(n, type, index));

        return;
    }
    if (typeof node === 'object' && node !== null) {
        if (isField(node)) {
            const def = resolveField(node, index)!;
            if (rawTypeMap[def.type] !== type) {
                throw new AQLValidationError(
                    `Field "${def.name}" is not of type ${type}`,
                    {
                        code: 'field_type',
                        params: {definition: def, rawType: type},
                    }
                );
            }
        }
        // functions / arithmetic / entities are accepted as-is

        return;
    }
    if (type === RawType.String && !isLiteral(node)) {
        throw new AQLValidationError(
            `Value ${valueToString(node)} is not of type string`,
            {
                code: 'value_type',
                params: {value: valueToString(node), rawType: type},
            }
        );
    }
    if (type === RawType.Number && typeof node !== 'number') {
        throw new AQLValidationError(
            `Value ${valueToString(node)} is not of type number`,
            {
                code: 'value_type',
                params: {value: valueToString(node), rawType: type},
            }
        );
    }
    if (
        type === RawType.Boolean &&
        typeof node !== 'boolean' &&
        node !== null
    ) {
        throw new AQLValidationError(
            `Value ${valueToString(node)} is not of type boolean`,
            {
                code: 'value_type',
                params: {value: valueToString(node), rawType: type},
            }
        );
    }
}

function validateCondition(node: AQLCondition, index: DefinitionIndex): void {
    const def = resolveField(node.leftOperand, index);
    if (!def) {
        return;
    }
    const raw = rawTypeMap[def.type];
    if (!raw) {
        return;
    }
    const op = node.operator;
    if (!getOperatorsForField(def).includes(op)) {
        throw new AQLValidationError(
            `Field "${def.name}" is of type ${raw} and cannot be used with "${op}" operator.`,
            {
                code: 'operator',
                params: {definition: def, rawType: raw, operator: op},
            }
        );
    }
    if (op !== AQLOperator.MISSING && op !== AQLOperator.EXISTS) {
        validateValueType(node.rightOperand, raw, index);
    }
}

/** The fields an expression refers to, operands and values included */
export function fieldsOf(node: unknown): string[] {
    const fields = new Set<string>();
    const visit = (n: unknown): void => {
        if (Array.isArray(n)) {
            n.forEach(visit);
        } else if (n && typeof n === 'object') {
            if (isField(n)) {
                if (n.field) {
                    fields.add(n.field);
                }

                return;
            }
            Object.values(n).forEach(visit);
        }
    };
    visit(node);

    return [...fields];
}

export function validateAST(ast: AQLQueryAST, index: DefinitionIndex): void {
    // `combined`: within AND or OR, a NOT around a single condition not counting
    const visit = (node: unknown, combined: boolean): void => {
        if (isLogical(node)) {
            node.conditions.forEach(c =>
                visit(c, combined || node.operator !== AQLLogical.NOT)
            );
        } else if (isCondition(node)) {
            if (combined) {
                assertNotScoreField(node);
            }
            validateCondition(node, index);
        }
    };
    visit(ast.expression, false);
}

/** As the API: a field ranking the assets is not combined with AND or OR */
function assertNotScoreField(node: AQLCondition): void {
    const field = isField(node.leftOperand)
        ? node.leftOperand.field
        : undefined;
    if (field && SCORE_BASED_ATTRIBUTES.includes(field)) {
        throw new AQLValidationError(
            `${field} cannot be combined with AND or OR`,
            {code: 'score_field_combined', params: {field}}
        );
    }
}
