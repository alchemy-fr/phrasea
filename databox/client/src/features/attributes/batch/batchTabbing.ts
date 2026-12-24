import type {AttributeDefinition} from '@/types/api';

export type BatchTabMove = {type: 'go'; id: string} | {type: 'load-more'};

/**
 * Where Tab (Shift+Tab when `back`) leads from the current attribute of the
 * batch editor: the next attribute the user can edit, wrapping around the
 * list. From the last loaded one, the following definitions are loaded first
 * when there are more (`hasMore`). Nothing when the current attribute is not
 * one the user can edit.
 */
export function nextBatchDefinition(
    definitions: Pick<AttributeDefinition, 'id' | 'canEdit'>[],
    currentId: string | undefined,
    back: boolean,
    hasMore: boolean
): BatchTabMove | undefined {
    const list = definitions.filter(d => d.canEdit !== false);
    const index = list.findIndex(d => d.id === currentId);
    if (index < 0) {
        return undefined;
    }
    if (index === list.length - 1 && !back && hasMore) {
        return {type: 'load-more'};
    }

    return {
        type: 'go',
        id: list[(index + (back ? list.length - 1 : 1)) % list.length].id,
    };
}
