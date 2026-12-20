'use client';

import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {SaveIcon} from 'lucide-react';
import {toast} from 'sonner';
import type {RenditionDefinition, RenditionPolicy} from '@/types/api';
import {AssetType, EntityName, RenditionBuildMode} from '@/types/api';
import type {WorkspaceTabProps} from '../WorkspaceManageRoute';
import {DefinitionManager} from '../DefinitionManager';
import {
    deleteRenditionDefinition,
    duplicateRenditionDefinition,
    getRenditionBuildReference,
    getRenditionDefinition,
    getRenditionDefinitions,
    getRenditionPolicies,
    postRenditionDefinition,
    putRenditionDefinition,
    sortRenditionDefinitions,
} from '@/lib/api/misc';
import {Button} from '@alchemy/ui/ui/button';
import {FormRow} from '@alchemy/ui/ui/input';
import {CodeEditor} from '@/components/form/code/CodeEditor';
import {Checkbox, LabeledControl, Switch} from '@alchemy/ui/ui/controls';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {Badge} from '@alchemy/ui/ui/misc';
import {ReferenceDetails} from '@/components/form/ReferenceDetails';
import {iri} from '@/lib/utils/iri';
import {useDirtyState} from '@alchemy/ui/navigation/unsavedChanges';
import {useInfiniteList} from '@/hooks/useInfiniteList';
import {RenditionDefinitionSelect} from '@/components/form/selects';
import {TranslatableField} from '@/components/form/TranslatableField';

