'use client';

import {useState} from 'react';
import {useRouter} from 'next/navigation';
import {useTranslation} from 'react-i18next';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {LockIcon, SaveIcon} from 'lucide-react';
import {toast} from 'sonner';
import type {AttributeDefinition, AttributePolicy} from '@/types/api';
import {AssetType, AttributeType, EntityName} from '@/types/api';
import type {WorkspaceTabProps} from '../WorkspaceManageRoute';
import {DefinitionManager} from '../DefinitionManager';
import {
    deleteAttributeDefinition,
    duplicateAttributeDefinition,
    getAttributeDefinition,
    getAttributeDefinitionsPage,
    getAttributeFieldTypes,
    getAttributePolicies,
    postAttributeDefinition,
    putAttributeDefinition,
    revalidateAttributeValues,
    sortAttributeDefinitions,
} from '@/lib/api/metadata';
import {Button} from '@alchemy/ui/ui/button';
import {FormRow, Input, Textarea} from '@alchemy/ui/ui/input';
import {Checkbox, LabeledControl, Switch} from '@alchemy/ui/ui/controls';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {Badge} from '@alchemy/ui/ui/misc';
import {useConfirm} from '@alchemy/ui/ui/confirm';
import {
    NO_LOCALE,
    TranslatableField,
} from '@/components/form/TranslatableField';
import {LocalizedCodeField} from '@/components/form/code/LocalizedCodeField';
import {MetadataTagsField} from '@/components/form/MetadataTagsField';
import {AppRole, useAuth} from '@/lib/auth/AuthProvider';
import {routes} from '@/lib/routes';
import {iri} from '@/lib/utils/iri';
import {useDefinitionsStore} from '@/features/attributes/definitionsStore';
import {useDirtyState} from '@alchemy/ui/navigation/unsavedChanges';
import {useInfiniteList} from '@/hooks/useInfiniteList';
import {EntityListSelect} from '@/components/form/selects';
import {RenditionPicker} from '@/features/integrations/config/pickers/RenditionPicker';
import {
    HierarchyBindingFields,
    type HierarchyBindingValue,
    isHierarchyRangeInvalid,
} from '@/features/attributes/hierarchy/HierarchyBindingFields';
import {
    type AttributeLimits,
    effectiveLimits,
    limitFields,
    supportsLengthLimits,
    supportsValueLimits,
} from '@/features/attributes/limits';

/**
 * The hierarchy binding sent with an entity definition.
 */
function hierarchyBindingData(
    h: HierarchyBindingValue
): Partial<AttributeDefinition> {
    return {
        entityHierarchyDepthMin: h.depthMin !== '' ? Number(h.depthMin) : null,
        entityHierarchyDepthMax: h.depthMax !== '' ? Number(h.depthMax) : null,
    };
}

/**
 * Types the AI describer integration can fill (DescriptionSchemaBuilder::SUPPORTED_TYPES of the API).
 */
export const aiPromptAttributeTypes: string[] = [
    AttributeType.Text,
    AttributeType.Textarea,
    AttributeType.Html,
    AttributeType.Keyword,
    AttributeType.Number,
    AttributeType.Boolean,
    AttributeType.Date,
    AttributeType.DateTime,
    AttributeType.Entity,
];

/**
 * Tells that an operation task was started on the values of a definition,
 * with a link to it for those who can read the operation tasks: the admins.
 */
function useValuesTaskToast(): (message: string, taskId: string) => void {
    const {t} = useTranslation();
    const router = useRouter();
    const {hasRole} = useAuth();
    const isAdmin = hasRole(AppRole.DataboxAdmin) || hasRole(AppRole.Admin);

    return (message, taskId) =>
        toast.info(
            message,
            isAdmin
                ? {
                      action: {
                          label: t(
                              'attribute_def.duplicate_values_task',
                              'View the task'
                          ),
                          onClick: () =>
                              router.push(routes.operationTaskDetails(taskId)),
                      },
                  }
                : undefined
        );
}

