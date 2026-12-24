'use client';

import {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery} from '@tanstack/react-query';
import {
    CheckIcon,
    CheckCheckIcon,
    LayoutTemplateIcon,
    LockIcon,
    MinusIcon,
    PlusIcon,
    RedoIcon,
    SaveIcon,
    UndoIcon,
    XIcon,
    ZoomInIcon,
} from 'lucide-react';
import {toast} from 'sonner';
import type {Asset, AssetDataTemplate, AttributeDefinition} from '@/types/api';
import {AttributeBatchActionEnum, AttributeType} from '@/types/api';
import {
    attributeBatchUpdate,
    isAssetEligibleForDefinition,
    getAssetsByIds,
} from '@/lib/api/assets';
import {useAttributeDefinitionList} from '@/features/attributes/useAttributeDefinitionList';
import {useInfiniteScroll} from '@alchemy/ui/hooks/useInfiniteScroll';
import {useShortcutLabels} from '@alchemy/ui/hooks/useShortcutLabels';
import {useCloseRoute} from '@/components/modals/RouteDialog';
import {Button} from '@alchemy/ui/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
    Tooltip,
} from '@alchemy/ui/ui/overlays';
import {FullPageLoader, Spinner} from '@alchemy/ui/ui/loader';
import {
    Badge,
    EmptyState,
    Separator,
    Tabs,
    TabsList,
    TabsTrigger,
} from '@alchemy/ui/ui/misc';
import {AssetThumb} from '@/features/assets/list/AssetThumb';
import {AttributeWidget} from '@/features/attributes/widgets/AttributeWidget';
import {FilePlayer} from '@/features/assets/player/FilePlayer';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {ConfirmDialog} from '@alchemy/ui/ui/confirm';
import {useUnsavedChangesPrompt} from '@alchemy/ui/navigation/unsavedChanges';
import {useSelectAllKey} from '@/hooks/useSelectAllKey';
import {NO_LOCALE} from '@/lib/utils/locale';
import {getAttributeType} from '@/features/attributes/types/registry';
import {useFormatContext} from '@/features/attributes/AttributeValue';
import {cn} from '@alchemy/ui/utils/cn';
import {belowTopBar} from '@/components/layout/chrome';
import {TakeoverScreen} from '@/components/layout/takeoverScreens';
import {usePageTrail} from '@/components/layout/layoutStore';
import {debounce, deepEquals} from '@alchemy/ui/utils/misc';
import {Flag} from '@/components/ui/flag';
import {FilterInput} from '@/components/ui/filter-input';
import {
    type ResolvedEntity,
    useEntitiesStore,
} from '@/features/search/entitiesStore';
import {iri} from '@/lib/utils/iri';
import {Slider} from '@alchemy/ui/ui/controls';
import {thumbSizeRange, useBatchEditorLayout} from './useBatchEditorLayout';
import {AssetEvent, EventCategory, track} from '@/lib/analytics/events';
import {getAssetDataTemplates} from '@/lib/api/metadata';
import {AssetDataTemplateCombobox} from '@/features/upload/AssetDataTemplateCombobox';
import {applyTemplateValues, keyOf, type ValueMap} from './applyTemplate';
import {getBatchLimitViolations} from './batchLimits';
import {nextBatchDefinition} from './batchTabbing';
import {
    entryIn,
    hasFocusableInStop,
} from '@/features/attributes/editor/fieldTabbing';
import {FieldError, FieldHelp} from '@alchemy/ui/ui/input';
import {
    enforcesLimits,
    getLimitsHelp,
    getValueLimitError,
} from '@/features/attributes/limits';

type EditorState = {
    values: ValueMap;
    subSelection: string[];
    currentDefinition: string | undefined;
};

type ValueFormatter = (
    definition: {type: AttributeType | string},
    value: unknown
) => string;

/** IRI of the entity a relation value (entity, user...) refers to */
function entityIriOf(
    definition: {type: AttributeType | string},
    value: unknown
): string | undefined {
    const entity = getAttributeType(definition.type).entity;

    return entity && typeof value === 'string' && value
        ? iri(entity, value)
        : undefined;
}

/**
 * Relation values are edited as ids: their labels come from the entities
 * store, seeded with the loaded objects and resolved through the API
 * otherwise.
 */
function useValueFormatter(iris: string[]): ValueFormatter {
    const ctx = useFormatContext();
    const index = useEntitiesStore(s => s.index);
    const request = useEntitiesStore(s => s.request);
    useEffect(() => {
        iris.forEach(request);
    }, [iris, request]);

    return (definition, value) => {
        const typeDef = getAttributeType(definition.type);
        const entityIri = entityIriOf(definition, value);
        const entry = entityIri ? index[entityIri] : undefined;
        if (entityIri && entry === undefined) {
            return '…';
        }

        return (
            typeDef.formatString(
                typeof entry === 'object' ? entry : value,
                undefined,
                ctx
            ) || String(value)
        );
    };
}

function relationEntry(
    definition: {type: AttributeType | string},
    item: unknown
): [string, ResolvedEntity] | undefined {
    const entity = getAttributeType(definition.type).entity;
    if (entity && item && typeof item === 'object' && 'id' in item) {
        return [iri(entity, String(item.id)), item as ResolvedEntity];
    }
}

/**
 * Bulk attribute editor: applies the same edits to a sub-selection of assets
 * with per-value coverage, indeterminate states, undo / redo and a diff
 * preview before saving.
 */
export function AttributeBatchEditorRoute() {
    return (
        <TakeoverScreen>
            <AttributeBatchEditor />
        </TakeoverScreen>
    );
}