export function RenditionDefinitionsTab({workspace}: WorkspaceTabProps) {
    const {t} = useTranslation();
    const queryClient = useQueryClient();
    const definitions = useInfiniteList<RenditionDefinition>({
        queryKey: ['rendition-definitions', 'manage', workspace.id],
        fetchPage: ({query, url, signal}) =>
            getRenditionDefinitions(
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
        queryKey: ['rendition-policies', workspace.id],
        queryFn: () => getRenditionPolicies(workspace.id),
    });

    return (
        <DefinitionManager<RenditionDefinition>
            fill
            items={definitions.items}
            loading={definitions.loading}
            error={definitions.error}
            onChanged={() =>
                queryClient.invalidateQueries({
                    queryKey: ['rendition-definitions'],
                })
            }
            onSort={sortRenditionDefinitions}
            query={definitions.query}
            onQueryChange={definitions.setQuery}
            hasMore={definitions.hasMore}
            loadingMore={definitions.loadingMore}
            onReachEnd={definitions.loadMore}
            complete={definitions.complete}
            onLoadAll={definitions.loadAll}
            getItem={getRenditionDefinition}
            itemQueryKey={['rendition-definitions', 'item']}
            renderItem={d => (
                <span className="block truncate">
                    {d.displayName ?? d.name}
                </span>
            )}
            renderItemDetails={d =>
                d.enabled === false ||
                d.useAsSource ||
                d.useAsMain ||
                d.useAsPreview ||
                d.useAsThumbnail ||
                d.useAsAnimatedThumbnail ||
                (d.buildFirst && d.buildMode === RenditionBuildMode.Custom) ? (
                    <>
                        {d.enabled === false ? (
                            <Badge variant="destructive">
                                {t('common.disabled', 'disabled')}
                            </Badge>
                        ) : null}
                        {d.useAsSource ? (
                            <Badge variant="secondary">source</Badge>
                        ) : null}
                        {d.useAsMain ? (
                            <Badge variant="secondary">main</Badge>
                        ) : null}
                        {d.useAsPreview ? (
                            <Badge variant="secondary">preview</Badge>
                        ) : null}
                        {d.useAsThumbnail ? (
                            <Badge variant="secondary">thumb</Badge>
                        ) : null}
                        {d.useAsAnimatedThumbnail ? (
                            <Badge variant="secondary">animated thumb</Badge>
                        ) : null}
                        {d.buildFirst &&
                        d.buildMode === RenditionBuildMode.Custom ? (
                            <Badge variant="outline">build first</Badge>
                        ) : null}
                    </>
                ) : null
            }
            onDuplicate={d => duplicateRenditionDefinition(d.id)}
            onDelete={d => deleteRenditionDefinition(d.id)}
            createLabel={t('rendition_def.create', 'New rendition')}
            renderForm={(d, onSaved) => (
                <DefinitionForm
                    key={d?.id ?? 'new'}
                    definition={d}
                    workspace={workspace}
                    policies={policies.data?.items ?? []}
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
    onSaved,
}: {
    definition?: RenditionDefinition;
    workspace: WorkspaceTabProps['workspace'];
    policies: RenditionPolicy[];
    onSaved: (d: RenditionDefinition) => void;
}) {
    const {t} = useTranslation();
    const [form, setForm] = useState({
        name: d?.name ?? '',
        translations: d?.translations?.name ?? {},
        policy:
            typeof d?.policy === 'string'
                ? d.policy
                : (d?.policy?.['@id'] ?? ''),
        parent:
            typeof d?.parent === 'string'
                ? d.parent
                : (d?.parent?.['@id'] ?? ''),
        target: String(d?.target ?? AssetType.Asset),
        buildMode: String(d?.buildMode ?? RenditionBuildMode.Custom),
        definition: d?.definition ?? '',
        substitutable: d?.substitutable ?? true,
        writeMetadata: d?.writeMetadata ?? false,
        useAsSource: d?.useAsSource ?? false,
        useAsMain: d?.useAsMain ?? false,
        useAsPreview: d?.useAsPreview ?? false,
        useAsThumbnail: d?.useAsThumbnail ?? false,
        useAsAnimatedThumbnail: d?.useAsAnimatedThumbnail ?? false,
        buildFirst: d?.buildFirst ?? false,
        enabled: d?.enabled ?? true,
    });
    const [saving, setSaving] = useState(false);
    const {markSaved} = useDirtyState(form);
    const reference = useQuery({
        queryKey: ['rendition-build-reference'],
        queryFn: getRenditionBuildReference,
        staleTime: Infinity,
    });
    const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) =>
        setForm(f => ({...f, [k]: v}));
    const customBuild = Number(form.buildMode) === RenditionBuildMode.Custom;
    const workspaceId = workspace.id;
    const locales = workspace.enabledLocales ?? [];

    const save = async () => {
        setSaving(true);
        try {
            const data: Partial<RenditionDefinition> = {
                name: form.name,
                translations: {name: form.translations},
                policy: form.policy || null,
                parent: form.parent || null,
                target: Number(form.target) as AssetType,
                buildMode: Number(form.buildMode) as RenditionBuildMode,
                definition: form.definition,
                substitutable: form.substitutable,
                writeMetadata: form.writeMetadata,
                useAsSource: form.useAsSource,
                useAsMain: form.useAsMain,
                useAsPreview: form.useAsPreview,
                useAsThumbnail: form.useAsThumbnail,
                useAsAnimatedThumbnail: form.useAsAnimatedThumbnail,
                // Hidden outside of the custom mode, it must not stay active
                buildFirst: customBuild && form.buildFirst,
                enabled: form.enabled,
            };
            const saved = d
                ? await putRenditionDefinition(d.id, data)
                : await postRenditionDefinition({
                      ...data,
                      workspace: iri(EntityName.Workspace, workspaceId),
                  });
            toast.success(
                t('rendition_def.saved', 'Rendition definition saved')
            );
            markSaved();
            onSaved(saved);
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setSaving(false);
        }
    };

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
                <FormRow
                    label={t(
                        'rendition_def.parent',
                        'Parent (source rendition)'
                    )}
                >
                    <RenditionDefinitionSelect
                        workspaceId={workspaceId}
                        useIri
                        exclude={d?.id}
                        value={form.parent || undefined}
                        onChange={v => set('parent', v ?? '')}
                        placeholder={t(
                            'rendition_def.parent_source',
                            'Source file'
                        )}
                    />
                </FormRow>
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
                <FormRow label={t('rendition_def.build_mode', 'Build mode')}>
                    <SimpleSelect
                        value={form.buildMode}
                        onValueChange={v => set('buildMode', v)}
                        options={[
                            {
                                value: String(RenditionBuildMode.None),
                                label: t(
                                    'rendition_def.build_none',
                                    'No automatic build'
                                ),
                            },
                            {
                                value: String(RenditionBuildMode.PickSource),
                                label: t(
                                    'rendition_def.build_pick_source',
                                    'Use the source file'
                                ),
                            },
                            {
                                value: String(RenditionBuildMode.Custom),
                                label: t(
                                    'rendition_def.build_custom',
                                    'Custom definition'
                                ),
                            },
                        ]}
                    />
                </FormRow>
            </div>
            <div className="grid gap-2 sm:grid-cols-2">
                {(
                    [
                        'substitutable',
                        'writeMetadata',
                        'useAsSource',
                        'useAsMain',
                        'useAsPreview',
                        'useAsThumbnail',
                        'useAsAnimatedThumbnail',
                    ] as const
                ).map(k => (
                    <LabeledControl
                        key={k}
                        label={
                            k === 'useAsSource'
                                ? t(
                                      'rendition_def.useAsSource',
                                      'Use as source'
                                  )
                                : k === 'useAsMain'
                                  ? t(
                                        'rendition_def.useAsMain',
                                        'Use as main (web display)'
                                    )
                                  : t(
                                        `rendition_def.${k}`,
                                        k
                                            .replace(/([A-Z])/g, ' $1')
                                            .toLowerCase()
                                    )
                        }
                        description={
                            k === 'useAsSource'
                                ? t(
                                      'rendition_def.useAsSource_help',
                                      'Given as the source of the assets: its policy decides who gets their source file. Only on a definition picking the source file, without parent'
                                  )
                                : k === 'useAsMain'
                                  ? t(
                                        'rendition_def.useAsMain_help',
                                        'Displayed by the asset viewer: must be readable by a web browser (a definition picking the source file gives it as is)'
                                    )
                                  : undefined
                        }
                    >
                        <Checkbox
                            checked={form[k]}
                            onCheckedChange={v => set(k, v === true)}
                        />
                    </LabeledControl>
                ))}
            </div>
            {customBuild ? (
                <LabeledControl
                    label={t('rendition_def.build_first', 'Build first')}
                    description={t(
                        'rendition_def.build_first_help',
                        'Built by the workers before the other renditions, with the renditions it is built from (e.g. the thumbnails)'
                    )}
                >
                    <Switch
                        checked={form.buildFirst}
                        onCheckedChange={v => set('buildFirst', v)}
                    />
                </LabeledControl>
            ) : null}
            <LabeledControl
                label={t('rendition_def.enabled', 'Enabled')}
                description={t(
                    'rendition_def.enabled_help',
                    'Disabled after 3 build errors: the rendition is no longer built. Enabling it again clears the errors.'
                )}
            >
                <Switch
                    checked={form.enabled}
                    onCheckedChange={v => set('enabled', v)}
                />
            </LabeledControl>
            {customBuild ? (
                <div className="space-y-2">
                    <FormRow
                        label={t(
                            'rendition_def.definition',
                            'Build definition (YAML)'
                        )}
                    >
                        <CodeEditor
                            mode="twig"
                            minLines={12}
                            value={form.definition}
                            onChange={v => set('definition', v)}
                        />
                    </FormRow>
                    {reference.data ? (
                        <ReferenceDetails
                            sections={reference.data.references}
                            title={t('rendition_def.reference', 'Reference')}
                        />
                    ) : null}
                </div>
            ) : null}
            {d?.lastErrors && d.lastErrors.length > 0 ? (
                <div className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-xs">
                    <div className="mb-1 font-semibold text-destructive">
                        {t('rendition_def.last_errors', 'Last errors')}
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
                    disabled={!form.name.trim()}
                >
                    <SaveIcon /> {t('common.save', 'Save')}
                </Button>
            </div>
        </div>
    );
}
