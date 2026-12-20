import type {useTranslation} from 'react-i18next';
import {AttributeType, type AttributeDefinitionOrBuiltIn} from '@/types/api';
import {getAttributeTypeLabel} from '@/features/attributes/types/typeLabel';
import {AQLSyntaxError} from './parser';
import {AQLValidationError} from './validation';
import {getOperatorLabel} from './operatorLabel';
import {RawType} from './types';

type TFunction = ReturnType<typeof useTranslation>['t'];

const attributeTypeOfRaw: Record<RawType, AttributeType> = {
    [RawType.String]: AttributeType.Text,
    [RawType.Id]: AttributeType.Id,
    [RawType.Keyword]: AttributeType.Keyword,
    [RawType.Number]: AttributeType.Number,
    [RawType.Date]: AttributeType.Date,
    [RawType.DateTime]: AttributeType.DateTime,
    [RawType.Boolean]: AttributeType.Boolean,
    [RawType.GeoPoint]: AttributeType.GeoPoint,
};

/**
 * Message to show for an error thrown while parsing or validating a query, in
 * the language of the user. The AQL keywords it quotes are never translated.
 * Any other error gives its own message.
 */
export function getAQLErrorMessage(t: TFunction, error: unknown): string {
    if (error instanceof AQLSyntaxError) {
        return syntaxMessage(t, error);
    }
    if (error instanceof AQLValidationError) {
        return validationMessage(t, error);
    }

    return error instanceof Error ? error.message : String(error);
}

function syntaxMessage(t: TFunction, {code, params}: AQLSyntaxError): string {
    const value = params.value ?? '';

    switch (code) {
        case 'unterminated_string':
            return t(
                'aql.error.unterminated_string',
                'Unterminated text: the closing quote is missing'
            );
        case 'unterminated_entity':
            return t(
                'aql.error.unterminated_entity',
                'Unterminated entity reference: the closing ">" is missing'
            );
        case 'invalid_entity':
            return t('aql.error.invalid_entity', 'Invalid entity reference');
        case 'invalid_built_in':
            return t('aql.error.invalid_built_in', 'Invalid built-in field');
        case 'unexpected_character':
            return t(
                'aql.error.unexpected_character',
                'Unexpected character "{{value}}"',
                {value}
            );
        case 'expected':
            return t('aql.error.expected', 'Expected "{{value}}"', {value});
        case 'unexpected_token':
            return t(
                'aql.error.unexpected_token',
                'Unexpected element "{{value}}"',
                {value}
            );
        case 'unexpected_end':
            return t('aql.error.unexpected_end', 'Unexpected end of query');
        case 'expected_field':
            return t('aql.error.expected_field', 'Expected a field name');
        case 'expected_between_or_in':
            return t(
                'aql.error.expected_between_or_in',
                'Expected BETWEEN or IN after NOT'
            );
        case 'expected_circle_or_rectangle':
            return t(
                'aql.error.expected_circle_or_rectangle',
                'Expected CIRCLE or RECTANGLE after WITHIN'
            );
        case 'expected_text_operator':
            return t(
                'aql.error.expected_text_operator',
                'Expected CONTAIN, MATCH, START WITH or END WITH after DOES NOT'
            );
        case 'expected_operator':
            return t(
                'aql.error.expected_operator',
                'Expected an operator after "{{value}}"',
                {value}
            );
        case 'empty_query':
            return t('aql.error.empty_query', 'The query is empty');
    }
}

function validationMessage(
    t: TFunction,
    {details}: AQLValidationError
): string {
    switch (details.code) {
        case 'unknown_field':
            return t(
                'aql.error.unknown_field',
                'Field "{{field}}" does not exist',
                {field: details.params.field}
            );
        case 'field_type':
            return t(
                'aql.error.field_type',
                'Field "{{field}}" is not of type "{{type}}"',
                {
                    field: fieldLabel(details.params.definition),
                    type: rawTypeLabel(t, details.params.rawType),
                }
            );
        case 'value_type':
            return t(
                'aql.error.value_type',
                'Value {{value}} is not of type "{{type}}"',
                {
                    value: details.params.value,
                    type: rawTypeLabel(t, details.params.rawType),
                }
            );
        case 'score_field_combined':
            return t(
                'aql.error.score_field_combined',
                'Field "{{field}}" cannot be combined with AND or OR: add the other criteria as separate conditions',
                {field: details.params.field}
            );
        case 'operator': {
            const {definition, rawType, operator} = details.params;

            return t(
                'aql.error.operator',
                'Operator "{{operator}}" cannot be used with field "{{field}}" of type "{{type}}"',
                {
                    operator: getOperatorLabel(t, operator, rawType),
                    field: fieldLabel(definition),
                    type: getAttributeTypeLabel(t, definition.type),
                }
            );
        }
    }
}

function fieldLabel(definition: AttributeDefinitionOrBuiltIn): string {
    return definition.displayName ?? definition.name;
}

function rawTypeLabel(t: TFunction, rawType: RawType): string {
    return getAttributeTypeLabel(t, attributeTypeOfRaw[rawType]);
}