function AttributeBatchEditor() {
    const {t} = useTranslation();
    const {shortcut} = useShortcutLabels();
    const close = useCloseRoute();
    const {openModal} = useModals();
    const ids = useMemo<string[]>(() => {
        try {
            return JSON.parse(sessionStorage.getItem('dbx.batch-edit') ?? '[]');
        } catch {
            return [];
        }
    }, []);

    // The assets come with their attributes
    const assetsQuery = useQuery({
        queryKey: ['batch-edit', 'assets', ids],
        queryFn: ({signal}) => getAssetsByIds(ids, {}, signal),
        enabled: ids.length > 0,
    });
    const assets = useMemo(() => assetsQuery.data ?? [], [assetsQuery.data]);
    const workspaceId = assets[0]?.workspace.id;
    const definitionFilters = useMemo(() => ({workspaceId}), [workspaceId]);
    const definitionList = useAttributeDefinitionList(definitionFilters, {
        pageSize: 100,
        enabled: !!workspaceId,
    });
    const {hasMore: moreDefinitions, loadMore: loadMoreDefinitions} =
        definitionList;

    const definitions = useMemo<AttributeDefinition[]>(
        () => definitionList.items.filter(d => d.editable && d.editableInGui),
        [definitionList.items]
    );

    const remote = useMemo<ValueMap>(() => {
        const map: ValueMap = {};
        assets.forEach(a => {
            map[a.id] = {};
        });
        assets.forEach(a =>
            (a.attributes ?? []).forEach(attr => {
                const defId = attr.definition.id;
                const locale = attr.locale ?? NO_LOCALE;
                const typeDef = getAttributeType(attr.definition.type);
                const value = typeDef.normalize
                    ? typeDef.normalize(attr.value)
                    : attr.value;
                map[a.id][defId] ??= {};
                map[a.id][defId][locale] = [
                    ...(map[a.id][defId][locale] ?? []),
                    value,
                ];
            })
        );

        return map;
    }, [assets]);

    const storeEntities = useEntitiesStore(s => s.storeMany);
    useEffect(() => {
        const entities: Record<string, ResolvedEntity> = {};
        assets.forEach(a =>
            (a.attributes ?? []).forEach(attr => {
                const entry = relationEntry(attr.definition, attr.value);
                if (entry) {
                    entities[entry[0]] = entry[1];
                }
            })
        );
        storeEntities(entities);
    }, [assets, storeEntities]);
    const rememberItem = (definition: AttributeDefinition, item: unknown) => {
        const entry = relationEntry(definition, item);
        if (entry) {
            storeEntities({[entry[0]]: entry[1]});
        }
    };

    const [history, setHistory] = useState<{
        past: EditorState[];
        present: EditorState;
        future: EditorState[];
    }>({
        past: [],
        present: {values: {}, subSelection: [], currentDefinition: undefined},
        future: [],
    });
    const [initialized, setInitialized] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    /**
     * Set when the field of the current attribute must take the focus once
     * rendered. Undo and redo also change the current attribute, without
     * moving the focus.
     */
    const focusRequested = useRef(false);
    const focusField = useCallback(() => {
        const field =
            rootRef.current?.querySelector<HTMLElement>('[data-batch-field]');
        if (field) {
            entryIn(field)?.focus();
        }
    }, []);
    useEffect(() => {
        if (focusRequested.current && rootRef.current) {
            // Dropped when the attribute has no field to focus
            focusRequested.current = false;
            focusField();
        }
    });
    const definitionsRef = useRef<HTMLElement>(null);
    const definitionsSentinel = useInfiniteScroll(
        definitionsRef,
        definitionList.loadMore,
        // Once the column is shown
        initialized && definitionList.hasMore && !definitionList.loadingMore
    );
    useEffect(() => {
        if (
            !initialized &&
            assets.length > 0 &&
            assetsQuery.isSuccess &&
            // The first definition is the one shown
            !definitionList.loading
        ) {
            setHistory({
                past: [],
                present: {
                    values: structuredClone(remote),
                    subSelection: assets.map(a => a.id),
                    currentDefinition: definitions[1]?.id ?? definitions[0]?.id,
                },
                future: [],
            });
            focusRequested.current = true;
            setInitialized(true);
        }
    }, [
        initialized,
        assets,
        assetsQuery.isSuccess,
        definitionList.loading,
        remote,
        definitions,
    ]);

    const state = history.present;
    const relationIris = useMemo(() => {
        const iris = new Set<string>();
        definitions.forEach(def =>
            Object.values(history.present.values).forEach(byDefinition =>
                Object.values(byDefinition[def.id] ?? {}).forEach(values =>
                    values.forEach(v => {
                        const entityIri = entityIriOf(def, v);
                        if (entityIri) {
                            iris.add(entityIri);
                        }
                    })
                )
            )
        );

        return [...iris];
    }, [definitions, history.present.values]);
    const formatValue = useValueFormatter(relationIris);
    const commit = useCallback((next: Partial<EditorState>) => {
        setHistory(h => ({
            past: [...h.past.slice(-49), h.present],
            present: {...h.present, ...next},
            future: [],
        }));
    }, []);
    const undo = () =>
        setHistory(h =>
            h.past.length
                ? {
                      past: h.past.slice(0, -1),
                      present: h.past[h.past.length - 1],
                      future: [h.present, ...h.future],
                  }
                : h
        );
    const redo = () =>
        setHistory(h =>
            h.future.length
                ? {
                      past: [...h.past, h.present],
                      present: h.future[0],
                      future: h.future.slice(1),
                  }
                : h
        );

    const [locale, setLocale] = useState<string>(NO_LOCALE);
    const [rightTab, setRightTab] = useState<'values' | 'preview'>('values');
    const [previewIndex, setPreviewIndex] = useState(0);

    // Above the asset list behind the editor, which may mount after it
    useSelectAllKey(
        () => commit({subSelection: assets.map(a => a.id)}),
        true,
        1
    );

    const {layout, set: setLayout, startResize} = useBatchEditorLayout();

    /** last asset clicked without Shift: start of a Shift+click range */
    const anchorRef = useRef<string | undefined>(undefined);
    const onThumbClick = (e: React.MouseEvent, assetId: string) => {
        const additive = e.ctrlKey || e.metaKey;
        const anchorIndex = anchorRef.current
            ? assets.findIndex(a => a.id === anchorRef.current)
            : -1;
        if (e.shiftKey && anchorIndex >= 0) {
            const index = assets.findIndex(a => a.id === assetId);
            const [from, to] =
                anchorIndex <= index
                    ? [anchorIndex, index]
                    : [index, anchorIndex];
            const range = assets.slice(from, to + 1).map(a => a.id);
            commit({
                subSelection: additive
                    ? [...new Set([...state.subSelection, ...range])]
                    : range,
            });

            return;
        }
        anchorRef.current = assetId;
        if (additive) {
            commit({
                subSelection: state.subSelection.includes(assetId)
                    ? state.subSelection.filter(id => id !== assetId)
                    : [...state.subSelection, assetId],
            });
        } else {
            commit({subSelection: [assetId]});
        }
    };

    const currentDef = definitions.find(d => d.id === state.currentDefinition);
    const eligible = useMemo(
        () =>
            currentDef
                ? state.subSelection.filter(
                      id =>
                          assets.find(a => a.id === id) &&
                          isAssetEligibleForDefinition(
                              assets.find(a => a.id === id)!,
                              currentDef
                          )
                  )
                : [],
        [currentDef, state.subSelection, assets]
    );
    const locales = useMemo(
        () => [
            ...new Set(
                definitions.flatMap(d =>
                    d.translatable ? (d.locales ?? []) : []
                )
            ),
        ],
        [definitions]
    );
    const effectiveLocale = currentDef?.translatable ? locale : NO_LOCALE;

    const valuesFor = (
        assetId: string,
        defId: string,
        loc: string
    ): unknown[] => state.values[assetId]?.[defId]?.[loc] ?? [];

    /** distinct values across eligible assets with coverage */
    const distinct = useMemo(() => {
        if (!currentDef) {
            return [];
        }
        const counts = new Map<string, {value: unknown; count: number}>();
        eligible.forEach(id => {
            valuesFor(id, currentDef.id, effectiveLocale).forEach(v => {
                const k = keyOf(v);
                counts.set(k, {
                    value: v,
                    count: (counts.get(k)?.count ?? 0) + 1,
                });
            });
        });

        return [...counts.entries()]
            .map(([k, v]) => ({key: k, ...v}))
            .sort((a, b) => b.count - a.count);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [currentDef, eligible, effectiveLocale, state.values]);

    const setSingle = (value: unknown) => {
        if (!currentDef) {
            return;
        }
        const values = structuredClone(state.values);
        eligible.forEach(id => {
            values[id] ??= {};
            values[id][currentDef.id] ??= {};
            values[id][currentDef.id][effectiveLocale] =
                value === undefined || value === '' ? [] : [value];
        });
        commit({values});
    };
    const setSingleRef = useRef(setSingle);
    useEffect(() => {
        setSingleRef.current = setSingle;
    });
    /**
     * Typed value not applied yet. `setSingle` writes to the attribute and
     * the sub-selection current when it runs: the value has to be applied
     * before any of them changes.
     */
    const pendingSingle = useRef<{value: unknown} | undefined>(undefined);
    const applyPendingSingle = useCallback(() => {
        const pending = pendingSingle.current;
        pendingSingle.current = undefined;
        if (pending) {
            setSingleRef.current(pending.value);
        }
    }, []);
    const debouncedApplySingle = useMemo(
        () => debounce(applyPendingSingle, 500),
        [applyPendingSingle]
    );
    const debouncedSetSingle = useCallback(
        (value: unknown) => {
            pendingSingle.current = {value};
            debouncedApplySingle();
        },
        [debouncedApplySingle]
    );
    const flushSingle = useCallback(() => {
        debouncedApplySingle.cancel();
        applyPendingSingle();
    }, [debouncedApplySingle, applyPendingSingle]);

    const currentDefinitionId = state.currentDefinition;
    const goToDefinition = useCallback(
        (id: string) => {
            flushSingle();
            if (id === currentDefinitionId) {
                focusField();
            } else {
                focusRequested.current = true;
                commit({currentDefinition: id});
            }
        },
        [flushSingle, focusField, commit, currentDefinitionId]
    );
    // The keyboard moves through attributes the list may not show
    useEffect(() => {
        if (initialized && currentDefinitionId) {
            // No `scrollIntoView` in jsdom
            definitionsRef.current
                ?.querySelector('[aria-current="true"]')
                ?.scrollIntoView?.({block: 'nearest'});
        }
    }, [initialized, currentDefinitionId]);

    const addToAll = (value: unknown) => {
        if (!currentDef || value === undefined || value === '') {
            return;
        }
        const values = structuredClone(state.values);
        eligible.forEach(id => {
            values[id] ??= {};
            values[id][currentDef.id] ??= {};
            const list = values[id][currentDef.id][effectiveLocale] ?? [];
            if (!list.some(v => keyOf(v) === keyOf(value))) {
                values[id][currentDef.id][effectiveLocale] = [...list, value];
            }
        });
        commit({values});
    };
    const removeFromAll = (value: unknown) => {
        if (!currentDef) {
            return;
        }
        const values = structuredClone(state.values);
        eligible.forEach(id => {
            const list = values[id]?.[currentDef.id]?.[effectiveLocale];
            if (list) {
                values[id][currentDef.id][effectiveLocale] = list.filter(
                    v => keyOf(v) !== keyOf(value)
                );
            }
        });
        commit({values});
    };
    const toggleForAsset = (assetId: string, value: unknown) => {
        if (!currentDef) {
            return;
        }
        const values = structuredClone(state.values);
        values[assetId] ??= {};
        values[assetId][currentDef.id] ??= {};
        const list = values[assetId][currentDef.id][effectiveLocale] ?? [];
        const has = list.some(v => keyOf(v) === keyOf(value));
        values[assetId][currentDef.id][effectiveLocale] = has
            ? list.filter(v => keyOf(v) !== keyOf(value))
            : currentDef.multiple
              ? [...list, value]
              : [value];
        commit({values});
    };

    const dirty = !deepEquals(state.values, remote);
    useUnsavedChangesPrompt(dirty);

    // The templates of a collection are only offered when all the assets are in it
    const templateCollectionId = useMemo(() => {
        const collections = new Set(assets.map(a => a.referenceCollection?.id));

        return collections.size === 1 ? [...collections][0] : undefined;
    }, [assets]);
    // Whether there is any template to offer
    const templates = useQuery({
        queryKey: [
            'asset-data-templates',
            workspaceId,
            templateCollectionId,
            'any',
        ],
        queryFn: () =>
            getAssetDataTemplates({
                workspace: workspaceId!,
                collection: templateCollectionId,
                limit: 1,
            }),
        enabled: !!workspaceId,
    });
    const [templateOpen, setTemplateOpen] = useState(false);
    const [pendingTemplate, setPendingTemplate] = useState<AssetDataTemplate>();
    const {loadAll: loadAllDefinitions, error: definitionsError} =
        definitionList;
    const applyTemplate = (template: AssetDataTemplate) => {
        setPendingTemplate(template);
        // A template may target a definition not loaded by the scroll yet
        if (moreDefinitions) {
            void loadAllDefinitions();
        }
    };
    useEffect(() => {
        if (!pendingTemplate || (moreDefinitions && !definitionsError)) {
            return;
        }
        setPendingTemplate(undefined);
        const result = applyTemplateValues(
            state.values,
            pendingTemplate.attributes ?? [],
            {definitions, assets, targetIds: state.subSelection}
        );
        if (result.applied > 0) {
            commit({values: result.values});
            toast.success(
                t(
                    'batch_edit.template_applied',
                    'Template “{{name}}” applied to {{count}} assets',
                    {name: pendingTemplate.name, count: result.assets}
                )
            );
        } else {
            toast.info(t('batch_edit.template_nothing', 'Nothing to apply'));
        }
    }, [
        pendingTemplate,
        moreDefinitions,
        definitionsError,
        state.values,
        state.subSelection,
        definitions,
        assets,
        commit,
        t,
    ]);

    /** Diff => batch actions per asset */
    const computeActions = () => {
        const actions: {
            definition: AttributeDefinition;
            locale: string;
            action: AttributeBatchActionEnum;
            value: unknown;
            assets: string[];
        }[] = [];
        definitions.forEach(def => {
            const locs = new Set<string>();
            assets.forEach(a => {
                Object.keys(state.values[a.id]?.[def.id] ?? {}).forEach(l =>
                    locs.add(l)
                );
                Object.keys(remote[a.id]?.[def.id] ?? {}).forEach(l =>
                    locs.add(l)
                );
            });
            locs.forEach(loc => {
                const byKey = new Map<
                    string,
                    {
                        action: AttributeBatchActionEnum;
                        value: unknown;
                        assets: string[];
                    }
                >();
                assets.forEach(a => {
                    const before = remote[a.id]?.[def.id]?.[loc] ?? [];
                    const after = state.values[a.id]?.[def.id]?.[loc] ?? [];
                    if (deepEquals(before, after)) {
                        return;
                    }
                    if (def.multiple) {
                        after
                            .filter(
                                v => !before.some(b => keyOf(b) === keyOf(v))
                            )
                            .forEach(v => {
                                const k = `add:${keyOf(v)}`;
                                const e = byKey.get(k) ?? {
                                    action: AttributeBatchActionEnum.Add,
                                    value: v,
                                    assets: [],
                                };
                                e.assets.push(a.id);
                                byKey.set(k, e);
                            });
                        before
                            .filter(
                                v => !after.some(b => keyOf(b) === keyOf(v))
                            )
                            .forEach(v => {
                                const k = `del:${keyOf(v)}`;
                                const e = byKey.get(k) ?? {
                                    action: AttributeBatchActionEnum.Delete,
                                    value: v,
                                    assets: [],
                                };
                                e.assets.push(a.id);
                                byKey.set(k, e);
                            });
                    } else if (after.length === 0) {
                        const k = 'del';
                        const e = byKey.get(k) ?? {
                            action: AttributeBatchActionEnum.Delete,
                            value: undefined,
                            assets: [],
                        };
                        e.assets.push(a.id);
                        byKey.set(k, e);
                    } else {
                        const k = `set:${keyOf(after[0])}`;
                        const e = byKey.get(k) ?? {
                            action: AttributeBatchActionEnum.Set,
                            value: after[0],
                            assets: [],
                        };
                        e.assets.push(a.id);
                        byKey.set(k, e);
                    }
                });
                byKey.forEach(e =>
                    actions.push({definition: def, locale: loc, ...e})
                );
            });
        });

        return actions;
    };

    const save = async () => {
        const violations = getBatchLimitViolations(
            state.values,
            remote,
            definitions,
            t
        );
        if (violations.length > 0) {
            toast.error(
                t(
                    'batch_edit.limits_title',
                    'Some attributes are out of their limits'
                ),
                {
                    description: (
                        <ul>
                            {violations.map(v => (
                                <li key={v.definition.id}>
                                    {t(
                                        'batch_edit.limits_violation',
                                        '{{name}} ({{count}} assets): {{message}}',
                                        {
                                            name:
                                                v.definition.displayName ??
                                                v.definition.name,
                                            count: v.assets,
                                            message: v.message,
                                        }
                                    )}
                                </li>
                            ))}
                        </ul>
                    ),
                }
            );

            return;
        }

        const actions = computeActions();
        openModal(SavePreviewDialog as any, {
            actions,
            assetCount: assets.length,
            onConfirm: async () => {
                if (actions.length > 0) {
                    await attributeBatchUpdate(
                        assets.map(a => a.id),
                        actions.map(a => ({
                            action: a.action,
                            definitionId: a.definition.id,
                            value:
                                a.action === AttributeBatchActionEnum.Delete &&
                                a.definition.multiple
                                    ? a.value
                                    : a.action ===
                                        AttributeBatchActionEnum.Delete
                                      ? undefined
                                      : a.value,
                            locale:
                                a.locale !== NO_LOCALE ? a.locale : undefined,
                            assets: a.assets,
                        })),
                        workspaceId
                    );
                }
                track(EventCategory.Asset, AssetEvent.BatchEdit, {
                    value: assets.length,
                });
                toast.success(t('batch_edit.saved', 'Attributes updated'));
                await assetsQuery.refetch();
                setInitialized(false);
            },
        });
    };

    // Closing asks before dropping them (`useCloseRoute`)
    const requestClose = close;

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (
                e.key !== 'Tab' ||
                e.defaultPrevented ||
                e.isComposing ||
                e.ctrlKey ||
                e.altKey ||
                e.metaKey
            ) {
                return;
            }
            // Dialogs, popovers and menus are rendered out of the editor:
            // Tab stays theirs
            const root = rootRef.current;
            if (
                !root ||
                !(
                    e.target === document.body ||
                    (e.target instanceof Node && root.contains(e.target))
                )
            ) {
                return;
            }
            // In a widget made of several controls, Tab reaches the next one
            if (
                e.target instanceof Element &&
                hasFocusableInStop(root, e.target, e.shiftKey)
            ) {
                return;
            }
            const move = nextBatchDefinition(
                definitions,
                currentDefinitionId,
                e.shiftKey,
                moreDefinitions
            );
            if (!move) {
                return;
            }
            e.preventDefault();
            if (move.type === 'load-more') {
                loadMoreDefinitions();
            } else {
                goToDefinition(move.id);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [
        definitions,
        currentDefinitionId,
        goToDefinition,
        moreDefinitions,
        loadMoreDefinitions,
    ]);

    // Where the user is, shown in the top bar
    usePageTrail(t('batch_edit.trail', 'Batch edit'));

    if (ids.length === 0) {
        return (
            <div className={cn(belowTopBar, 'z-50 bg-background')}>
                <EmptyState
                    className="h-full"
                    title={t('batch_edit.no_selection', 'No asset selected')}
                    action={
                        <Button onClick={close}>
                            {t('common.close', 'Close')}
                        </Button>
                    }
                />
            </div>
        );
    }
    if (!initialized || !currentDef) {
        return (
            <div className={cn(belowTopBar, 'z-50 bg-background')}>
                <FullPageLoader />
            </div>
        );
    }

    const previewAssets = assets.filter(a => state.subSelection.includes(a.id));
    const previewAsset =
        previewAssets[Math.min(previewIndex, previewAssets.length - 1)];

    return (
        <div
            ref={rootRef}
            data-testid="batch-editor"
            className={cn(belowTopBar, 'z-50 flex flex-col bg-background')}
        >
            <header className="flex h-12 shrink-0 items-center gap-2 border-b px-3">
                <h1 className="flex-1 text-sm font-semibold">
                    {t(
                        'batch_edit.title',
                        'Edit attributes of {{count}} assets',
                        {count: assets.length}
                    )}
                </h1>
                {workspaceId && templates.data?.items.length ? (
                    <Popover open={templateOpen} onOpenChange={setTemplateOpen}>
                        <PopoverTrigger asChild>
                            <Button
                                data-testid="batch-apply-template"
                                variant="ghost"
                                size="sm"
                                disabled={
                                    state.subSelection.length === 0 ||
                                    !!pendingTemplate
                                }
                            >
                                {pendingTemplate ? (
                                    <Spinner />
                                ) : (
                                    <LayoutTemplateIcon />
                                )}
                                {t(
                                    'batch_edit.apply_template',
                                    'Apply a template'
                                )}
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="end" className="w-80 p-2">
                            <AssetDataTemplateCombobox
                                workspaceId={workspaceId}
                                collectionId={templateCollectionId}
                                onSelect={() => setTemplateOpen(false)}
                                onApply={applyTemplate}
                                className="w-full"
                            />
                        </PopoverContent>
                    </Popover>
                ) : null}
                <Tooltip content={t('common.undo', 'Undo')}>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        disabled={history.past.length === 0}
                        onClick={undo}
                        aria-label={t('common.undo', 'Undo')}
                    >
                        <UndoIcon />
                    </Button>
                </Tooltip>
                <Tooltip content={t('common.redo', 'Redo')}>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        disabled={history.future.length === 0}
                        onClick={redo}
                        aria-label={t('common.redo', 'Redo')}
                    >
                        <RedoIcon />
                    </Button>
                </Tooltip>
                <Button size="sm" disabled={!dirty} onClick={save}>
                    <SaveIcon /> {t('common.save', 'Save')}
                </Button>
                <Separator orientation="vertical" className="mx-0.5 h-5" />
                <Button
                    variant="ghost"
                    size="icon-sm"
                    onClick={requestClose}
                    aria-label={t('common.close', 'Close')}
                >
                    <XIcon />
                </Button>
            </header>

            {/* thumbnails band */}
            <div
                className="flex shrink-0"
                style={{height: layout.thumbsHeight}}
            >
                <div className="flex w-40 shrink-0 flex-col gap-2 border-r p-2">
                    <span className="text-xs text-muted-foreground">
                        {t(
                            'batch_edit.sub_selection',
                            '{{count}} / {{total}} selected',
                            {
                                count: state.subSelection.length,
                                total: assets.length,
                            }
                        )}
                    </span>
                    <Tooltip
                        content={t(
                            'list.select_all',
                            'Select all ({{shortcut}})',
                            {shortcut: shortcut('A')}
                        )}
                    >
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={
                                state.subSelection.length === assets.length
                            }
                            onClick={() =>
                                commit({subSelection: assets.map(a => a.id)})
                            }
                        >
                            <CheckCheckIcon />{' '}
                            {t('list.select_all_assets', 'Select all')}
                        </Button>
                    </Tooltip>
                    <label className="flex items-center gap-2">
                        <ZoomInIcon
                            className="size-4 shrink-0 text-muted-foreground"
                            aria-hidden
                        />
                        <Slider
                            aria-label={t(
                                'batch_edit.thumb_size',
                                'Thumbnail size'
                            )}
                            min={thumbSizeRange.min}
                            max={thumbSizeRange.max}
                            step={thumbSizeRange.step}
                            value={[layout.thumbSize]}
                            onValueChange={([v]) => setLayout('thumbSize', v)}
                        />
                    </label>
                </div>
                <div className="flex min-w-0 flex-1 flex-wrap content-start gap-2 overflow-y-auto p-2 select-none">
                    {assets.map(a => {
                        const selected = state.subSelection.includes(a.id);
                        const notEligible = !isAssetEligibleForDefinition(
                            a,
                            currentDef
                        );
                        const assetValues = valuesFor(
                            a.id,
                            currentDef.id,
                            effectiveLocale
                        );

                        return (
                            <div
                                key={a.id}
                                data-testid="batch-thumb"
                                className={cn(
                                    'group/thumb relative shrink-0 overflow-hidden rounded-md border bg-media-bg',
                                    selected
                                        ? 'ring-2 ring-primary'
                                        : 'opacity-50',
                                    notEligible && 'opacity-25'
                                )}
                                style={{
                                    width: layout.thumbSize,
                                    height: layout.thumbSize,
                                }}
                            >
                                <button
                                    type="button"
                                    className="size-full"
                                    aria-pressed={selected}
                                    onClick={e => onThumbClick(e, a.id)}
                                    title={a.name}
                                    aria-label={a.name}
                                >
                                    <AssetThumb
                                        asset={a}
                                        size={layout.thumbSize}
                                    />
                                </button>
                                {assetValues.length > 0 ? (
                                    <span className="pointer-events-none absolute top-1 right-1 rounded bg-background/90 px-1 text-[10px] font-semibold">
                                        {assetValues.length}
                                    </span>
                                ) : null}
                            </div>
                        );
                    })}
                </div>
            </div>
            <ResizeHandle
                axis="y"
                onPointerDown={startResize('thumbsHeight', 'y', 1)}
                label={t('batch_edit.resize_thumbs', 'Resize thumbnails')}
            />

            <div className="flex min-h-0 flex-1">
                {/* definitions */}
                <aside
                    ref={definitionsRef}
                    className="shrink-0 overflow-y-auto"
                    style={{width: layout.definitionsWidth}}
                >
                    {definitions.map(def => {
                        const vals = new Map<string, unknown>();
                        let indeterminate = false;
                        let first: string | undefined;
                        state.subSelection.forEach((id, i) => {
                            const k = keyOf(
                                valuesFor(
                                    id,
                                    def.id,
                                    def.translatable ? locale : NO_LOCALE
                                )
                                    .map(keyOf)
                                    .sort()
                            );
                            if (i === 0) first = k;
                            if (k !== first) indeterminate = true;
                            valuesFor(
                                id,
                                def.id,
                                def.translatable ? locale : NO_LOCALE
                            ).forEach(v => vals.set(keyOf(v), v));
                        });
                        const changed = state.subSelection.some(
                            id =>
                                !deepEquals(
                                    state.values[id]?.[def.id],
                                    remote[id]?.[def.id]
                                )
                        );

                        return (
                            <button
                                key={def.id}
                                type="button"
                                className={cn(
                                    'flex w-full flex-col gap-0.5 border-b px-3 py-2 text-left text-sm hover:bg-accent/50',
                                    state.currentDefinition === def.id &&
                                        'bg-primary/10'
                                )}
                                aria-current={
                                    state.currentDefinition === def.id
                                        ? 'true'
                                        : undefined
                                }
                                onClick={() => goToDefinition(def.id)}
                            >
                                <span className="flex items-center gap-1.5">
                                    <span className="min-w-0 flex-1 truncate font-medium">
                                        {def.displayName ?? def.name}
                                    </span>
                                    {!def.canEdit ? (
                                        <LockIcon className="size-3 text-muted-foreground" />
                                    ) : null}
                                    {changed ? (
                                        <span className="size-2 rounded-full bg-primary" />
                                    ) : null}
                                </span>
                                <span className="truncate text-xs text-muted-foreground">
                                    {indeterminate ? (
                                        <span className="text-warning-foreground italic">
                                            {t(
                                                'batch_edit.indeterminate',
                                                'Indeterminate'
                                            )}
                                        </span>
                                    ) : vals.size === 0 ? (
                                        '—'
                                    ) : def.multiple ? (
                                        t(
                                            'batch_edit.values_count',
                                            '{{count}} values',
                                            {count: vals.size}
                                        )
                                    ) : (
                                        formatValue(def, [...vals.values()][0])
                                    )}
                                </span>
                            </button>
                        );
                    })}
                    {definitionList.hasMore ? (
                        <div
                            ref={definitionsSentinel}
                            className="flex justify-center py-2"
                        >
                            {definitionList.loadingMore ? <Spinner /> : null}
                        </div>
                    ) : null}
                </aside>

                <ResizeHandle
                    axis="x"
                    onPointerDown={startResize('definitionsWidth', 'x', 1)}
                    label={t(
                        'batch_edit.resize_definitions',
                        'Resize attributes'
                    )}
                />

                {/* editor */}
                <section
                    className="min-w-0 flex-1 overflow-y-auto p-4"
                    data-batch-values
                    onBlur={flushSingle}
                >
                    <div className="mb-3 flex items-center gap-2">
                        <h2 className="text-base font-semibold">
                            {currentDef.displayName ?? currentDef.name}
                        </h2>
                        <Badge variant="muted">{currentDef.type}</Badge>
                        {currentDef.translatable && locales.length > 0 ? (
                            <Tabs
                                value={locale}
                                onValueChange={setLocale}
                                className="ml-auto"
                            >
                                <TabsList className="h-8">
                                    {locales.map(l => (
                                        <TabsTrigger
                                            key={l}
                                            value={l}
                                            className="h-6 px-2 text-xs"
                                        >
                                            <Flag locale={l} /> {l}
                                        </TabsTrigger>
                                    ))}
                                    <TabsTrigger
                                        value={NO_LOCALE}
                                        className="h-6 px-2 text-xs"
                                    >
                                        {t(
                                            'attribute.untranslated',
                                            'Untranslated'
                                        )}
                                    </TabsTrigger>
                                </TabsList>
                            </Tabs>
                        ) : null}
                    </div>
                    {eligible.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'batch_edit.no_eligible',
                                'None of the selected assets accepts this attribute.'
                            )}
                        </p>
                    ) : currentDef.multiple ? (
                        <MultiValueEditor
                            key={currentDef.id}
                            definition={currentDef}
                            distinct={distinct}
                            total={eligible.length}
                            onAdd={addToAll}
                            onRemove={removeFromAll}
                            onItem={rememberItem}
                            formatValue={formatValue}
                        />
                    ) : (
                        <SingleValueEditor
                            definition={currentDef}
                            distinct={distinct}
                            total={eligible.length}
                            onChange={debouncedSetSingle}
                            onCommit={setSingle}
                            onItem={rememberItem}
                        />
                    )}
                </section>

                <ResizeHandle
                    axis="x"
                    onPointerDown={startResize('sideWidth', 'x', -1)}
                    label={t('batch_edit.resize_side', 'Resize side panel')}
                />

                {/* suggestions / preview */}
                <aside
                    className="flex min-h-0 shrink-0 flex-col"
                    style={{width: layout.sideWidth}}
                >
                    <Tabs
                        value={rightTab}
                        onValueChange={v =>
                            setRightTab(v as 'values' | 'preview')
                        }
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <TabsList className="m-2 grid grid-cols-2">
                            <TabsTrigger value="values">
                                {t('batch_edit.tab_values', 'Values')}
                            </TabsTrigger>
                            <TabsTrigger value="preview">
                                {t('batch_edit.tab_preview', 'Preview')}
                            </TabsTrigger>
                        </TabsList>
                        {rightTab === 'values' ? (
                            <div className="min-h-0 flex-1 overflow-y-auto px-2 pb-2">
                                <ValuesSuggestions
                                    definition={currentDef}
                                    distinct={distinct}
                                    total={eligible.length}
                                    formatValue={formatValue}
                                    remote={eligible.flatMap(
                                        id =>
                                            remote[id]?.[currentDef.id]?.[
                                                effectiveLocale
                                            ] ?? []
                                    )}
                                    onApply={v =>
                                        currentDef.multiple
                                            ? addToAll(v)
                                            : setSingle(v)
                                    }
                                    onSelectAssets={v =>
                                        commit({
                                            subSelection: assets
                                                .filter(a =>
                                                    valuesFor(
                                                        a.id,
                                                        currentDef.id,
                                                        effectiveLocale
                                                    ).some(
                                                        x =>
                                                            keyOf(x) ===
                                                            keyOf(v)
                                                    )
                                                )
                                                .map(a => a.id),
                                        })
                                    }
                                />
                            </div>
                        ) : (
                            <div className="flex min-h-0 flex-1 flex-col p-2">
                                {previewAsset ? (
                                    <>
                                        <div className="flex min-h-0 flex-1 items-center justify-center rounded bg-media-bg">
                                            {(previewAsset.preview?.file ??
                                            previewAsset.thumbnail?.file) ? (
                                                <FilePlayer
                                                    file={
                                                        (previewAsset.preview
                                                            ?.file ??
                                                            previewAsset
                                                                .thumbnail!
                                                                .file)!
                                                    }
                                                    controls={false}
                                                />
                                            ) : (
                                                <AssetThumb
                                                    asset={previewAsset}
                                                />
                                            )}
                                        </div>
                                        <div className="mt-2 flex items-center justify-between text-xs">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                disabled={previewIndex <= 0}
                                                onClick={() =>
                                                    setPreviewIndex(i => i - 1)
                                                }
                                            >
                                                ←
                                            </Button>
                                            <span className="truncate">
                                                {previewAsset.name}
                                            </span>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                disabled={
                                                    previewIndex >=
                                                    previewAssets.length - 1
                                                }
                                                onClick={() =>
                                                    setPreviewIndex(i => i + 1)
                                                }
                                            >
                                                →
                                            </Button>
                                        </div>
                                        {currentDef.multiple ? (
                                            <div className="mt-2 flex flex-wrap gap-1">
                                                {distinct.map(d => {
                                                    const has = valuesFor(
                                                        previewAsset.id,
                                                        currentDef.id,
                                                        effectiveLocale
                                                    ).some(
                                                        x => keyOf(x) === d.key
                                                    );

                                                    return (
                                                        <Button
                                                            key={d.key}
                                                            variant={
                                                                has
                                                                    ? 'secondary'
                                                                    : 'outline'
                                                            }
                                                            size="sm"
                                                            className="h-7 text-xs"
                                                            onClick={() =>
                                                                toggleForAsset(
                                                                    previewAsset.id,
                                                                    d.value
                                                                )
                                                            }
                                                        >
                                                            {has ? (
                                                                <MinusIcon />
                                                            ) : (
                                                                <PlusIcon />
                                                            )}{' '}
                                                            {formatValue(
                                                                currentDef,
                                                                d.value
                                                            )}
                                                        </Button>
                                                    );
                                                })}
                                            </div>
                                        ) : null}
                                    </>
                                ) : null}
                            </div>
                        )}
                    </Tabs>
                </aside>
            </div>
        </div>
    );
}

