import {type AttributeDefinitionOrBuiltIn, AttributeType} from '@/types/api';

/**
 * An entity field whose values are picked in a hierarchy: bound to depths of
 * its list, or to a hierarchical list.
 */
export function isHierarchyEntityField(
    definition: AttributeDefinitionOrBuiltIn
): boolean {
    if (definition.builtIn || definition.type !== AttributeType.Entity) {
        return false;
    }

    return (
        definition.entityHierarchyDepthMin != null ||
        definition.entityHierarchyDepthMax != null ||
        (typeof definition.entityList === 'object' &&
            !!definition.entityList?.isHierarchy)
    );
}
