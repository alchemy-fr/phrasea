'use client';

import {useCallback, useState} from 'react';
import {useTranslation} from 'react-i18next';
import type {AttributeEntity} from '@/types/api';
import {AttributeEntityStatus} from '@/types/api';
import {
    getAttributeEntities,
    loadAttributeEntity,
    postAttributeEntity,
} from '@/lib/api/metadata';
import {AsyncCombobox, type ComboOption} from '@alchemy/ui/form/AsyncCombobox';
import {EntityChip} from '@/components/chips';
import {entityLabel} from '@/features/attributes/types/registry';
import {useSeen} from '@/hooks/useSeen';
import type {FaceCardFace, FaceEntity} from './FaceCard';
import {ReferenceFaces} from './ReferenceFaces';

/** Reference faces shown in an option of the list */
const OPTION_REFERENCES = 3;
const OPTION_REFERENCE_SIZE = 28;

/**
 * A person of the list, with a few of its reference faces to compare the face
 * with before picking it: loaded once the option is about to be seen, not
 * for every option as soon as the list opens.
 */
function PersonOption({
    entity,
    definitionId,
}: {
    entity: AttributeEntity;
    definitionId: string;
}) {
    const [ref, seen] = useSeen<HTMLDivElement>();

    return (
        <div ref={ref} className="flex w-full min-w-0 items-center gap-2">
            <span className="min-w-0 flex-1 truncate">
                <EntityChip entity={entity} size="sm" />
            </span>
            <ReferenceFaces
                definitionId={definitionId}
                entityId={entity.id}
                limit={OPTION_REFERENCES}
                size={OPTION_REFERENCE_SIZE}
                enabled={seen}
                linked={false}
                className="shrink-0"
            />
        </div>
    );
}

function personOption(
    e: AttributeEntity,
    definitionId?: string
): ComboOption<AttributeEntity> {
    return {
        value: e.id,
        label: entityLabel(e),
        render: <EntityChip entity={e} size="sm" />,
        renderOption: definitionId ? (
            <PersonOption entity={e} definitionId={definitionId} />
        ) : undefined,
        item: e,
    };
}

export function isUnknownPerson(
    entity: FaceEntity | null | undefined
): boolean {
    return (
        !entity ||
        entity.status === AttributeEntityStatus.Pending ||
        !entity.value
    );
}

export type RunAction = <T>(action: () => Promise<T>) => Promise<T>;

/** A busy flag raised while the actions given to `run` are pending */
export function useRun(): [boolean, RunAction] {
    const [saving, setSaving] = useState(false);
    const run = useCallback(async <T,>(action: () => Promise<T>) => {
        setSaving(true);
        try {
            return await action();
        } finally {
            setSaving(false);
        }
    }, []);

    return [saving, run];
}

/**
 * The person of a face: an existing person of the list, or a typed name,
 * which names its unknown person (and so every face of that person) or else
 * creates a new person.
 */
export function FacePersonPicker<F extends FaceCardFace>({
    face,
    listId,
    definitionId,
    disabled,
    saving,
    run,
    onAssign,
    onName,
    className,
}: {
    face: F;
    /** Entity list of the persons */
    listId: string | undefined;
    /**
     * The face attribute definition: each person of the list then shows a
     * few of its reference faces
     */
    definitionId?: string;
    disabled?: boolean;
    saving: boolean;
    run: RunAction;
    /** Gives the face to a person (the entity ID, and its name when known) */
    onAssign: (face: F, entityId: string, name?: string) => Promise<void>;
    /**
     * Names the unknown person of the face (renamed and approved), and so
     * every face of that person. Without it, a new person is created.
     */
    onName?: (face: F, name: string) => Promise<AttributeEntity>;
    className?: string;
}) {
    const {t} = useTranslation();
    const unknown = isUnknownPerson(face.entity);
    const person = unknown ? undefined : face.entity?.id;

    // Only the named persons: a pending one is an unknown person, giving the
    // face to it would leave the face unnamed
    const loadPersons = useCallback(
        async (query: string) => {
            const page = await getAttributeEntities({
                list: listId,
                query: query || undefined,
                status: AttributeEntityStatus.Approved,
            });

            return page.items.map(e => personOption(e, definitionId));
        },
        [listId, definitionId]
    );
    const resolvePerson = useCallback(
        async (id: string) => personOption(await loadAttributeEntity(id)),
        []
    );

    return (
        <AsyncCombobox<AttributeEntity>
            queryKey={['attribute-entities', listId, 'approved', definitionId]}
            loadOptions={loadPersons}
            resolveValue={resolvePerson}
            value={person}
            disabled={disabled || saving || !listId}
            className={className}
            placeholder={t('faces.group_name_placeholder', 'Who is this?')}
            searchPlaceholder={t(
                'faces.person_search_placeholder',
                'Search or type a name…'
            )}
            emptyLabel={t(
                'faces.person_empty',
                'No person named yet: type a name to name this face.'
            )}
            createLabel={query =>
                t('faces.group_create', {
                    defaultValue: 'New person « {{name}} »',
                    name: query,
                })
            }
            onCreate={
                listId
                    ? async query =>
                          personOption(
                              await run(() =>
                                  unknown && face.entity && onName
                                      ? onName(face, query)
                                      : postAttributeEntity(listId, {
                                            value: query,
                                            status: AttributeEntityStatus.Approved,
                                        })
                              )
                          )
                    : undefined
            }
            onChange={(value, option) => {
                // The renamed unknown person is already the face's one
                if (value && value !== face.entity?.id) {
                    void run(() => onAssign(face, value, option?.label));
                }
            }}
        />
    );
}