/**
 * Separator between two panes, dragged to resize them. `axis` is the
 * direction of the drag.
 */
function ResizeHandle({
    axis,
    onPointerDown,
    label,
}: {
    axis: 'x' | 'y';
    onPointerDown: (e: React.PointerEvent) => void;
    label: string;
}) {
    return (
        <div
            role="separator"
            aria-orientation={axis === 'x' ? 'vertical' : 'horizontal'}
            aria-label={label}
            onPointerDown={onPointerDown}
            className={cn(
                'relative shrink-0 bg-border transition-colors hover:bg-primary/60 active:bg-primary',
                'after:absolute after:content-[""]',
                axis === 'x'
                    ? 'w-px cursor-col-resize after:inset-y-0 after:-inset-x-1.5'
                    : 'h-px cursor-row-resize after:inset-x-0 after:-inset-y-1.5'
            )}
        />
    );
}

type Distinct = {key: string; value: unknown; count: number}[];

export function SingleValueEditor({
    definition,
    distinct,
    total,
    onChange,
    onCommit,
    onItem,
}: {
    definition: AttributeDefinition;
    distinct: Distinct;
    total: number;
    onChange: (v: unknown) => void;
    onCommit: (v: unknown) => void;
    onItem: (definition: AttributeDefinition, item: unknown) => void;
}) {
    const {t} = useTranslation();
    const indeterminate =
        distinct.length > 1 ||
        (distinct.length === 1 && distinct[0].count < total);
    const [local, setLocal] = useState<unknown>(
        indeterminate ? '' : (distinct[0]?.value ?? '')
    );
    useEffect(() => {
        setLocal(indeterminate ? '' : (distinct[0]?.value ?? ''));
    }, [definition.id, indeterminate, distinct]);
    const limits = useValueLimits(definition, local, `batch-${definition.id}`);

    return (
        <div className="space-y-2">
            <div data-batch-field data-attr-stop>
                <AttributeWidget
                    id={`batch-${definition.id}`}
                    definition={definition}
                    value={local}
                    indeterminate={
                        indeterminate && (local === '' || local === undefined)
                    }
                    disabled={!definition.canEdit}
                    {...limits.aria}
                    onChange={(v, item) => {
                        onItem(definition, item);
                        setLocal(v);
                        if (
                            definition.type === AttributeType.Text ||
                            definition.type === AttributeType.Textarea ||
                            definition.type === AttributeType.Number
                        ) {
                            onChange(v);
                        } else {
                            onCommit(v);
                        }
                    }}
                />
            </div>
            {limits.messages}
            {indeterminate ? (
                <p className="text-xs text-muted-foreground">
                    {t(
                        'batch_edit.indeterminate_help',
                        'Selected assets have different values. Typing a value applies it to all of them.'
                    )}
                </p>
            ) : null}
        </div>
    );
}

