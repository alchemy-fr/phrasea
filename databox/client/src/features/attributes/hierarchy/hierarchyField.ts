import {type AttributeDefinitionOrBuiltIn, AttributeType} from '@/types/api';

/**
 * An entity field whose values are picked in a hierarchy: its list is one.
 * Depth bounds only restrict the levels of such a list: they tell it when the
 * list is not embedded in the definition.
 */
export function isHierarchyEntityField(
    definition: AttributeDefinitionOrBuiltIn
): boolean {
    if (definition.builtIn || definition.type !== AttributeType.Entity) {
        return false;
    }

    if (typeof definition.entityList === 'object') {
        return !!definition.entityList?.isHierarchy;
    }

    return hasHierarchyDepthBounds(definition);
}

/** The field only accepts some levels of its list hierarchy */
export function hasHierarchyDepthBounds(
    definition: AttributeDefinitionOrBuiltIn
): boolean {
    return (
        !definition.builtIn &&
        (definition.entityHierarchyDepthMin != null ||
            definition.entityHierarchyDepthMax != null)
    );
}
