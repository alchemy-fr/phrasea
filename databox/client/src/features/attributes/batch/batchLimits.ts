import type {TFunction} from 'i18next';
import type {AttributeDefinition} from '@/types/api';
import {
    enforcesLimits,
    getEntriesErrors,
    getValueLimitError,
} from '@/features/attributes/limits';
import {keyOf, type ValueMap} from './applyTemplate';

export type BatchLimitViolation = {
    definition: AttributeDefinition;
    /** The first error met: the same for most of the assets */
    message: string;
    /** Number of assets breaking a limit of the definition */
    assets: number;
};

/**
 * The limits broken by a batch edition, per definition, as the API judges
 * them: the values written (those the asset did not have), and the number of
 * values of the attributes changed, on what the asset ends up with.
 */
export function getBatchLimitViolations(
    values: ValueMap,
    remote: ValueMap,
    definitions: AttributeDefinition[],
    t: TFunction
): BatchLimitViolation[] {
    const violations: BatchLimitViolation[] = [];

    definitions.filter(enforcesLimits).forEach(definition => {
        let message: string | undefined;
        let assets = 0;
        Object.keys(values).forEach(assetId => {
            const error = getAssetLimitError(
                definition,
                values[assetId]?.[definition.id] ?? {},
                remote[assetId]?.[definition.id] ?? {},
                t
            );
            if (error) {
                message ??= error;
                assets++;
            }
        });
        if (message) {
            violations.push({definition, message, assets});
        }
    });

    return violations;
}

function getAssetLimitError(
    definition: AttributeDefinition,
    after: Record<string, unknown[]>,
    before: Record<string, unknown[]>,
    t: TFunction
): string | undefined {
    const counts: Record<string, number> = {};
    let changed = false;
    let error: string | undefined;

    new Set([...Object.keys(after), ...Object.keys(before)]).forEach(locale => {
        const values = after[locale] ?? [];
        const previous = new Set((before[locale] ?? []).map(keyOf));
        counts[locale] = values.length;
        if (
            values.length !== previous.size ||
            values.some(v => !previous.has(keyOf(v)))
        ) {
            changed = true;
        }
        values.forEach(v => {
            if (!previous.has(keyOf(v))) {
                error ??= getValueLimitError(definition, v, t);
            }
        });
    });

    if (error || !changed || !definition.multiple) {
        return error;
    }
    const entries = getEntriesErrors(definition, counts, t);

    return entries.all ?? Object.values(entries.locales)[0];
}