export function MultiValueEditor({
    definition,
    distinct,
    total,
    onAdd,
    onRemove,
    onItem,
    formatValue,
}: {
    definition: AttributeDefinition;
    distinct: Distinct;
    total: number;
    onAdd: (v: unknown) => void;
    onRemove: (v: unknown) => void;
    onItem: (definition: AttributeDefinition, item: unknown) => void;
    formatValue: ValueFormatter;
}) {
    const {t} = useTranslation();
    const [draft, setDraft] = useState<unknown>('');
    const limits = useValueLimits(
        definition,
        draft,
        `batch-add-${definition.id}`
    );
    const canAdd = draft !== '' && draft !== undefined && !limits.error;

    return (
        <div className="space-y-3">
            <ul className="space-y-1">
                {distinct.map(d => (
                    <li
                        key={d.key}
                        className="flex items-center gap-2 rounded-md border px-2 py-1.5 text-sm"
                    >
                        <span className="min-w-0 flex-1 truncate">
                            {formatValue(definition, d.value)}
                        </span>
                        <PartPercentage part={d.count} total={total} />
                        {d.count < total ? (
                            <Tooltip
                                content={t(
                                    'batch_edit.add_to_all',
                                    'Add to all selected assets'
                                )}
                            >
                                <Button
                                    variant="ghost"
                                    size="icon-xs"
                                    onClick={() => onAdd(d.value)}
                                    aria-label={t(
                                        'batch_edit.add_to_all',
                                        'Add to all selected assets'
                                    )}
                                >
                                    <PlusIcon />
                                </Button>
                            </Tooltip>
                        ) : null}
                        <Tooltip
                            content={t(
                                'batch_edit.remove_from_all',
                                'Remove from all selected assets'
                            )}
                        >
                            <Button
                                variant="ghost"
                                size="icon-xs"
                                className="text-destructive"
                                onClick={() => onRemove(d.value)}
                                aria-label={t(
                                    'batch_edit.remove_from_all',
                                    'Remove from all selected assets'
                                )}
                            >
                                <MinusIcon />
                            </Button>
                        </Tooltip>
                    </li>
                ))}
            </ul>
            <div className="flex items-start gap-2">
                <div
                    className="flex-1"
                    data-batch-field
                    data-attr-stop
                    onKeyDown={e => {
                        if (
                            e.key !== 'Tab' ||
                            e.ctrlKey ||
                            e.altKey ||
                            e.metaKey ||
                            e.nativeEvent.isComposing ||
                            // React also bubbles the events of the portals
                            !e.currentTarget.contains(e.target as Node) ||
                            // Tab stays in the field
                            hasFocusableInStop(
                                e.currentTarget,
                                e.target as Element,
                                e.shiftKey
                            ) ||
                            draft === '' ||
                            draft === undefined
                        ) {
                            return;
                        }
                        if (canAdd) {
                            // The editor then moves to the next attribute
                            onAdd(draft);
                            setDraft('');
                        } else {
                            // Out of limits: the focus stays in the field
                            e.preventDefault();
                        }
                    }}
                >
                    <AttributeWidget
                        id={`batch-add-${definition.id}`}
                        definition={definition}
                        value={draft}
                        onChange={(v, item) => {
                            onItem(definition, item);
                            if (
                                definition.type === AttributeType.Entity ||
                                definition.type === AttributeType.User
                            ) {
                                onAdd(v);
                                setDraft('');
                            } else {
                                setDraft(v);
                            }
                        }}
                        onKeyDown={e => {
                            if (e.key === 'Enter' && canAdd) {
                                e.preventDefault();
                                onAdd(draft);
                                setDraft('');
                            }
                        }}
                        {...limits.aria}
                    />
                    {limits.messages}
                </div>
                <Button
                    variant="outline"
                    disabled={!canAdd}
                    onClick={() => {
                        onAdd(draft);
                        setDraft('');
                    }}
                >
                    <PlusIcon /> {t('batch_edit.add_value', 'Add to all')}
                </Button>
            </div>
        </div>
    );
}

