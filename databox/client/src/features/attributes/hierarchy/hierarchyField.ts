import {type AttributeDefinitionOrBuiltIn, AttributeType} from '@/types/api';

/**
 * An entity field whose values are picked in a hierarchy: its list is one.
 */
export function isHierarchyEntityField(
    definition: AttributeDefinitionOrBuiltIn
): boolean {
    if (definition.builtIn || definition.type !== AttributeType.Entity) {
        return false;
    }

    return (
        typeof definition.entityList === 'object' &&
        !!definition.entityList?.isHierarchy
    );
}
