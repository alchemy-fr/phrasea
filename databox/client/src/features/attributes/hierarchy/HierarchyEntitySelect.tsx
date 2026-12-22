'use client';

import {useCallback, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {
    useInfiniteQuery,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query';
import {
    ArrowLeftIcon,
    CheckIcon,
    ChevronRightIcon,
    ChevronsUpDownIcon,
    PlusIcon,
} from 'lucide-react';
import {EntityName, type AttributeEntity} from '@/types/api';
import {
    getAttributeEntities,
    loadAttributeEntity,
    postAttributeEntity,
} from '@/lib/api/metadata';
import {iri} from '@/lib/utils/iri';
import {entityOption} from '@/components/form/selects';
import {entityLabel} from '@/features/attributes/types/registry';
import {Button} from '@alchemy/ui/ui/button';
import {useFieldAria} from '@alchemy/ui/ui/field-row';
import {Popover, PopoverContent, PopoverTrigger} from '@alchemy/ui/ui/overlays';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@alchemy/ui/ui/command';
import {Spinner} from '@alchemy/ui/ui/loader';
import {useDebouncedValue} from '@alchemy/ui/hooks/useDebouncedValue';
import {useInfiniteScroll} from '@alchemy/ui/hooks/useInfiniteScroll';
import {cn} from '@alchemy/ui/utils/cn';

type Props = {
    'listId': string | undefined;
    /** The search only lists the entities this attribute definition accepts */
    'definitionId'?: string;
    /** Depths of the selectable entities, bounds included (null: open bound) */
    'depthMin'?: number | null;
    'depthMax'?: number | null;
    /**
     * A typed value can be added to the list, under the level being browsed
     * (the list accepts new values from attribute fields)
     */
    'allowNewValues'?: boolean;
    'value': string | undefined;
    'onChange': (value: string | undefined, entity?: AttributeEntity) => void;
    'disabled'?: boolean;
    'id'?: string;
    'placeholder'?: string;
    'aria-label'?: string;
};

/** An entity opened while browsing: its children are listed */
type Level = {id: string; label: string};

/**
 * Picks an entity of a hierarchical list: without search, the levels of the
 * hierarchy are browsed one at a time, as a flat list; with a search, all the
 * matches are listed in the order of the hierarchy. The whole hierarchy can be
 * browsed: the values out of the accepted depths, and the placeholders, are
 * greyed out and only their arrow opens their level.
 */
export function HierarchyEntitySelect({
    listId,
    definitionId,
    depthMin,
    depthMax,
    allowNewValues,
    value,
    onChange,
    disabled,
    id,
    placeholder,
    'aria-label': ariaLabel,
}: Props) {
    const {t} = useTranslation();
    const aria = useFieldAria({id, placeholder, 'aria-label': ariaLabel});
    const queryClient = useQueryClient();
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [creating, setCreating] = useState(false);
    const query = useDebouncedValue(search, 250).trim();
    // The opened entities, from the top; undefined: the level of the value
    const [browsed, setBrowsed] = useState<Level[]>();
    const listRef = useRef<HTMLDivElement>(null);
    // The value is scrolled to once per opening
    const revealRef = useRef(false);
    const revealValue = useCallback((el: HTMLDivElement | null) => {
        if (el && revealRef.current) {
            revealRef.current = false;
            el.scrollIntoView({block: 'nearest'});
        }
    }, []);

    const selected = useQuery({
        queryKey: ['attribute-entities', 'item', value],
        queryFn: () => loadAttributeEntity(value!),
        enabled: !!value,
        staleTime: 30_000,
    });
    // The levels down to the value (placeholders included), to open on it
    const ancestorIds = selected.data?.ancestorIds;
    const valueLevels = useQuery({
        queryKey: ['attribute-entities', 'ancestors', value, ancestorIds],
        queryFn: async (): Promise<Level[]> =>
            (
                await Promise.all(
                    [...(ancestorIds ?? [])].reverse().map(loadAttributeEntity)
                )
            ).map(e => ({id: e.id, label: entityLabel(e)})),
        enabled: !!selected.data,
        staleTime: 30_000,
    });
    const levels: Level[] | undefined =
        browsed ??
        // The top level when the value cannot be placed
        (value && !selected.isError && !valueLevels.isError
            ? valueLevels.data
            : []);
    const parent = levels?.[levels.length - 1];

    const pages = useInfiniteQuery({
        queryKey: [
            'attribute-entities',
            listId,
            'hierarchy-select',
            query ? {query, definitionId} : {parent: parent?.id ?? null},
        ],
        queryFn: ({pageParam}) =>
            getAttributeEntities(
                query
                    ? {
                          list: listId,
                          definition: definitionId,
                          query,
                          order: {hierarchy: 'asc'},
                          url: pageParam,
                      }
                    : {
                          list: listId,
                          ...(parent ? {parent: parent.id} : {depth: 0}),
                          order: {position: 'asc', value: 'asc'},
                          url: pageParam,
                      }
            ),
        initialPageParam: undefined as string | undefined,
        getNextPageParam: last => last.next ?? undefined,
        enabled: open && !!listId && (!!query || !!levels),
        staleTime: 30_000,
    });
    const {hasNextPage, isFetchingNextPage, fetchNextPage} = pages;
    const entities = pages.data?.pages.flatMap(p => p.items) ?? [];
    const sentinelRef = useInfiniteScroll(
        listRef,
        () => void fetchNextPage(),
        open && !!hasNextPage && !isFetchingNextPage
    );

    const selectable = (e: AttributeEntity) =>
        !e.placeholder &&
        (depthMin == null || (e.hierarchyDepth ?? 0) >= depthMin) &&
        (depthMax == null || (e.hierarchyDepth ?? 0) <= depthMax);
    const openable = (e: AttributeEntity) => (e.childCount ?? 0) > 0;

    const select = (e: AttributeEntity) => {
        onChange(e.id === value ? undefined : e.id, e);
        setOpen(false);
        setSearch('');
    };
    const openLevel = (e: AttributeEntity) => {
        setBrowsed([...(levels ?? []), {id: e.id, label: entityLabel(e)}]);
        if (listRef.current) {
            listRef.current.scrollTop = 0;
        }
    };
    const goUp = () => setBrowsed((levels ?? []).slice(0, -1));

    // The typed value is added under the level being browsed, when the field
    // accepts its depth and the level does not hold it already
    const freeValue = search.trim();
    const freeValueDepth = levels?.length ?? 0;
    const canAddFreeValue =
        !!allowNewValues &&
        !!listId &&
        freeValue !== '' &&
        !!levels &&
        (depthMin == null || freeValueDepth >= depthMin) &&
        (depthMax == null || freeValueDepth <= depthMax) &&
        !entities.some(
            e =>
                (e.parentId ?? undefined) === parent?.id &&
                entityLabel(e).toLowerCase() === freeValue.toLowerCase()
        );
    const addFreeValue = async () => {
        if (!listId || creating) {
            return;
        }
        setCreating(true);
        try {
            // A value of that name already at the level is answered instead
            const entity = await postAttributeEntity(
                listId,
                {
                    value: freeValue,
                    ...(parent
                        ? {parent: iri(EntityName.AttributeEntity, parent.id)}
                        : {}),
                },
                {reuse: true}
            );
            await queryClient.invalidateQueries({
                queryKey: ['attribute-entities', listId],
            });
            onChange(entity.id, entity);
            setOpen(false);
            setSearch('');
        } finally {
            setCreating(false);
        }
    };

    const selectedEntity = value && selected.data ? selected.data : undefined;

    return (
        <Popover
            open={open}
            onOpenChange={o => {
                setOpen(o);
                // Each opening shows the level of the value
                if (o) {
                    setBrowsed(undefined);
                    revealRef.current = true;
                }
            }}
        >
            <PopoverTrigger asChild>
                <Button
                    id={id}
                    {...aria}
                    type="button"
                    variant="outline"
                    role="combobox"
                    disabled={disabled || !listId}
                    // Never wider than its field: the value is cut, whole in the tooltip
                    className="h-auto min-h-9 w-full max-w-full min-w-0 justify-between overflow-hidden font-normal"
                    title={
                        selectedEntity
                            ? entityOption(selectedEntity).label
                            : undefined
                    }
                >
                    <span className="flex min-w-0 flex-1 overflow-hidden text-left">
                        {selectedEntity ? (
                            <span className="flex min-w-0 flex-1 overflow-hidden">
                                {entityOption(selectedEntity).render}
                            </span>
                        ) : value ? (
                            <Spinner />
                        ) : (
                            <span className="truncate text-muted-foreground">
                                {placeholder ??
                                    t(
                                        'form.entity.placeholder',
                                        'Select a value…'
                                    )}
                            </span>
                        )}
                    </span>
                    <ChevronsUpDownIcon className="shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                className="w-[var(--radix-popover-trigger-width)] min-w-72 p-0"
                align="start"
            >
                <Command shouldFilter={false} defaultValue={value}>
                    <CommandInput
                        value={search}
                        onValueChange={setSearch}
                        onKeyDown={e => {
                            if (search) {
                                return;
                            }
                            // Back to the upper level, as the button does
                            if (
                                (e.key === 'Backspace' ||
                                    e.key === 'ArrowLeft') &&
                                parent
                            ) {
                                e.preventDefault();
                                goUp();
                            } else if (e.key === 'ArrowRight') {
                                // Opens the level of the highlighted value,
                                // as its arrow does
                                const highlighted = listRef.current
                                    ?.querySelector(
                                        '[cmdk-item][data-selected="true"]'
                                    )
                                    ?.getAttribute('data-value');
                                const entity = entities.find(
                                    en => en.id === highlighted
                                );
                                if (entity && openable(entity)) {
                                    e.preventDefault();
                                    openLevel(entity);
                                }
                            }
                        }}
                        placeholder={t('common.search', 'Search…')}
                    />
                    {!query && parent ? (
                        <div className="flex items-center gap-1 border-b px-1 py-1">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={goUp}
                                aria-label={t(
                                    'form.entity.hierarchy_up',
                                    'Upper level'
                                )}
                                title={t(
                                    'form.entity.hierarchy_up',
                                    'Upper level'
                                )}
                            >
                                <ArrowLeftIcon />
                            </Button>
                            <span
                                className="truncate text-xs text-muted-foreground"
                                data-testid="hierarchy-level"
                            >
                                {(levels ?? []).map(l => l.label).join(' / ')}
                            </span>
                        </div>
                    ) : null}
                    <CommandList ref={listRef}>
                        {pages.isLoading || (!query && !levels) ? (
                            <div className="flex justify-center py-4">
                                <Spinner />
                            </div>
                        ) : (
                            <CommandEmpty>
                                {query
                                    ? t('common.no_match', 'No match')
                                    : t(
                                          'form.entity.hierarchy_empty',
                                          'No value'
                                      )}
                            </CommandEmpty>
                        )}
                        <CommandGroup>
                            {entities.map(e => {
                                const canSelect = selectable(e);
                                const canOpen = !query && openable(e);

                                return (
                                    <CommandItem
                                        key={e.id}
                                        ref={
                                            e.id === value
                                                ? revealValue
                                                : undefined
                                        }
                                        value={e.id}
                                        // Not disabled: its arrow stays usable
                                        onSelect={() => {
                                            if (canSelect) {
                                                select(e);
                                            }
                                        }}
                                    >
                                        <CheckIcon
                                            className={cn(
                                                'size-4',
                                                e.id === value
                                                    ? 'opacity-100'
                                                    : 'opacity-0'
                                            )}
                                        />
                                        <span
                                            className={cn(
                                                'min-w-0 flex-1 truncate',
                                                // As a disabled item, its arrow excepted
                                                !canSelect && 'opacity-50'
                                            )}
                                        >
                                            {query
                                                ? entityOption(e).render
                                                : entityLabel(e)}
                                        </span>
                                        {canOpen ? (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="size-6"
                                                aria-label={t(
                                                    'form.entity.hierarchy_open',
                                                    'Show the values under {{value}}',
                                                    {value: entityLabel(e)}
                                                )}
                                                onClick={ev => {
                                                    ev.stopPropagation();
                                                    openLevel(e);
                                                }}
                                            >
                                                <ChevronRightIcon />
                                            </Button>
                                        ) : null}
                                    </CommandItem>
                                );
                            })}
                            {canAddFreeValue ? (
                                <CommandItem
                                    value={`__free_${freeValue}`}
                                    disabled={creating}
                                    onSelect={addFreeValue}
                                    data-testid="hierarchy-add-free-value"
                                >
                                    {creating ? (
                                        <Spinner />
                                    ) : (
                                        <PlusIcon className="size-4" />
                                    )}
                                    <span className="min-w-0 flex-1 truncate">
                                        {parent
                                            ? t(
                                                  'form.entity.add_free_value_under',
                                                  'Add "{{value}}" under {{parent}}',
                                                  {
                                                      value: freeValue,
                                                      parent: parent.label,
                                                  }
                                              )
                                            : t(
                                                  'form.entity.add_free_value',
                                                  'Add "{{value}}" to the top level',
                                                  {value: freeValue}
                                              )}
                                    </span>
                                </CommandItem>
                            ) : null}
                        </CommandGroup>
                        <div ref={sentinelRef} className="h-px" />
                        {isFetchingNextPage ? (
                            <div className="flex justify-center py-2">
                                <Spinner />
                            </div>
                        ) : null}
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