/**
 * The limits of the definition under a field of the batch editor: its help,
 * and the error of the value being typed.
 */
function useValueLimits(
    definition: AttributeDefinition,
    value: unknown,
    fieldId: string
) {
    const {t} = useTranslation();
    const help = getLimitsHelp(definition, t);
    const error = enforcesLimits(definition)
        ? getValueLimitError(definition, value, t)
        : undefined;
    const helpId = `${fieldId}-help`;
    const errorId = `${fieldId}-error`;

    return {
        error,
        aria: {
            'aria-describedby':
                [error ? errorId : null, help ? helpId : null]
                    .filter(Boolean)
                    .join(' ') || undefined,
            'aria-invalid': !!error,
        },
        messages: (
            <>
                <FieldError id={errorId}>{error}</FieldError>
                <FieldHelp id={helpId}>{help}</FieldHelp>
            </>
        ),
    };
}

function PartPercentage({part, total}: {part: number; total: number}) {
    const pct = total > 0 ? Math.round((part / total) * 100) : 0;

    return (
        <span className="flex w-24 items-center gap-1 text-[11px] text-muted-foreground tabular-nums">
            <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-muted">
                <span
                    className="block h-full bg-primary"
                    style={{width: `${pct}%`}}
                />
            </span>
            {pct}%
        </span>
    );
}

