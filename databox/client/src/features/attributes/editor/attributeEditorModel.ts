import type {TFunction} from 'i18next';
import type {
    AssetAnnotation,
    AssetTypeFilter,
    Attribute,
    AttributeBatchAction,
    AttributeDefinition,
} from '@/types/api';
import {AttributeBatchActionEnum} from '@/types/api';
import {NO_LOCALE} from '@/lib/utils/locale';
import {deepEquals} from '@alchemy/ui/utils/misc';
import {getAttributeType} from '@/features/attributes/types/registry';
import {
    enforcesLimits,
    getEntriesErrors,
    getValueLimitError,
    isMandatoryAtCreation,
} from '@/features/attributes/limits';

export type AttrValue = {
    /** attribute id (existing) or a temporary local id */
    id: string;
    value: unknown;
    invalid?: boolean;
    /** Shapes drawn over the asset for this value */
    annotations?: AssetAnnotation[];
};

/** definitionId -> locale -> value(s) */
export type AttributeIndex = Record<
    string,
    Record<string, AttrValue | AttrValue[] | undefined>
>;
export type DefinitionIndex = Record<string, AttributeDefinition>;

export function buildAttributeIndex(
    definitions: DefinitionIndex,
    attributes: Attribute[]
): AttributeIndex {
    const index: AttributeIndex = {};
    Object.keys(definitions).forEach(id => {
        index[id] = {};
    });
    for (const a of attributes) {
        const def = definitions[a.definition.id];
        // A suggestion is not a value of the asset
        if (!def || (a.status && a.status !== 'valid')) {
            continue;
        }
        const locale = a.locale || NO_LOCALE;
        const typeDef = getAttributeType(def.type);
        const v: AttrValue = {
            id: a.id,
            value: typeDef.denormalize ? typeDef.denormalize(a.value) : a.value,
            invalid: a.invalid ?? false,
        };
        if (a.assetAnnotations?.length) {
            v.annotations = a.assetAnnotations;
        }
        index[def.id] ??= {};
        if (def.multiple) {
            const list =
                (index[def.id][locale] as AttrValue[] | undefined) ?? [];
            list.push(v);
            index[def.id][locale] = list;
        } else {
            index[def.id][locale] = v;
        }
    }

    return index;
}

function normalizeValue(def: AttributeDefinition, value: unknown): unknown {
    const typeDef = getAttributeType(def.type);

    return typeDef.normalize ? typeDef.normalize(value) : value;
}

function isEmpty(v: unknown): boolean {
    return v === undefined || v === null || v === '';
}

function sameAnnotations(
    a: AttrValue | undefined,
    b: AttrValue | undefined
): boolean {
    return deepEquals(a?.annotations ?? [], b?.annotations ?? []);
}

/**
 * The annotations of a value as sent: omitted when there is none (the API
 * keeps the stored ones), an empty list removes the ones there were.
 */
function annotationsOf(
    v: AttrValue,
    remote: AttrValue | undefined
): Pick<AttributeBatchAction, 'annotations'> {
    if (v.annotations?.length) {
        return {annotations: v.annotations};
    }
    if (remote?.annotations?.length) {
        return {annotations: []};
    }

    return {};
}

/**
 * Computes the batch actions (set / add / delete) turning `remote` into
 * `current` for the editable definitions.
 */
export function computeBatchActions(
    current: AttributeIndex,
    definitions: DefinitionIndex,
    remote: AttributeIndex
): AttributeBatchAction[] {
    const actions: AttributeBatchAction[] = [];

    for (const defId of Object.keys(current)) {
        const def = definitions[defId];
        if (!def?.canEdit) {
            continue;
        }
        const locales = new Set([
            ...Object.keys(current[defId] ?? {}),
            ...Object.keys(remote[defId] ?? {}),
        ]);
        for (const locale of locales) {
            const curr = current[defId]?.[locale];
            const rem = remote[defId]?.[locale];
            const localeParam = locale !== NO_LOCALE ? locale : undefined;
            if (deepEquals(curr, rem)) {
                continue;
            }

            if (def.multiple) {
                const currList = (curr as AttrValue[] | undefined) ?? [];
                const remList = (rem as AttrValue[] | undefined) ?? [];
                if (
                    remList.length === 0 &&
                    !currList.some(v => v.annotations?.length)
                ) {
                    const values = currList
                        .map(v => normalizeValue(def, v.value))
                        .filter(v => !isEmpty(v));
                    if (values.length > 0) {
                        actions.push({
                            action: AttributeBatchActionEnum.Set,
                            definitionId: defId,
                            value: values,
                            locale: localeParam,
                        });
                    }
                    continue;
                }
                // Annotations belong to one value: one action per value
                for (const v of currList) {
                    const found = remList.find(r => r.id === v.id);
                    const value = normalizeValue(def, v.value);
                    if (!found) {
                        if (!isEmpty(value)) {
                            actions.push({
                                action: AttributeBatchActionEnum.Add,
                                definitionId: defId,
                                value,
                                locale: localeParam,
                                ...annotationsOf(v, undefined),
                            });
                        }
                    } else if (
                        !deepEquals(normalizeValue(def, found.value), value) ||
                        !sameAnnotations(found, v)
                    ) {
                        if (isEmpty(value)) {
                            actions.push({
                                action: AttributeBatchActionEnum.Delete,
                                definitionId: defId,
                                id: found.id,
                            });
                        } else {
                            actions.push({
                                action: AttributeBatchActionEnum.Set,
                                id: found.id,
                                definitionId: defId,
                                value,
                                locale: localeParam,
                                ...annotationsOf(v, found),
                            });
                        }
                    }
                }
                for (const r of remList) {
                    if (!currList.some(v => v.id === r.id)) {
                        actions.push({
                            action: AttributeBatchActionEnum.Delete,
                            definitionId: defId,
                            id: r.id,
                        });
                    }
                }
            } else {
                const c = curr as AttrValue | undefined;
                const r = rem as AttrValue | undefined;
                const value = c ? normalizeValue(def, c.value) : undefined;
                if (isEmpty(value)) {
                    if (r) {
                        actions.push({
                            action: AttributeBatchActionEnum.Delete,
                            definitionId: defId,
                            id: r.id,
                        });
                    }
                } else if (
                    !r ||
                    !deepEquals(normalizeValue(def, r.value), value) ||
                    !sameAnnotations(r, c)
                ) {
                    actions.push({
                        action: AttributeBatchActionEnum.Set,
                        definitionId: defId,
                        value,
                        locale: localeParam,
                        ...annotationsOf(c!, r),
                    });
                }
            }
        }
    }

    return actions;
}

