'use client';

import {useMemo, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQueryClient} from '@tanstack/react-query';
import {UploadIcon} from 'lucide-react';
import {toast} from 'sonner';
import type {EntityList} from '@/types/api';
import {
    importEntityHierarchy,
    importEntityList,
    type EntityHierarchyImportReport,
} from '@/lib/api/metadata';
import {Button} from '@alchemy/next-ui/ui/button';
import {FormRow, Input, Textarea} from '@alchemy/next-ui/ui/input';
import {getErrorMessage} from '@alchemy/next-ui/utils/errors';
import {FormDialog} from '@alchemy/next-ui/modals/FormDialog';
import type {ModalProps} from '@alchemy/next-ui/modals/ModalProvider';
import {hierarchyQueryKey} from './EntityTree';
import {ImportProgress, previewLines, useImportProgress} from '../dialogs';

/** The import format of the hierarchy CSV (HierarchyCsvImporter) */
const HIERARCHY_CSV_FORMAT = 'hierarchy_csv';

/**
 * Places existing entities from a CSV (entity_external_id, parent_external_id),
 * the children of a parent in the order of the rows; the columns of the values
 * CSV (value, emoji, color, status, translation_<locale>) update them, and an
 * unknown entity is created. A dry run reports
 * the rejected or ambiguous rows first; the import then runs in the
 * background, as the other import formats, the rejected rows being skipped.
 */
export function ImportEntityHierarchyDialog({
    open,
    onOpenChange,
    list,
}: ModalProps & {list: EntityList}) {
    const {t} = useTranslation();
    const queryClient = useQueryClient();
    const [data, setData] = useState('');
    // A loaded file is only previewed, read-only, when it is long
    const [fromFile, setFromFile] = useState(false);
    const preview = useMemo(
        () => (fromFile ? previewLines(data) : undefined),
        [fromFile, data]
    );
    const [report, setReport] = useState<EntityHierarchyImportReport>();
    const [checking, setChecking] = useState(false);
    const [error, setError] = useState<string>();
    const {progress, run} = useImportProgress();
    const changeData = (value: string, file: boolean) => {
        setData(value);
        setFromFile(file);
        setReport(undefined);
        setError(undefined);
    };

    const check = async () => {
        setChecking(true);
        try {
            setReport(await importEntityHierarchy(list.id, data, true));
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setChecking(false);
        }
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            size="lg"
            dirty={!!data}
            title={t('entity_hierarchy.import_title', 'Import the hierarchy')}
            submitLabel={t('entity_hierarchy.import_submit', 'Import')}
            submitIcon={<UploadIcon />}
            canSubmit={!!report && report.applied > 0}
            footerStart={
                <Button
                    variant="outline"
                    loading={checking}
                    disabled={!data.trim()}
                    onClick={check}
                >
                    {t('entity_hierarchy.import_check', 'Check')}
                </Button>
            }
            onSubmit={async () => {
                try {
                    await run(onProgress =>
                        importEntityList(list.id, HIERARCHY_CSV_FORMAT, data, {
                            onProgress,
                        })
                    );
                } catch (e) {
                    setError(getErrorMessage(e));

                    return false;
                }
                toast.success(
                    t(
                        'entity_hierarchy.imported',
                        '{{count}} entities placed',
                        {
                            count: report?.applied ?? 0,
                        }
                    )
                );
                await Promise.all([
                    queryClient.invalidateQueries({
                        queryKey: hierarchyQueryKey(list.id),
                    }),
                    // The values table: created and updated entities
                    queryClient.invalidateQueries({
                        queryKey: ['attribute-entities'],
                    }),
                ]);
            }}
        >
            <FormRow
                label="CSV"
                help={t(
                    'entity_hierarchy.import_help',
                    'Columns: entity_external_id, parent_external_id (empty: the top level), and optionally those of the values import (value, emoji, color, status, translation_<locale>), which update the entity. An unknown entity is created (a value is then required, or placeholder at 1). The children of a parent take the order of the rows. Entities without external ID may be referenced by their ID.'
                )}
            >
                <div className="space-y-2">
                    <Input
                        type="file"
                        accept=".csv,text/csv,text/plain"
                        onChange={async e => {
                            const f = e.target.files?.[0];
                            if (f) {
                                changeData(await f.text(), true);
                            }
                        }}
                        data-testid="hierarchy-csv-file"
                    />
                    <Textarea
                        rows={10}
                        className="font-mono text-xs"
                        value={preview ?? data}
                        readOnly={preview !== undefined}
                        onChange={e => changeData(e.target.value, false)}
                        data-testid="hierarchy-csv-data"
                    />
                </div>
            </FormRow>
            <ImportProgress progress={progress} />
            {error ? (
                <pre
                    className="max-h-40 overflow-auto rounded-md border border-destructive/50 bg-destructive/10 p-2 text-xs whitespace-pre-wrap text-destructive"
                    data-testid="hierarchy-csv-error"
                >
                    {error}
                </pre>
            ) : null}
            {report ? (
                <div className="space-y-2 text-sm">
                    <p>
                        {t(
                            'entity_hierarchy.import_report',
                            '{{count}} entities will be placed.',
                            {count: report.applied}
                        )}
                        {report.created > 0
                            ? ` ${t(
                                  'entity_hierarchy.import_report_created',
                                  '{{count}} of them will be created.',
                                  {count: report.created}
                              )}`
                            : null}
                    </p>
                    {report.rejected.length > 0 ? (
                        <ul className="max-h-48 list-disc overflow-auto pl-5 text-destructive">
                            {report.rejected.map((r, i) => (
                                <li key={i}>
                                    {t(
                                        'entity_hierarchy.import_rejected',
                                        'Line {{line}} ({{entity}}): {{reason}}',
                                        {
                                            line: r.line,
                                            entity: r.entity ?? '—',
                                            reason: r.reason,
                                        }
                                    )}
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </div>
            ) : null}
        </FormDialog>
    );
}