function ValuesSuggestions({
    definition,
    distinct,
    total,
    formatValue,
    remote,
    onApply,
    onSelectAssets,
}: {
    definition: AttributeDefinition;
    distinct: Distinct;
    total: number;
    formatValue: ValueFormatter;
    remote: unknown[];
    onApply: (v: unknown) => void;
    onSelectAssets: (v: unknown) => void;
}) {
    const {t} = useTranslation();
    const [filter, setFilter] = useState('');
    const remoteKeys = new Set(remote.map(keyOf));

    return (
        <div className="space-y-2">
            <FilterInput
                value={filter}
                onValueChange={setFilter}
                aria-label={t('batch_edit.filter_values', 'Filter the values')}
            />
            {distinct.length === 0 ? (
                <p className="text-xs text-muted-foreground">
                    {t('batch_edit.no_values', 'No value yet')}
                </p>
            ) : null}
            <ul className="space-y-1">
                {distinct
                    .filter(
                        d =>
                            !filter ||
                            formatValue(definition, d.value)
                                .toLowerCase()
                                .includes(filter.toLowerCase())
                    )
                    .map(d => (
                        <li
                            key={d.key}
                            className={cn(
                                'group/sugg rounded-md border px-2 py-1.5 text-sm',
                                !remoteKeys.has(d.key) &&
                                    'border-primary/40 bg-primary/5'
                            )}
                        >
                            <div className="flex items-center gap-2">
                                <span className="min-w-0 flex-1 truncate">
                                    {formatValue(definition, d.value)}
                                </span>
                                {!remoteKeys.has(d.key) ? (
                                    <Badge variant="secondary">
                                        {t('batch_edit.new', 'new')}
                                    </Badge>
                                ) : null}
                            </div>
                            <PartPercentage part={d.count} total={total} />
                            <div className="mt-1 flex gap-1 opacity-0 group-hover/sugg:opacity-100 has-[:focus-visible]:opacity-100">
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-6 text-xs"
                                    disabled={d.count >= total}
                                    onClick={() => onApply(d.value)}
                                >
                                    <CheckIcon />{' '}
                                    {t(
                                        'batch_edit.apply_to_selected',
                                        'Apply to selected'
                                    )}
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-6 text-xs"
                                    onClick={() => onSelectAssets(d.value)}
                                >
                                    {t(
                                        'batch_edit.select_assets',
                                        'Select assets'
                                    )}
                                </Button>
                            </div>
                        </li>
                    ))}
            </ul>
        </div>
    );
}

