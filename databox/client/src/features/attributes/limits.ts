import type {TFunction} from 'i18next';
import {
    AssetTypeFilter,
    type AttributeDefinition,
    AttributeType,
} from '@/types/api';

/**
 * Types bounded by the length of their value
 * (AttributeTypeInterface::supportsLengthLimits() of the API).
 */
export const lengthLimitTypes: string[] = [
    AttributeType.Text,
    AttributeType.Textarea,
    AttributeType.Keyword,
];

/**
 * Types bounded by their value
 * (AttributeTypeInterface::supportsValueLimits() of the API).
 */
export const valueLimitTypes: string[] = [
    AttributeType.Number,
    AttributeType.Duration,
    AttributeType.FileSize,
];

export function supportsLengthLimits(type: string): boolean {
    return lengthLimitTypes.includes(type);
}

export function supportsValueLimits(type: string): boolean {
    return valueLimitTypes.includes(type);
}

export type AttributeLimits = Pick<
    AttributeDefinition,
    | 'minLength'
    | 'maxLength'
    | 'minValue'
    | 'maxValue'
    | 'minEntries'
    | 'maxEntries'
>;

export const limitFields = [
    'minLength',
    'maxLength',
    'minValue',
    'maxValue',
    'minEntries',
    'maxEntries',
] as const satisfies readonly (keyof AttributeLimits)[];

type LimitedDefinition = Pick<AttributeDefinition, 'type' | 'multiple'> &
    AttributeLimits;

/**
 * The limits a definition of this type applies: the API clears the other ones.
 */
export function effectiveLimits(
    d: LimitedDefinition
): Required<AttributeLimits> {
    const length = supportsLengthLimits(d.type);
    const value = supportsValueLimits(d.type);

    return {
        minLength: length ? (d.minLength ?? null) : null,
        maxLength: length ? (d.maxLength ?? null) : null,
        minValue: value ? (d.minValue ?? null) : null,
        maxValue: value ? (d.maxValue ?? null) : null,
        minEntries: d.multiple ? (d.minEntries ?? null) : null,
        maxEntries: d.multiple ? (d.maxEntries ?? null) : null,
    };
}

/** "2–5", "3", "≥ 2" or "≤ 100"; empty without bound */
export function formatRange(
    min: number | null | undefined,
    max: number | null | undefined
): string {
    if (min != null && max != null) {
        return min === max ? String(min) : `${min}–${max}`;
    }

    return min != null ? `≥ ${min}` : max != null ? `≤ ${max}` : '';
}

/**
 * The limits of a definition, as a help under its field.
 */
export function getLimitsHelp(
    d: LimitedDefinition,
    t: TFunction
): string | undefined {
    const limits = effectiveLimits(d);
    const parts: string[] = [];
    const length = formatRange(limits.minLength, limits.maxLength);
    if (length) {
        parts.push(
            t('attribute.limits.help_length', 'Characters: {{range}}', {
                range: length,
            })
        );
    }
    const value = formatRange(limits.minValue, limits.maxValue);
    if (value) {
        parts.push(
            t('attribute.limits.help_value', 'Value: {{range}}', {range: value})
        );
    }
    const entries = formatRange(limits.minEntries, limits.maxEntries);
    if (entries) {
        parts.push(
            t('attribute.limits.help_entries', 'Number of values: {{range}}', {
                range: entries,
            })
        );
    }

    return parts.length > 0 ? parts.join(' · ') : undefined;
}

/**
 * Number of characters as the API counts them (mb_strlen of the trimmed
 * value): an emoji out of the basic plane is one character, not two.
 */
export function valueLength(value: string): number {
    return [...value.trim()].length;
}

/**
 * The length or value limit of the definition this value breaks, bounds
 * included. An empty value is no value: it breaks nothing.
 */
