'use client';

import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQueryClient} from '@tanstack/react-query';
import {EyeIcon, HistoryIcon} from 'lucide-react';
import {toast} from 'sonner';
import type {
    AttributeRestoreInput,
    AttributeRestoreResult,
    Asset,
} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {FormDialog} from '@alchemy/ui/modals/FormDialog';
import {Button} from '@alchemy/ui/ui/button';
import {Checkbox, LabeledControl} from '@alchemy/ui/ui/controls';
import {FormRow, Input} from '@alchemy/ui/ui/input';
import {toastError} from '@alchemy/ui/utils/errors';
import {restoreAttributesAll} from '@/lib/api/attributeVersions';

/** The value of a `datetime-local` input, in the local time zone */
export function toDateTimeLocal(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** Invalidates what shows the attributes of assets, once restored */
export function useRestoredAttributesRefresh(): () => Promise<unknown> {
    const queryClient = useQueryClient();

    return () =>
        Promise.all([
            queryClient.invalidateQueries({queryKey: ['attribute-versions']}),
            queryClient.invalidateQueries({queryKey: ['asset-attributes']}),
            queryClient.invalidateQueries({queryKey: ['asset-view']}),
        ]);
}

export function RestoreSummary({result}: {result: AttributeRestoreResult}) {
    const {t} = useTranslation();
    const lines: string[] = [
        result.changes > 0
            ? `${t(
                  'attribute_restore.summary.changes',
                  '{{count}} attributes to restore',
                  {count: result.changes}
              )} ${t(
                  'attribute_restore.summary.assets',
                  'on {{count}} assets',
                  {
                      count: result.assets,
                  }
              )}`
            : t('attribute_restore.summary.no_change', 'Nothing to restore'),
    ];
    if (result.conflicts > 0) {
        lines.push(
            t(
                'attribute_restore.summary.conflicts',
                '{{count}} attributes changed since',
                {count: result.conflicts}
            )
        );
    }
    if (result.unchanged > 0) {
        lines.push(
            t(
                'attribute_restore.summary.unchanged',
                '{{count}} attributes already as they were',
                {count: result.unchanged}
            )
        );
    }
    if (result.notEditable > 0) {
        lines.push(
            t(
                'attribute_restore.summary.not_editable',
                '{{count}} attributes you cannot edit',
                {count: result.notEditable}
            )
        );
    }
    if (result.unavailable > 0) {
        lines.push(
            t(
                'attribute_restore.summary.unavailable',
                '{{count}} attributes not restorable: history broken by a change made outside of it',
                {count: result.unavailable}
            )
        );
    }

    return (
        <div
            className="space-y-1 rounded-md border bg-muted/30 p-3 text-sm"
            data-testid="attribute-restore-summary"
        >
            <ul className="space-y-0.5">
                {lines.map(line => (
                    <li key={line}>{line}</li>
                ))}
            </ul>
            {result.truncated ? (
                <p className="text-xs text-muted-foreground">
                    {t(
                        'attribute_restore.summary.truncated',
                        'The changes older than the retention delay of the history are no longer known: the result may be incomplete.'
                    )}
                </p>
            ) : null}
        </div>
    );
}

/**
 * Restores previous attribute values: those the assets had at a date (with
 * `assets`), or those before some versions (`versionIds`) or an operation
 * (`operationId`). A preview (dry run) comes first; the attributes changed
 * since are only overwritten on demand.
 */
export function RestoreAttributesDialog({
    open,
    onOpenChange,
    resolve,
    assets,
    versionIds,
    operationId,
    title,
    onComplete,
}: ModalProps<AttributeRestoreResult> & {
    assets?: Asset[];
    versionIds?: string[];
    operationId?: string;
    title?: string;
    onComplete?: () => void;
}) {
    const {t} = useTranslation();
    const refresh = useRestoredAttributesRefresh();
    const undo = !!versionIds?.length || !!operationId;
    const [date, setDate] = useState('');
    const [overwrite, setOverwrite] = useState(false);
    const [preview, setPreview] = useState<AttributeRestoreResult>();
    const [previewing, setPreviewing] = useState(false);
    const [progress, setProgress] = useState<string>();
    const previewId = useRef(0);

    const input = (
        withOverwrite: boolean = overwrite
    ): AttributeRestoreInput | undefined => {
        if (versionIds?.length) {
            return {versionIds, overwrite: withOverwrite};
        }
        if (operationId) {
            return {operationId, overwrite: withOverwrite};
        }
        if (!date || !assets?.length) {
            return undefined;
        }

        return {
            date: new Date(date).toISOString(),
            assets: assets.map(a => a.id),
            overwrite: withOverwrite,
        };
    };

    const runPreview = async (withOverwrite: boolean = overwrite) => {
        const restoreInput = input(withOverwrite);
        if (!restoreInput) {
            return;
        }
        const id = ++previewId.current;
        setPreviewing(true);
        try {
            const result = await restoreAttributesAll({
                ...restoreInput,
                dryRun: true,
            });
            if (id === previewId.current) {
                setPreview(result);
            }
        } catch (e) {
            toastError(e);
        } finally {
            if (id === previewId.current) {
                setPreviewing(false);
            }
        }
    };

    useEffect(() => {
        if (undo) {
            void runPreview();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // The preview answers for the current inputs only
    const changeDate = (value: string) => {
        previewId.current++;
        setPreviewing(false);
        setPreview(undefined);
        setDate(value);
    };

    const changeOverwrite = (value: boolean) => {
        setOverwrite(value);
        if (preview || undo) {
            setPreview(undefined);
            void runPreview(value);
        }
    };

    const submit = async () => {
        const restoreInput = input();
        if (!restoreInput) {
            return false;
        }
        const result = await restoreAttributesAll(restoreInput, (done, total) =>
            setProgress(
                total
                    ? t('attribute_restore.progress', '{{done}} / {{total}}', {
                          done,
                          total,
                      })
                    : String(done)
            )
        );
        setProgress(undefined);
        await refresh();
        toast.success(
            t('attribute_restore.done', '{{count}} attributes restored', {
                count: result.changes,
            })
        );
        onComplete?.();
        resolve?.(result);
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            size="md"
            title={title ?? t('attribute_restore.title', 'Restore attributes')}
            description={
                undo
                    ? undefined
                    : t(
                          'attribute_restore.description',
                          'Gives back to the {{count}} selected assets the attribute values they had at a date.',
                          {count: assets?.length ?? 0}
                      )
            }
            submitLabel={
                progress
                    ? t(
                          'attribute_restore.restoring',
                          'Restoring… {{progress}}',
                          {
                              progress,
                          }
                      )
                    : t('attribute_restore.submit', 'Restore attributes')
            }
            submitIcon={<HistoryIcon />}
            canSubmit={!!preview && preview.changes > 0 && !previewing}
            bodyClassName="space-y-4"
            onSubmit={submit}
        >
            {!undo ? (
                <div className="flex items-end gap-2">
                    <FormRow
                        label={t('attribute_restore.date', 'Date and time')}
                        htmlFor="attribute-restore-date"
                        className="mb-0 flex-1"
                    >
                        <Input
                            id="attribute-restore-date"
                            data-testid="attribute-restore-date"
                            type="datetime-local"
                            max={toDateTimeLocal(new Date())}
                            value={date}
                            onChange={e => changeDate(e.target.value)}
                        />
                    </FormRow>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={!date || previewing}
                        onClick={() => void runPreview()}
                    >
                        <EyeIcon />
                        {t('attribute_restore.preview', 'Preview changes')}
                    </Button>
                </div>
            ) : null}
            {previewing ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'attribute_restore.previewing',
                        'Computing the changes…'
                    )}
                </p>
            ) : null}
            {preview ? <RestoreSummary result={preview} /> : null}
            {preview?.conflicts || overwrite ? (
                <LabeledControl
                    label={t(
                        'attribute_restore.overwrite',
                        'Also overwrite values changed since'
                    )}
                    description={t(
                        'attribute_restore.overwrite_help',
                        'The later changes of these attributes are lost.'
                    )}
                >
                    <Checkbox
                        data-testid="attribute-restore-overwrite"
                        checked={overwrite}
                        onCheckedChange={v => changeOverwrite(v === true)}
                    />
                </LabeledControl>
            ) : null}
        </FormDialog>
    );
}
