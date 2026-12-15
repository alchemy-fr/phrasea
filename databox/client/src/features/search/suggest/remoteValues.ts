import {
    type AttributeEntity,
    AttributeDefinitionOrBuiltIn,
    AttributeType,
} from '@/types/api';
import {getSearchSuggestions} from '@/lib/api/assets';
import {getCollections} from '@/lib/api/collections';
import {getAttributeEntities} from '@/lib/api/metadata';
import {idFromIri} from '@/lib/utils/iri';
import {Candidate, isApiSuggestable} from './filterSuggestions';
import {isHierarchyEntityField} from '@/features/attributes/hierarchy/hierarchyField';

const LIMIT = 10;

/**
 * Values of a field fetched from the API while typing: collections, the
 * entities of an entity list, or the indexed values of an attribute.
 */
export function hasRemoteValues(
    definition: AttributeDefinitionOrBuiltIn
): boolean {
    switch (definition.type) {
        case AttributeType.CollectionPath:
            return true;
        case AttributeType.Entity:
            // A hierarchy is browsed instead (fetchHierarchyValues)
            return (
                !!entityListId(definition) &&
                !isHierarchyEntityField(definition)
            );
        default:
            return isApiSuggestable(definition);
    }
}

function entityListId(
    definition: AttributeDefinitionOrBuiltIn
): string | undefined {
    const list = definition.entityList;
    if (!list) {
        return undefined;
    }

    return typeof list === 'string' ? idFromIri(list) : list.id;
}

export async function fetchRemoteValues({
    definition,
    definitionIds,
    prefix,
    signal,
}: {
    definition: AttributeDefinitionOrBuiltIn;
    /** Ids of the definitions sharing the field's slug (one per workspace) */
    definitionIds: string[];
    prefix: string;
    signal?: AbortSignal;
}): Promise<Candidate[]> {
    const query = prefix.trim() || undefined;

    switch (definition.type) {
        case AttributeType.CollectionPath: {
            const page = await getCollections({query, limit: LIMIT});

            return page.items.map(c => ({
                value: c.id,
                label:
                    c.absoluteDisplayName ??
                    c.absoluteName ??
                    c.displayName ??
                    c.name,
            }));
        }
        case AttributeType.Entity: {
            const page = await getAttributeEntities({
                list: entityListId(definition),
                query,
            });

            return page.items
                .slice(0, LIMIT)
                .map(entity => ({value: entity.id, label: entity.value}));
        }
    }

    if (!definitionIds.length) {
        return [];
    }
    const page = await getSearchSuggestions(
        prefix.trim(),
        {definitions: definitionIds},
        signal
    );

    return page.items.map(item => ({
        value: item.name,
        label: item.name,
        hl: item.hl,
    }));
}

/**
 * Entities of a hierarchical field: the children of `parent` (the top level
 * without it) in their order, or, with a prefix, the matches in the order of
 * the hierarchy. Any level may be searched: an entity matches its descendants.
 */
export async function fetchHierarchyValues({
    definition,
    parent,
    prefix,
}: {
    definition: AttributeDefinitionOrBuiltIn;
    parent?: string;
    prefix: string;
}): Promise<AttributeEntity[]> {
    const list = entityListId(definition);
    const query = prefix.trim();
    const page = await getAttributeEntities(
        query
            ? {
                  list,
                  query,
                  placeholder: false,
                  order: {hierarchy: 'asc'},
                  limit: 50,
              }
            : {
                  list,
                  ...(parent ? {parent} : {depth: 0}),
                  order: {position: 'asc', value: 'asc'},
                  limit: 100,
              }
    );

    return page.items;
}