export function getValueLimitError(
    d: LimitedDefinition,
    value: unknown,
    t: TFunction
): string | undefined {
    const limits = effectiveLimits(d);

    if (supportsLengthLimits(d.type)) {
        if (typeof value !== 'string' && typeof value !== 'number') {
            return undefined;
        }
        const length = valueLength(String(value));
        if (length === 0) {
            return undefined;
        }
        if (limits.minLength !== null && length < limits.minLength) {
            return t(
                'attribute.limits.too_short',
                'This value is too short: {{count}} characters, {{min}} at least',
                {count: length, min: limits.minLength}
            );
        }
        if (limits.maxLength !== null && length > limits.maxLength) {
            return t(
                'attribute.limits.too_long',
                'This value is too long: {{count}} characters, {{max}} at most',
                {count: length, max: limits.maxLength}
            );
        }

        return undefined;
    }

    if (supportsValueLimits(d.type)) {
        const number =
            typeof value === 'number'
                ? value
                : typeof value === 'string' && value.trim() !== ''
                  ? Number(value)
                  : NaN;
        if (!Number.isFinite(number)) {
            return undefined;
        }
        if (limits.minValue !== null && number < limits.minValue) {
            return t(
                'attribute.limits.too_small',
                'This value is too small: {{min}} at least',
                {min: limits.minValue}
            );
        }
        if (limits.maxValue !== null && number > limits.maxValue) {
            return t(
                'attribute.limits.too_large',
                'This value is too large: {{max}} at most',
                {max: limits.maxValue}
            );
        }
    }

    return undefined;
}

/**
 * The limit on the number of values this count breaks, for the values of one
 * language. A count of 0 is the attribute left empty in every language:
 * a minimum makes it mandatory.
 */
export function getEntriesError(
    d: LimitedDefinition,
    count: number,
    t: TFunction
): string | undefined {
    const {minEntries, maxEntries} = effectiveLimits(d);

    if (minEntries !== null && count < minEntries) {
        return count === 0
            ? t(
                  'attribute.limits.required',
                  'This attribute is mandatory: {{count}} values at least',
                  {count: minEntries}
              )
            : t(
                  'attribute.limits.too_few',
                  'Not enough values: {{actual}}, {{min}} at least',
                  {actual: count, min: minEntries}
              );
    }
    if (maxEntries !== null && count > maxEntries) {
        return t(
            'attribute.limits.too_many',
            'Too many values: {{actual}}, {{max}} at most',
            {actual: count, max: maxEntries}
        );
    }

    return undefined;
}

/**
 * The limits on the number of values these counts by language break: with a
 * minimum, at least one language is filled, and every filled one reaches it.
 *
 * @param required whether leaving every language empty breaks the minimum
 */
export function getEntriesErrors(
    d: LimitedDefinition,
    counts: Record<string, number>,
    t: TFunction,
    required = true
): {all?: string; locales: Record<string, string>} {
    const filled = Object.entries(counts).filter(([, count]) => count > 0);
    if (filled.length === 0) {
        return {
            all: required ? getEntriesError(d, 0, t) : undefined,
            locales: {},
        };
    }
    const locales: Record<string, string> = {};
    filled.forEach(([locale, count]) => {
        const error = getEntriesError(d, count, t);
        if (error) {
            locales[locale] = error;
        }
    });

    return {locales};
}

/**
 * Whether the API judges the limits of the definition when a user writes its
 * values: an out of limits value of a definition allowing invalid values is
 * kept and flagged instead.
 */
export function enforcesLimits(
    d: Pick<AttributeDefinition, 'allowInvalid'>
): boolean {
    return !d.allowInvalid;
}

/**
 * Whether a minimum number of values makes the attribute mandatory when an
 * asset (or a story, per `target`) is created: not when the user cannot fill
 * it, nor when it is filled on its own.
 */
export function isMandatoryAtCreation(
    d: AttributeDefinition,
    target: AssetTypeFilter
): boolean {
    return (
        (effectiveLimits(d).minEntries ?? 0) >= 1 &&
        enforcesLimits(d) &&
        d.enabled !== false &&
        d.editable &&
        d.editableInGui &&
        d.canEdit &&
        (!target || !d.target || (d.target & target) !== 0) &&
        !Object.values(d.initialValues ?? {}).some(Boolean) &&
        !d.readFromMetadata?.length
    );
}