function SavePreviewDialog({
    open,
    onOpenChange,
    actions,
    assetCount,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (o: boolean) => void;
    actions: ActionRow[];
    assetCount: number;
    onConfirm: () => Promise<void>;
}) {
    const {t} = useTranslation();
    const relationIris = useMemo(
        () =>
            actions
                .map(a => entityIriOf(a.definition, a.value))
                .filter((v): v is string => !!v),
        [actions]
    );
    const formatValue = useValueFormatter(relationIris);

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            modalId="batch-save"
            title={t('batch_edit.confirm.title', 'Confirm changes?')}
            description={t(
                'batch_edit.confirm.help',
                '{{count}} changes on {{assets}}',
                {
                    count: actions.length,
                    assets: t('batch_edit.confirm.assets', '{{count}} assets', {
                        count: assetCount,
                    }),
                }
            )}
            confirmLabel={t('common.save', 'Save')}
            onConfirm={onConfirm}
        >
            <ul className="max-h-72 space-y-1 overflow-y-auto text-sm">
                {actions.map((a, i) => (
                    <li
                        key={i}
                        className="flex items-center gap-2 rounded border px-2 py-1"
                    >
                        <Badge
                            variant={
                                a.action === AttributeBatchActionEnum.Delete
                                    ? 'destructive'
                                    : a.action === AttributeBatchActionEnum.Add
                                      ? 'success'
                                      : 'secondary'
                            }
                        >
                            {a.action}
                        </Badge>
                        <span className="font-medium">
                            {a.definition.displayName ?? a.definition.name}
                        </span>
                        {a.locale !== NO_LOCALE ? (
                            <Flag locale={a.locale} />
                        ) : null}
                        <span className="min-w-0 flex-1 truncate text-muted-foreground">
                            {a.value === undefined
                                ? '—'
                                : formatValue(a.definition, a.value)}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {t(
                                'batch_edit.confirm.assets',
                                '{{count}} assets',
                                {count: a.assets.length}
                            )}
                        </span>
                    </li>
                ))}
            </ul>
        </ConfirmDialog>
    );
}

type ActionRow = {
    definition: AttributeDefinition;
    locale: string;
    action: AttributeBatchActionEnum;
    value: unknown;
    assets: string[];
};

export type {Asset};
