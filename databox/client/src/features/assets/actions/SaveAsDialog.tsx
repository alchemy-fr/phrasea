'use client';

import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import {toast} from 'sonner';
import type {
    ApiFile,
    Asset,
    AssetFileVersion,
    AttributeRestoreResult,
} from '@/types/api';
import {AssetType} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {FormDialog} from '@alchemy/ui/modals/FormDialog';
import {FormRow, Input} from '@alchemy/ui/ui/input';
import {
    Checkbox,
    LabeledControl,
    RadioGroup,
    RadioGroupItem,
} from '@alchemy/ui/ui/controls';
import {toastError} from '@alchemy/ui/utils/errors';
import {
    CollectionTreePicker,
    TreeSelection,
} from '@/components/form/CollectionTreePicker';
import {postRendition} from '@/lib/api/misc';
import {RenditionDefinitionSelect} from '@/components/form/selects';
import {destinationToAssetProps, patchAsset, postAsset} from '@/lib/api/assets';
import {useAssetStore} from '@/features/assets/assetStore';
import {AssetEvent, EventCategory, track} from '@/lib/analytics/events';
import {restoreAttributes} from '@/lib/api/attributeVersions';
import {
    RestoreSummary,
    useRestoredAttributesRefresh,
} from '@/features/attributes/versions/RestoreAttributesDialog';

type Mode = 'new_asset' | 'rendition' | 'replace_source';

/**
 * "Save as" a stored file (source, version or rendition): create a new asset,
 * use it as a rendition of the current asset, or replace the source file.
 * Replacing the source by a file version may also restore the attributes the
 * asset had with this file (until the date of the version).
 */
export function SaveAsDialog({
    open,
    onOpenChange,
    resolve,
    asset,
    file,
    fileVersion,
    onComplete,
}: ModalProps<Mode> & {
    asset: Asset;
    file: ApiFile;
    /** The file version `file` comes from */
    fileVersion?: AssetFileVersion;
    onComplete?: () => void;
}) {
    const {t} = useTranslation();
    const [mode, setMode] = useState<Mode>('new_asset');
    const [name, setName] = useState(`${asset.name ?? ''} - copy`);
    const [destination, setDestination] = useState<TreeSelection>();
    const [definitionId, setDefinitionId] = useState<string>();
    const update = useAssetStore(s => s.update);
    const refreshAttributes = useRestoredAttributesRefresh();
    const canRestoreAttributes =
        !!fileVersion && !!asset.capabilities.attributeHistory;
    const [withAttributes, setWithAttributes] = useState(false);
    const [attributesPreview, setAttributesPreview] =
        useState<AttributeRestoreResult>();
    const restoreWithAttributes =
        mode === 'replace_source' && canRestoreAttributes && withAttributes;

    const attributesInput = () => ({
        date: fileVersion!.createdAt,
        assets: [asset.id],
    });

    const toggleAttributes = async (checked: boolean) => {
        setWithAttributes(checked);
        setAttributesPreview(undefined);
        if (checked) {
            try {
                setAttributesPreview(
                    await restoreAttributes({
                        ...attributesInput(),
                        dryRun: true,
                    })
                );
            } catch (e) {
                toastError(e);
            }
        }
    };

    const submit = async () => {
        if (mode === 'new_asset') {
            await postAsset({
                name,
                ...destinationToAssetProps(destination!.iri),
                sourceFileId: file.id,
                relationship: {
                    source: asset.id,
                    type: 'save_as',
                    sourceFile: file.id,
                },
            });
            toast.success(t('asset.save_as.created', 'New asset created'));
        } else if (mode === 'rendition') {
            await postRendition({
                assetId: asset.id,
                definitionId: definitionId!,
                sourceFileId: file.id,
                substituted: true,
                force: true,
            });
            toast.success(t('asset.save_as.rendition_done', 'Rendition saved'));
        } else {
            const updated = await patchAsset(asset.id, {
                sourceFileId: file.id,
            });
            update(updated);
            toast.success(t('asset.replace.done', 'Source file replaced'));
            if (restoreWithAttributes) {
                try {
                    const result = await restoreAttributes(attributesInput());
                    await refreshAttributes();
                    toast.success(
                        t(
                            'attribute_restore.done',
                            '{{count}} attributes restored',
                            {count: result.changes}
                        )
                    );
                } catch {
                    toast.error(
                        t(
                            'asset.save_as.restore_attributes_failed',
                            'The source file was replaced, but not the attributes.'
                        )
                    );
                }
            }
        }
        track(EventCategory.Asset, AssetEvent.SaveAs, {name: mode});
        onComplete?.();
        resolve?.(mode);
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            size="md"
            title={t('asset.save_as.title', 'Save file as…')}
            submitLabel={t('common.save', 'Save')}
            canSubmit={
                (mode !== 'new_asset' || !!destination) &&
                (mode !== 'rendition' || !!definitionId) &&
                (!restoreWithAttributes || !!attributesPreview)
            }
            bodyClassName="space-y-4"
            onSubmit={submit}
        >
            <RadioGroup
                aria-label={t('asset.save_as.mode', 'Save as')}
                value={mode}
                onValueChange={v => setMode(v as Mode)}
                className="space-y-2"
            >
                <label className="flex items-center gap-2 text-sm">
                    <RadioGroupItem value="new_asset" />{' '}
                    {t('asset.save_as.new_asset', 'New asset')}
                </label>
                <label className="flex items-center gap-2 text-sm">
                    <RadioGroupItem value="rendition" />{' '}
                    {t('asset.save_as.rendition', 'Rendition of this asset')}
                </label>
                {asset.capabilities.edit ? (
                    <label className="flex items-center gap-2 text-sm">
                        <RadioGroupItem value="replace_source" />{' '}
                        {t(
                            'asset.save_as.replace_source',
                            'Replace source file of this asset'
                        )}
                    </label>
                ) : null}
            </RadioGroup>
            {mode === 'new_asset' ? (
                <>
                    <FormRow label={t('common.name', 'Name')}>
                        <Input
                            value={name}
                            onChange={e => setName(e.target.value)}
                        />
                    </FormRow>
                    <CollectionTreePicker
                        value={destination}
                        onChange={setDestination}
                        requireCapability="createAsset"
                        allowCreate
                    />
                </>
            ) : null}
            {mode === 'replace_source' && canRestoreAttributes ? (
                <div className="space-y-2">
                    <LabeledControl
                        label={t(
                            'asset.save_as.restore_attributes',
                            'Also restore the attributes as they were with this file'
                        )}
                    >
                        <Checkbox
                            data-testid="save-as-restore-attributes"
                            checked={withAttributes}
                            onCheckedChange={v =>
                                void toggleAttributes(v === true)
                            }
                        />
                    </LabeledControl>
                    {withAttributes && attributesPreview ? (
                        <RestoreSummary result={attributesPreview} />
                    ) : null}
                </div>
            ) : null}
            {mode === 'rendition' ? (
                <FormRow
                    label={t(
                        'asset.save_as.rendition_definition',
                        'Rendition definition'
                    )}
                >
                    <RenditionDefinitionSelect
                        workspaceId={asset.workspace.id}
                        assetId={asset.id}
                        target={
                            asset.storyCollection
                                ? AssetType.Story
                                : AssetType.Asset
                        }
                        substitutableOnly
                        value={definitionId}
                        onChange={setDefinitionId}
                        placeholder={t('common.select', 'Select…')}
                    />
                </FormRow>
            ) : null}
        </FormDialog>
    );
}