export function AttributeDefinitionsTab({workspace}: WorkspaceTabProps) {
    const {t} = useTranslation();
    const queryClient = useQueryClient();
    const confirm = useConfirm();
    const notifyValuesTask = useValuesTaskToast();
    const definitions = useInfiniteList<AttributeDefinition>({
        queryKey: ['attribute-definitions', 'manage', workspace.id],
        fetchPage: ({query, url, signal}) =>
            getAttributeDefinitionsPage(
                {
                    workspaceId: workspace.id,
                    query: query || undefined,
                    limit: 50,
                    url,
                },
                signal
            ),
    });
    const policies = useQuery({
        queryKey: ['attribute-policies', workspace.id],
        queryFn: () => getAttributePolicies(workspace.id),
    });
    const fieldTypes = useQuery({
        queryKey: ['field-types'],
        queryFn: getAttributeFieldTypes,
        staleTime: Infinity,
    });
    const invalidateStore = useDefinitionsStore(s => s.invalidateWorkspace);

    const changed = async () => {
        invalidateStore(workspace.id);
        await queryClient.invalidateQueries({
            queryKey: ['attribute-definitions'],
        });
    };

    const duplicate = async (
        d: AttributeDefinition
    ): Promise<AttributeDefinition | null> => {
        const copyValues = {current: false};
        const confirmed = await confirm({
            title: t('attribute_def.duplicate_title', 'Duplicate "{{name}}"?', {
                name: d.displayName ?? d.name,
            }),
            confirmLabel: t('definition.duplicate', 'Duplicate'),
            children: (
                <CopyValuesField
                    onChange={v => {
                        copyValues.current = v;
                    }}
                />
            ),
        });
        if (!confirmed) {
            return null;
        }

        const copy = await duplicateAttributeDefinition(d.id, {
            copyValues: copyValues.current,
        });
        if (copy.valuesCopyTaskId) {
            notifyValuesTask(
                t(
                    'attribute_def.duplicate_values_started',
                    'Copying the asset values in the background'
                ),
                copy.valuesCopyTaskId
            );
        }

        return copy;
    };

    return (
        <DefinitionManager<AttributeDefinition>
            fill
            items={definitions.items}
            loading={definitions.loading}
            error={definitions.error}
            onChanged={changed}
            onSort={sortAttributeDefinitions}
            query={definitions.query}
            onQueryChange={definitions.setQuery}
            hasMore={definitions.hasMore}
            loadingMore={definitions.loadingMore}
            onReachEnd={definitions.loadMore}
            complete={definitions.complete}
            onLoadAll={definitions.loadAll}
            getItem={getAttributeDefinition}
            itemQueryKey={['attribute-definitions', 'item']}
            renderItem={d => (
                <span className="block truncate">
                    {d.displayName ?? d.name}
                </span>
            )}
            renderItemDetails={d => (
                <>
                    <span className="font-mono text-[11px]">{d.slug}</span>
                    <Badge variant="muted">{d.type}</Badge>
                    {d.multiple ? (
                        <Badge variant="secondary">
                            {t('attribute_def.multiple', 'multi')}
                        </Badge>
                    ) : null}
                    {!d.enabled ? (
                        <Badge variant="destructive">
                            {t('common.disabled', 'disabled')}
                        </Badge>
                    ) : null}
                    {!d.editable ? <LockIcon className="size-3.5" /> : null}
                </>
            )}
            onDuplicate={duplicate}
            onDelete={d => deleteAttributeDefinition(d.id)}
            createLabel={t('attribute_def.create', 'New attribute')}
            renderForm={(d, onSaved) => (
                <DefinitionForm
                    key={d?.id ?? 'new'}
                    definition={d}
                    workspace={workspace}
                    policies={policies.data?.items ?? []}
                    fieldTypes={
                        fieldTypes.data?.map(f => ({
                            value: f.name,
                            label: f.displayName ?? f.name,
                            changeableTo: f.changeableTo ?? [],
                        })) ??
                        Object.values(AttributeType).map(v => ({
                            value: v,
                            label: v,
                            changeableTo: [],
                        }))
                    }
                    fieldTypesLoading={fieldTypes.isLoading}
                    onSaved={onSaved}
                />
            )}
        />
    );
}

