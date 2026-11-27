import type {Asset, AttributeDefinition} from '@/types/api';
import {isAssetEligibleForDefinition} from '@/lib/api/assets';
import {NO_LOCALE} from '@/lib/utils/locale';
import {getAttributeType} from '@/features/attributes/types/registry';

/** per asset, per definition, per locale => values */
export type ValueMap = Record<
    string,
    Record<string, Record<string, unknown[]>>
>;

export function keyOf(v: unknown): string {
    return typeof v === 'object' ? JSON.stringify(v) : String(v);
}

export type TemplateAttribute = {
    definition?: {id: string};
    definitionId?: string;
    locale?: string | null;
    value?: unknown;
};

/**
 * Pours the attribute values of a template into the batch editor values of
 * the target assets: a multiple attribute gets the missing values added, a
 * single one is replaced; the attributes absent from the template are left
 * untouched.
 */
export function applyTemplateValues(
    values: ValueMap,
    templateAttributes: TemplateAttribute[],
    {
        definitions,
        assets,
        targetIds,
    }: {
        /** The definitions editable in the batch editor */
        definitions: AttributeDefinition[];
        assets: Asset[];
        targetIds: string[];
    }
): {
    values: ValueMap;
    /** Number of (asset, definition) pairs changed */
    applied: number;
    /** Number of changed assets */
    assets: number;
    /** Number of template values whose definition cannot be edited here */
    skipped: number;
} {
    const next = structuredClone(values);
    const definitionsById = new Map(definitions.map(d => [d.id, d]));

    // A template has one row per value of a multiple attribute
    const grouped = new Map<
        string,
        {definition: AttributeDefinition; byLocale: Map<string, unknown[]>}
    >();
    let skipped = 0;
    templateAttributes.forEach(a => {
        const defId = a.definition?.id ?? a.definitionId;
        const definition = defId ? definitionsById.get(defId) : undefined;
        if (!definition || definition.canEdit === false) {
            skipped++;

            return;
        }
        const typeDef = getAttributeType(definition.type);
        const value = typeDef.normalize ? typeDef.normalize(a.value) : a.value;
        if (value === undefined || value === '') {
            return;
        }
        const locale = definition.translatable
            ? (a.locale ?? NO_LOCALE)
            : NO_LOCALE;
        const group = grouped.get(definition.id) ?? {
            definition,
            byLocale: new Map<string, unknown[]>(),
        };
        group.byLocale.set(locale, [
            ...(group.byLocale.get(locale) ?? []),
            value,
        ]);
        grouped.set(definition.id, group);
    });

    let applied = 0;
    const changedAssets = new Set<string>();
    const targets = assets.filter(a => targetIds.includes(a.id));
    grouped.forEach(({definition, byLocale}) => {
        targets.forEach(asset => {
            if (!isAssetEligibleForDefinition(asset, definition)) {
                return;
            }
            let changed = false;
            byLocale.forEach((templateValues, locale) => {
                const existing =
                    next[asset.id]?.[definition.id]?.[locale] ?? [];
                let result: unknown[];
                if (definition.multiple) {
                    const keys = new Set(existing.map(keyOf));
                    result = [...existing];
                    templateValues.forEach(v => {
                        const k = keyOf(v);
                        if (!keys.has(k)) {
                            keys.add(k);
                            result.push(v);
                        }
                    });
                } else {
                    result = [templateValues[templateValues.length - 1]];
                }
                if (
                    result.length === existing.length &&
                    result.every((v, i) => keyOf(v) === keyOf(existing[i]))
                ) {
                    return;
                }
                next[asset.id] ??= {};
                next[asset.id][definition.id] ??= {};
                next[asset.id][definition.id][locale] = result;
                changed = true;
            });
            if (changed) {
                applied++;
                changedAssets.add(asset.id);
            }
        });
    });

    return {values: next, applied, assets: changedAssets.size, skipped};
}