/**
 * Builds "set" actions for a fresh asset (upload form) from the index.
 */
export function indexToCreateActions(
    index: AttributeIndex,
    definitions: DefinitionIndex
): AttributeBatchAction[] {
    return computeBatchActions(index, definitions, {});
}

/** The limits of a definition its values break */
export type DefinitionErrors = {
    /** On the number of values, when no language is filled */
    entries?: string;
    /** locale → error on its number of values */
    localeEntries: Record<string, string>;
    /** id of the value → error on its length or value */
    values: Record<string, string>;
};

/** definitionId → errors, for the definitions breaking a limit only */
export type AttributeErrors = Record<string, DefinitionErrors>;

function listOf(entry: AttrValue | AttrValue[] | undefined): AttrValue[] {
    return Array.isArray(entry) ? entry : entry ? [entry] : [];
}

/**
 * The values the API would read, in the order of the editor: an empty one is
 * no value.
 */
function filledValues(
    def: AttributeDefinition,
    entry: AttrValue | AttrValue[] | undefined
): {id: string; value: unknown}[] {
    return listOf(entry)
        .map(v => {
            const value = normalizeValue(def, v.value);

            return {
                id: v.id,
                value: typeof value === 'string' ? value.trim() : value,
            };
        })
        .filter(v => !isEmpty(v.value));
}

/**
 * The limits of the definitions the values of the editor break, as the API
 * judges them. Editing an asset (`remote` holds its values) only checks what
 * changed: the values written, and the number of values of the attributes
 * touched. Creating one checks every value, and the attributes a minimum
 * number of values makes mandatory.
 */
export function getAttributeErrors(
    current: AttributeIndex,
    definitions: DefinitionIndex,
    t: TFunction,
    {remote, target}: {remote?: AttributeIndex; target: AssetTypeFilter}
): AttributeErrors {
    const result: AttributeErrors = {};

    for (const def of Object.values(definitions)) {
        if (
            !def.canEdit ||
            !def.editable ||
            !def.editableInGui ||
            !enforcesLimits(def) ||
            (target && def.target && (def.target & target) === 0)
        ) {
            continue;
        }

        const errors: DefinitionErrors = {localeEntries: {}, values: {}};
        const counts: Record<string, number> = {};
        let touched = !remote;
        const locales = new Set([
            ...Object.keys(current[def.id] ?? {}),
            ...Object.keys(remote?.[def.id] ?? {}),
        ]);
        for (const locale of locales) {
            const values = filledValues(def, current[def.id]?.[locale]);
            const before = filledValues(def, remote?.[def.id]?.[locale]);
            counts[locale] = values.length;
            if (!deepEquals(values, before)) {
                touched = true;
            }
            for (const v of values) {
                const previous = before.find(b => b.id === v.id);
                if (previous && deepEquals(previous.value, v.value)) {
                    continue;
                }
                const error = getValueLimitError(def, v.value, t);
                if (error) {
                    errors.values[v.id] = error;
                }
            }
        }

        if (def.multiple && touched) {
            const entries = getEntriesErrors(
                def,
                counts,
                t,
                !!remote || isMandatoryAtCreation(def, target)
            );
            errors.entries = entries.all;
            errors.localeEntries = entries.locales;
        }

        if (
            errors.entries ||
            Object.keys(errors.localeEntries).length > 0 ||
            Object.keys(errors.values).length > 0
        ) {
            result[def.id] = errors;
        }
    }

    return result;
}
