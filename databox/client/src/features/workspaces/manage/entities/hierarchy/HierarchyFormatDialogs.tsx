'use client';

import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import type {TFunction} from 'i18next';
import {ArrowRightIcon, DownloadIcon} from 'lucide-react';
import type {EntityList} from '@/types/api';
import {exportEntityHierarchy, exportEntityList} from '@/lib/api/metadata';
import {RadioGroup, RadioGroupItem} from '@alchemy/ui/ui/controls';
import {Label} from '@alchemy/ui/ui/input';
import {type ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {FormDialog} from '@alchemy/ui/modals/FormDialog';
import {downloadUrl} from '@alchemy/ui/utils/misc';
import {TABULATED_FORMAT} from '../dialogs';

/** The formats of a hierarchy: the CSV of the parents, or the indented text */
export type HierarchyFormat = 'csv' | typeof TABULATED_FORMAT;

function FormatSelect({
    value,
    onChange,
    t,
}: {
    value: HierarchyFormat;
    onChange: (format: HierarchyFormat) => void;
    t: TFunction;
}) {
    const options: {value: HierarchyFormat; label: string; help: string}[] = [
        {
            value: 'csv',
            label: t('entity_hierarchy.format_csv', 'CSV'),
            help: t(
                'entity_hierarchy.format_csv_help',
                'One row per entity, with its parent and its values.'
            ),
        },
        {
            value: TABULATED_FORMAT,
            label: t('entity_hierarchy.format_tabulated', 'Tabulated text'),
            help: t(
                'entity_hierarchy.format_tabulated_help',
                'One entity per line, indented under its parent.'
            ),
        },
    ];

    return (
        <div>
            <Label className="mb-2">
                {t('entity_hierarchy.format', 'Format')}
            </Label>
            <RadioGroup
                aria-label={t('entity_hierarchy.format', 'Format')}
                value={value}
                onValueChange={v => onChange(v as HierarchyFormat)}
                className="space-y-2"
            >
                {options.map(o => (
                    <label
                        key={o.value}
                        className="flex cursor-pointer items-start gap-2 text-sm"
                    >
                        <RadioGroupItem
                            value={o.value}
                            className="mt-0.5"
                            aria-label={o.label}
                        />
                        <span>
                            <span className="font-medium">{o.label}</span>
                            <span className="block text-xs text-muted-foreground">
                                {o.help}
                            </span>
                        </span>
                    </label>
                ))}
            </RadioGroup>
        </div>
    );
}

/** Downloads the hierarchy of the list in the chosen format */
export function ExportHierarchyDialog({
    open,
    onOpenChange,
    list,
}: ModalProps & {list: EntityList}) {
    const {t} = useTranslation();
    const [format, setFormat] = useState<HierarchyFormat>('csv');

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                'entity_hierarchy.export_title',
                'Export the hierarchy of "{{name}}"',
                {name: list.name}
            )}
            submitLabel={t('entity.export', 'Export')}
            submitIcon={<DownloadIcon />}
            bodyClassName="space-y-3"
            onSubmit={async () => {
                const {blob, filename} =
                    format === TABULATED_FORMAT
                        ? await exportEntityList(list.id, {
                              format: TABULATED_FORMAT,
                          })
                        : await exportEntityHierarchy(list.id);
                downloadUrl(URL.createObjectURL(blob), filename);
            }}
        >
            <FormatSelect value={format} onChange={setFormat} t={t} />
        </FormDialog>
    );
}

/** Chooses the format of the file to import, then its import dialog opens */
export function ImportHierarchyFormatDialog({
    open,
    onOpenChange,
    list,
    onChoose,
}: ModalProps & {
    list: EntityList;
    onChoose: (format: HierarchyFormat) => void;
}) {
    const {t} = useTranslation();
    const [format, setFormat] = useState<HierarchyFormat>('csv');

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                'entity_hierarchy.import_into_title',
                'Import the hierarchy of "{{name}}"',
                {name: list.name}
            )}
            submitLabel={t('entity_hierarchy.import_continue', 'Continue')}
            submitIcon={<ArrowRightIcon />}
            bodyClassName="space-y-3"
            // Not awaited: the chosen dialog opens once this one closes
            onSubmit={() => {
                onChoose(format);
            }}
        >
            <FormatSelect value={format} onChange={setFormat} t={t} />
        </FormDialog>
    );
}