function DefinitionForm({
    definition: d,
    workspace,
    policies,
    fieldTypes,
    fieldTypesLoading,
    onSaved,
}: {
    definition?: AttributeDefinition;
    workspace: WorkspaceTabProps['workspace'];
    policies: AttributePolicy[];
    fieldTypes: FieldTypeOption[];
    fieldTypesLoading?: boolean;
    onSaved: (d: AttributeDefinition) => void;
}) {
    const {t} = useTranslation();
    const confirm = useConfirm();
    const notifyValuesTask = useValuesTaskToast();
    const [form, setForm] = useState({
        name: d?.name ?? '',
        translations: d?.translations?.name ?? {},
        slug: d?.slug ?? '',
        type: d?.type ?? AttributeType.Text,
        enabled: d?.enabled ?? true,
        policy:
            typeof d?.policy === 'string'
                ? d.policy
                : (d?.policy?.['@id'] ?? ''),
        entityList:
            typeof d?.entityList === 'string'
                ? d.entityList
                : (d?.entityList?.['@id'] ?? ''),
        hierarchy: {
            depthMin: d?.entityHierarchyDepthMin?.toString() ?? '',
            depthMax: d?.entityHierarchyDepthMax?.toString() ?? '',
        } as HierarchyBindingValue,
        target: String(d?.target ?? AssetType.Asset),
        searchable: d?.searchable ?? true,
        editable: d?.editable ?? true,
        editableInGui: d?.editableInGui ?? true,
        sortable: d?.sortable ?? false,
        suggest: d?.suggest ?? false,
        annotationsEnabled: d?.annotationsEnabled ?? false,
        translatable: d?.translatable ?? false,
        multiple: d?.multiple ?? false,
        allowInvalid: d?.allowInvalid ?? false,
        limits: limitInputs(d),
        facetEnabled: d?.facetEnabled ?? false,
        fallback: localized(d?.fallback),
        initialValues: localized(d?.initialValues),
        readFromMetadata: d?.readFromMetadata ?? [],
        writeMetadata: d?.writeMetadata ?? [],
        writeAllRenditions:
            !d?.writeMetadataRenditions ||
            d.writeMetadataRenditions.length === 0,
        writeMetadataRenditions: d?.writeMetadataRenditions ?? [],
        fillFromName: d?.fillFromName ?? false,
        useAsName: d?.useAsName ?? false,
        namePriority: d?.namePriority?.toString() ?? '',
        aiPrompt: d?.aiPrompt ?? '',
        searchBoost: d?.searchBoost?.toString() ?? '1',
    });
    const [saving, setSaving] = useState(false);
    const {markSaved} = useDirtyState(form);
    const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) =>
        setForm(f => ({...f, [k]: v}));
    const locales = workspace.enabledLocales ?? [];
    const typeOptions = d
        ? editableTypeOptions(fieldTypes, d.type)
        : fieldTypes;
    const typeLocked = !!d && typeOptions.length <= 1;
    const typeLabel = (type: string) =>
        fieldTypes.find(f => f.value === type)?.label ?? type;
    const setLimit = (k: keyof AttributeLimits, v: string) =>
        setForm(f => ({...f, limits: {...f.limits, [k]: v}}));
    const limitErrors = {
        length: supportsLengthLimits(form.type)
            ? limitRangeError(
                  form.limits.minLength,
                  form.limits.maxLength,
                  true
              )
            : undefined,
        value: supportsValueLimits(form.type)
            ? limitRangeError(form.limits.minValue, form.limits.maxValue, false)
            : undefined,
        entries: form.multiple
            ? limitRangeError(
                  form.limits.minEntries,
                  form.limits.maxEntries,
                  true
              )
            : undefined,
    };
    const limitErrorText = (error: LimitRangeError | undefined) =>
        error === 'order'
            ? t(
                  'attribute_def.limits.order',
                  'The minimum must not exceed the maximum'
              )
            : error === 'invalid'
              ? t(
                    'attribute_def.limits.invalid',
                    'Whole numbers only, 0 or more, and a maximum of 1 or more'
                )
              : undefined;

    /**
     * Asks to confirm a type change, which converts the existing values.
     * Resolves to the reindexAssets input, null when cancelled.
     */
    const confirmTypeChange = async (
        from: string,
        to: string
    ): Promise<boolean | null> => {
        const reindex = {current: true};
        const confirmed = await confirm({
            title: t(
                'attribute_def.type_change_title',
                'Change the type from {{from}} to {{to}}?',
                {from: typeLabel(from), to: typeLabel(to)}
            ),
            description:
                to === AttributeType.Entity
                    ? t(
                          'attribute_def.type_change_to_entity',
                          'The existing values become entities of the chosen list, created when missing.'
                      )
                    : from === AttributeType.Entity
                      ? t(
                            'attribute_def.type_change_from_entity',
                            'The entities are replaced by their text value.'
                        )
                      : t(
                            'attribute_def.type_change_values',
                            'The existing values are kept and read in the new type.'
                        ),
            confirmLabel: t(
                'attribute_def.type_change_confirm',
                'Change the type'
            ),
            children: (
                <ReindexAssetsField
                    onChange={v => {
                        reindex.current = v;
                    }}
                />
            ),
        });

        return confirmed ? reindex.current : null;
    };

    /**
     * Asks whether to check the existing values against the changed limits.
     * Resolves to the answer, null when the save is cancelled.
     */
    const confirmLimitsChange = async (): Promise<boolean | null> => {
        const revalidate = {current: false};
        const confirmed = await confirm({
            title: t(
                'attribute_def.limits.change_title',
                'Save the new limits?'
            ),
            description: t(
                'attribute_def.limits.change_description',
                'The limits apply to the values written from now on: the existing values are left as they are.'
            ),
            confirmLabel: t('common.save', 'Save'),
            children: (
                <RevalidateValuesField
                    onChange={v => {
                        revalidate.current = v;
                    }}
                />
            ),
        });

        return confirmed ? revalidate.current : null;
    };

    // The definition is saved by then: a failure here is told as its own
    const startRevalidation = async (id: string) => {
        try {
            const {valuesRevalidationTaskId} =
                await revalidateAttributeValues(id);
            if (valuesRevalidationTaskId) {
                notifyValuesTask(
                    t(
                        'attribute_def.limits.revalidate_started',
                        'Checking the existing values in the background'
                    ),
                    valuesRevalidationTaskId
                );
            }
        } catch (e: any) {
            toast.error(
                t(
                    'attribute_def.limits.revalidate_failed',
                    'The attribute is saved, but the check of the existing values could not be started'
                ),
                {description: e?.message}
            );
        }
    };

    const save = async () => {
        let reindexAssets: boolean | undefined;
        if (d && form.type !== d.type) {
            const answer = await confirmTypeChange(d.type, form.type);
            if (answer === null) {
                return;
            }
            reindexAssets = answer;
        }

        // The limits the saved definition applies, the others being cleared
        const limits = effectiveLimits({
            type: form.type as AttributeType,
            multiple: form.multiple,
            ...parseLimits(form.limits),
        });
        let revalidate = false;
        if (
            d &&
            // Its values are migrated in the background, then read in the new type
            d.type !== AttributeType.Entity &&
            form.type !== AttributeType.Entity &&
            limitFields.some(k => limits[k] !== effectiveLimits(d)[k])
        ) {
            const answer = await confirmLimitsChange();
            if (answer === null) {
                return;
            }
            revalidate = answer;
        }

        setSaving(true);
        try {
            const data: Partial<AttributeDefinition> = {
                name: form.name,
                translations: {name: form.translations},
                slug: form.slug || undefined,
                type: form.type as AttributeType,
                enabled: form.enabled,
                policy: form.policy || null,
                entityList:
                    form.type === AttributeType.Entity
                        ? form.entityList || null
                        : null,
                ...(form.type === AttributeType.Entity
                    ? hierarchyBindingData(form.hierarchy)
                    : {}),
                target: Number(form.target) as AssetType,
                searchable: form.searchable,
                editable: form.editable,
                editableInGui: form.editableInGui,
                sortable: form.sortable,
                suggest: form.suggest,
                annotationsEnabled: form.annotationsEnabled,
                translatable: form.translatable,
                multiple: form.multiple,
                allowInvalid: form.allowInvalid,
                ...sentLimits(form.type, form.multiple, limits),
                facetEnabled: form.facetEnabled,
                fallback: form.fallback,
                initialValues: form.initialValues,
                readFromMetadata: form.readFromMetadata,
                writeMetadata: form.writeMetadata,
                writeMetadataRenditions: form.writeAllRenditions
                    ? []
                    : form.writeMetadataRenditions,
                fillFromName: form.fillFromName,
                useAsName: form.useAsName,
                namePriority:
                    form.useAsName && form.namePriority !== ''
                        ? Number(form.namePriority)
                        : null,
                aiPrompt: aiPromptAttributeTypes.includes(form.type)
                    ? form.aiPrompt.trim() || null
                    : undefined,
                searchBoost: Number(form.searchBoost) || 1,
            };
            const saved = d
                ? await putAttributeDefinition(
                      d.id,
                      reindexAssets === undefined
                          ? data
                          : {...data, reindexAssets}
                  )
                : await postAttributeDefinition({
                      ...data,
                      workspace: iri(EntityName.Workspace, workspace.id),
                  });
            toast.success(t('attribute_def.saved', 'Attribute saved'));
            markSaved();
            onSaved(saved);
            if (revalidate) {
                await startRevalidation(saved.id);
            }
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setSaving(false);
        }
    };

    const flag = (
        k: keyof typeof form,
        label: string,
        opts: {disabled?: boolean; description?: string} = {}
    ) => (
        <LabeledControl
            key={k}
            label={label}
            description={opts.disabled ? opts.description : undefined}
        >
            <Checkbox
                checked={!!form[k]}
                disabled={opts.disabled}
                onCheckedChange={v => set(k, (v === true) as never)}
            />
        </LabeledControl>
    );

    return (
        <div className="space-y-4">
            <TranslatableField
                label={t('common.name', 'Name')}
                value={form.name}
                onChange={v => set('name', v)}
                translations={form.translations}
                onTranslationsChange={v => set('translations', v)}
                locales={locales}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <FormRow
                    label={t('attribute_def.slug', 'Slug')}
                    help={t(
                        'attribute_def.slug_help',
                        'Generated from the name when empty'
                    )}
                >
                    <Input
                        value={form.slug}
                        onChange={e => set('slug', e.target.value)}
                        className="font-mono"
                    />
                </FormRow>
                <FormRow
                    label={t('attribute_def.type', 'Type')}
                    help={
                        !d || fieldTypesLoading
                            ? undefined
                            : typeLocked
                              ? t(
                                    'attribute_def.type_change_none',
                                    'This type cannot be changed'
                                )
                              : t(
                                    'attribute_def.type_change_help',
                                    'Only the types the existing values can be converted to are offered.'
                                )
                    }
                >
                    <SimpleSelect
                        value={form.type}
                        onValueChange={v =>
                            setForm(f => ({
                                ...f,
                                type: v as AttributeType,
                                // An entity attribute is translated through its entity list
                                translatable:
                                    v === AttributeType.Entity
                                        ? false
                                        : f.translatable,
                            }))
                        }
                        options={typeOptions}
                        disabled={typeLocked}
                    />
                </FormRow>
                <FormRow label={t('attribute_def.policy', 'Policy')}>
                    <SimpleSelect
                        value={form.policy || '__none'}
                        onValueChange={v =>
                            set('policy', v === '__none' ? '' : v)
                        }
                        options={[
                            {value: '__none', label: t('common.none', 'None')},
                            ...policies.map(p => ({
                                value: p['@id'],
                                label: p.name,
                            })),
                        ]}
                    />
                </FormRow>
                {form.type === AttributeType.Entity ? (
                    <FormRow
                        label={t('attribute_def.entity_list', 'Entity list')}
                    >
                        <EntityListSelect
                            workspaceId={workspace.id}
                            useIri
                            value={form.entityList || undefined}
                            onChange={v => set('entityList', v ?? '')}
                            placeholder={t('common.none', 'None')}
                        />
                    </FormRow>
                ) : null}
                {form.type === AttributeType.Entity && form.entityList ? (
                    <HierarchyBindingFields
                        entityList={form.entityList}
                        value={form.hierarchy}
                        onChange={v => set('hierarchy', v)}
                    />
                ) : null}
                <FormRow label={t('attribute_def.target', 'Applies to')}>
                    <SimpleSelect
                        value={form.target}
                        onValueChange={v => set('target', v)}
                        options={[
                            {
                                value: String(AssetType.Asset),
                                label: t('asset_type.asset', 'Assets'),
                            },
                            {
                                value: String(AssetType.Story),
                                label: t('asset_type.story', 'Stories'),
                            },
                            {
                                value: String(AssetType.Both),
                                label: t(
                                    'asset_type.both',
                                    'Assets and stories'
                                ),
                            },
                        ]}
                    />
                </FormRow>
                <FormRow
                    label={t('attribute_def.search_boost', 'Search boost')}
                >
                    <Input
                        type="number"
                        step="0.1"
                        value={form.searchBoost}
                        onChange={e => set('searchBoost', e.target.value)}
                    />
                </FormRow>
            </div>
            <div className="grid gap-2 sm:grid-cols-2">
                <LabeledControl label={t('common.enabled', 'Enabled')}>
                    <Switch
                        checked={form.enabled}
                        onCheckedChange={v => set('enabled', v)}
                    />
                </LabeledControl>
                {flag(
                    'searchable',
                    t('attribute_def.searchable', 'Searchable')
                )}
                {flag('editable', t('attribute_def.editable', 'Editable'))}
                {flag(
                    'editableInGui',
                    t(
                        'attribute_def.editable_in_gui',
                        'Editable in the interface'
                    ),
                    {
                        disabled: !form.editable,
                        description: t(
                            'attribute_def.editable_in_gui_help',
                            'Requires Editable'
                        ),
                    }
                )}
                {flag('sortable', t('attribute_def.sortable', 'Sortable'))}
                {flag(
                    'suggest',
                    t('attribute_def.suggest', 'Used in suggestions')
                )}
                {flag(
                    'translatable',
                    t('attribute_def.translatable', 'Translatable'),
                    {
                        disabled:
                            form.type === AttributeType.Entity &&
                            !form.translatable,
                        description: t(
                            'attribute_def.translatable_entity_help',
                            'Entity translations come from the entity list'
                        ),
                    }
                )}
                {flag(
                    'multiple',
                    t('attribute_def.multiple_values', 'Multiple values'),
                    {
                        disabled:
                            (form.fillFromName || form.useAsName) &&
                            !form.multiple,
                        description: t(
                            'attribute_def.multiple_fill_from_name_help',
                            'Not available for an attribute used as name'
                        ),
                    }
                )}
                {flag(
                    'allowInvalid',
                    t('attribute_def.allow_invalid', 'Allow invalid values')
                )}
                {flag('facetEnabled', t('attribute_def.facet', 'Facet'))}
                {flag(
                    'annotationsEnabled',
                    t(
                        'attribute_def.annotations_enabled',
                        'Annotations enabled'
                    )
                )}
                {flag(
                    'fillFromName',
                    t('attribute_def.fill_from_name', 'Fill from asset name'),
                    {
                        disabled: form.multiple && !form.fillFromName,
                        description: t(
                            'attribute_def.fill_from_name_multiple_help',
                            'Not available for multiple values attributes'
                        ),
                    }
                )}
                {flag(
                    'useAsName',
                    t('attribute_def.use_as_name', 'Use as name'),
                    {
                        disabled: form.multiple && !form.useAsName,
                        description: t(
                            'attribute_def.fill_from_name_multiple_help',
                            'Not available for multiple values attributes'
                        ),
                    }
                )}
            </div>
            {supportsLengthLimits(form.type) ? (
                <LimitRangeFields
                    minLabel={t(
                        'attribute_def.limits.min_length',
                        'Minimum length'
                    )}
                    maxLabel={t(
                        'attribute_def.limits.max_length',
                        'Maximum length'
                    )}
                    help={t(
                        'attribute_def.limits.length_help',
                        'Number of characters of a value'
                    )}
                    min={form.limits.minLength}
                    max={form.limits.maxLength}
                    onMinChange={v => setLimit('minLength', v)}
                    onMaxChange={v => setLimit('maxLength', v)}
                    error={limitErrorText(limitErrors.length)}
                    integer
                />
            ) : null}
            {supportsValueLimits(form.type) ? (
                <LimitRangeFields
                    minLabel={t(
                        'attribute_def.limits.min_value',
                        'Minimum value'
                    )}
                    maxLabel={t(
                        'attribute_def.limits.max_value',
                        'Maximum value'
                    )}
                    min={form.limits.minValue}
                    max={form.limits.maxValue}
                    onMinChange={v => setLimit('minValue', v)}
                    onMaxChange={v => setLimit('maxValue', v)}
                    error={limitErrorText(limitErrors.value)}
                />
            ) : null}
            {form.multiple ? (
                <LimitRangeFields
                    minLabel={t(
                        'attribute_def.limits.min_entries',
                        'Minimum number of values'
                    )}
                    maxLabel={t(
                        'attribute_def.limits.max_entries',
                        'Maximum number of values'
                    )}
                    help={t(
                        'attribute_def.limits.min_entries_help',
                        'With a minimum, the attribute becomes mandatory when an asset is created.'
                    )}
                    min={form.limits.minEntries}
                    max={form.limits.maxEntries}
                    onMinChange={v => setLimit('minEntries', v)}
                    onMaxChange={v => setLimit('maxEntries', v)}
                    error={limitErrorText(limitErrors.entries)}
                    integer
                />
            ) : null}
            {form.useAsName ? (
                <FormRow
                    label={t('attribute_def.name_priority', 'Name priority')}
                >
                    <Input
                        type="number"
                        value={form.namePriority}
                        onChange={e => set('namePriority', e.target.value)}
                        className="w-32"
                    />
                </FormRow>
            ) : null}
            {aiPromptAttributeTypes.includes(form.type) ? (
                <FormRow
                    label={t('attribute_def.ai_prompt', 'AI prompt')}
                    help={t(
                        'attribute_def.ai_prompt_help',
                        'Instructions given to the AI describer integration to fill this attribute'
                    )}
                >
                    <Textarea
                        value={form.aiPrompt}
                        onChange={e => set('aiPrompt', e.target.value)}
                        maxLength={4000}
                        rows={3}
                        placeholder={t(
                            'attribute_def.ai_prompt_placeholder',
                            'Describe the picture in two or three sentences'
                        )}
                    />
                </FormRow>
            ) : null}
            <div className="grid gap-3 sm:grid-cols-2">
                <FormRow
                    label={t(
                        'attribute_def.read_metadata',
                        'Read from metadata'
                    )}
                    help={t(
                        'attribute_def.read_metadata_help',
                        'The first tag found in the file initializes the attribute.'
                    )}
                >
                    <MetadataTagsField
                        value={form.readFromMetadata}
                        onChange={v => set('readFromMetadata', v)}
                        placeholder="IPTC:Headline"
                    />
                </FormRow>
                <FormRow
                    label={t('attribute_def.write_metadata', 'Write metadata')}
                    help={t(
                        'attribute_def.write_metadata_help',
                        'Tags into which the value is written when the asset is exported.'
                    )}
                >
                    <MetadataTagsField
                        value={form.writeMetadata}
                        onChange={v => set('writeMetadata', v)}
                        placeholder="XMP-dc:Title"
                        writableOnly
                    />
                </FormRow>
            </div>
            {form.writeMetadata.length > 0 ? (
                <div className="space-y-2">
                    <LabeledControl
                        label={t(
                            'attribute_def.write_all_renditions',
                            'Write metadata to all renditions'
                        )}
                    >
                        <Checkbox
                            checked={form.writeAllRenditions}
                            onCheckedChange={v =>
                                set('writeAllRenditions', v === true)
                            }
                        />
                    </LabeledControl>
                    {!form.writeAllRenditions ? (
                        <div className="pl-6">
                            <RenditionPicker
                                workspaceId={workspace.id}
                                multiple
                                value={form.writeMetadataRenditions}
                                onChange={v =>
                                    set('writeMetadataRenditions', v)
                                }
                            />
                        </div>
                    ) : null}
                </div>
            ) : null}
            <LocalizedCodeField
                label={t('attribute_def.fallback', 'Fallback')}
                help={t(
                    'attribute_def.fallback_help',
                    'Twig template resolved when the attribute has no value.'
                )}
                values={form.fallback}
                onChange={v => set('fallback', v)}
                locales={form.translatable ? locales : []}
                placeholder="{{ file.filename }}"
            />
            <LocalizedCodeField
                label={t('attribute_def.initial_values', 'Initial values')}
                help={t(
                    'attribute_def.initial_values_help',
                    'Twig template resolved to initialize this attribute when the asset is created.'
                )}
                values={form.initialValues}
                onChange={v => set('initialValues', v)}
                locales={form.translatable ? locales : []}
                placeholder="{{ file.filename }}"
            />
            {d?.lastErrors && d.lastErrors.length > 0 ? (
                <div className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-xs">
                    <div className="mb-1 font-semibold text-destructive">
                        {t('attribute_def.last_errors', 'Last errors')}
                    </div>
                    <ul className="space-y-0.5 font-mono">
                        {d.lastErrors.map((e, i) => (
                            <li key={i}>
                                {e.date}: {e.message}
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
            <div className="flex justify-end">
                <Button
                    onClick={save}
                    loading={saving}
                    disabled={
                        !form.name.trim() ||
                        (form.type === AttributeType.Entity &&
                            isHierarchyRangeInvalid(form.hierarchy)) ||
                        Object.values(limitErrors).some(Boolean)
                    }
                >
                    <SaveIcon /> {t('common.save', 'Save')}
                </Button>
            </div>
        </div>
    );
}

type FieldTypeOption = {
    value: string;
    label: string;
    /** The types a definition of this type can be changed to */
    changeableTo: string[];
};

/**
 * The current type of an existing definition, and those its values can be
 * converted to (the API refuses the other changes).
 */
function editableTypeOptions(
    fieldTypes: FieldTypeOption[],
    currentType: string
): FieldTypeOption[] {
    const current = fieldTypes.find(f => f.value === currentType);
    if (!current) {
        return [{value: currentType, label: currentType, changeableTo: []}];
    }

    return fieldTypes.filter(
        f => f === current || current.changeableTo.includes(f.value)
    );
}

function ReindexAssetsField({onChange}: {onChange: (v: boolean) => void}) {
    const {t} = useTranslation();
    const [checked, setChecked] = useState(true);

    return (
        <LabeledControl
            label={t(
                'attribute_def.type_change_reindex',
                'Reindex the assets now'
            )}
            description={
                checked
                    ? t(
                          'attribute_def.type_change_reindex_help',
                          'The assets are reindexed in the background: the search may be incomplete for a few moments.'
                      )
                    : t(
                          'attribute_def.type_change_no_reindex_help',
                          'Search, facets and sorting on this attribute stay incomplete until the next full reindex.'
                      )
            }
        >
            <Checkbox
                checked={checked}
                onCheckedChange={v => {
                    setChecked(v === true);
                    onChange(v === true);
                }}
            />
        </LabeledControl>
    );
}

function RevalidateValuesField({onChange}: {onChange: (v: boolean) => void}) {
    const {t} = useTranslation();
    const [checked, setChecked] = useState(false);

    return (
        <LabeledControl
            label={t(
                'attribute_def.limits.revalidate',
                'Check the existing values in the background'
            )}
            description={t(
                'attribute_def.limits.revalidate_help',
                'The values out of the limits are flagged as invalid and leave the search; those back within them are restored. None is changed or removed.'
            )}
        >
            <Checkbox
                checked={checked}
                onCheckedChange={v => {
                    setChecked(v === true);
                    onChange(v === true);
                }}
            />
        </LabeledControl>
    );
}

type LimitInputs = Record<keyof AttributeLimits, string>;

/** The limits of a definition as typed: empty without bound */
function limitInputs(d?: AttributeDefinition): LimitInputs {
    return Object.fromEntries(
        limitFields.map(k => [k, d?.[k]?.toString() ?? ''])
    ) as LimitInputs;
}

function parseLimits(inputs: LimitInputs): Required<AttributeLimits> {
    return Object.fromEntries(
        limitFields.map(k => [
            k,
            inputs[k].trim() !== '' ? Number(inputs[k]) : null,
        ])
    ) as Required<AttributeLimits>;
}

/**
 * The limits sent with a definition: the ones its type and "Multiple values"
 * give a meaning to, an emptied bound as null. The API clears the others.
 */
function sentLimits(
    type: string,
    multiple: boolean,
    limits: Required<AttributeLimits>
): AttributeLimits {
    return {
        ...(supportsLengthLimits(type)
            ? {minLength: limits.minLength, maxLength: limits.maxLength}
            : {}),
        ...(supportsValueLimits(type)
            ? {minValue: limits.minValue, maxValue: limits.maxValue}
            : {}),
        ...(multiple
            ? {minEntries: limits.minEntries, maxEntries: limits.maxEntries}
            : {}),
    };
}

type LimitRangeError = 'order' | 'invalid';

/**
 * What the API would refuse in a pair of bounds: lengths and numbers of
 * values are whole numbers, 0 or more, with a maximum of 1 or more.
 */
function limitRangeError(
    min: string,
    max: string,
    integer: boolean
): LimitRangeError | undefined {
    const bounds = [min, max]
        .map(v => v.trim())
        .map(v => (v !== '' ? Number(v) : null));
    if (
        bounds.some(
            v =>
                v !== null &&
                (!Number.isFinite(v) ||
                    (integer && (!Number.isInteger(v) || v < 0)))
        ) ||
        (integer && bounds[1] !== null && bounds[1] < 1)
    ) {
        return 'invalid';
    }

    return bounds[0] !== null && bounds[1] !== null && bounds[0] > bounds[1]
        ? 'order'
        : undefined;
}

function LimitRangeFields({
    minLabel,
    maxLabel,
    help,
    min,
    max,
    onMinChange,
    onMaxChange,
    error,
    integer = false,
}: {
    minLabel: string;
    maxLabel: string;
    help?: string;
    min: string;
    max: string;
    onMinChange: (v: string) => void;
    onMaxChange: (v: string) => void;
    error?: string;
    integer?: boolean;
}) {
    const numberProps = integer
        ? {min: 0, step: 1, inputMode: 'numeric' as const}
        : {step: 'any', inputMode: 'decimal' as const};

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <FormRow label={minLabel} help={help} error={error}>
                <Input
                    type="number"
                    {...numberProps}
                    value={min}
                    onChange={e => onMinChange(e.target.value)}
                    aria-invalid={!!error || undefined}
                />
            </FormRow>
            <FormRow label={maxLabel}>
                <Input
                    type="number"
                    {...numberProps}
                    value={max}
                    onChange={e => onMaxChange(e.target.value)}
                    aria-invalid={!!error || undefined}
                />
            </FormRow>
        </div>
    );
}

function CopyValuesField({onChange}: {onChange: (v: boolean) => void}) {
    const {t} = useTranslation();
    const [checked, setChecked] = useState(false);

    return (
        <LabeledControl
            label={t('attribute_def.duplicate_values', 'Copy the asset values')}
            description={t(
                'attribute_def.duplicate_values_help',
                'The values and suggestions of every asset are copied to the new attribute, in the background.'
            )}
        >
            <Checkbox
                checked={checked}
                onCheckedChange={v => {
                    setChecked(v === true);
                    onChange(v === true);
                }}
            />
        </LabeledControl>
    );
}

/**
 * Per-locale templates, keyed by locale or `_` for all of them. Early
 * versions of this screen saved the latter under `fallback`.
 */
function localized(values?: Record<string, string> | null) {
    const {fallback, ...rest} = values ?? {};

    return fallback && !rest[NO_LOCALE]
        ? {...rest, [NO_LOCALE]: fallback}
        : rest;
}
