'use client';

import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {SaveIcon} from 'lucide-react';
import {toast} from 'sonner';
import type {ApiFile, Asset, WorkspaceIntegration} from '@/types/api';
import type {ModalProps} from '@alchemy/ui/modals/ModalProvider';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@alchemy/ui/ui/dialog';
import {Button} from '@alchemy/ui/ui/button';
import {Input} from '@alchemy/ui/ui/input';
import {Progress} from '@alchemy/ui/ui/misc';
import {multipartUpload} from '@/lib/api/upload';
import {runIntegrationAction} from '@/lib/api/integrations';
import {dataUrlToFile} from '@/lib/utils/mime';
import {
    askDiscardChanges,
    useUnsavedChangesPrompt,
} from '@alchemy/ui/navigation/unsavedChanges';
import {PhotoEditor, type PhotoEditorInstance} from './PhotoEditor';
import {EventCategory, IntegrationEvent, track} from '@/lib/analytics/events';

/**
 * Full screen photo editor on a file, saving its result as a new file of the
 * workspace through the integration `save` action.
 */
/**
 * Whether the image was modified: the editor empties its undo stack once the
 * image is loaded.
 */
function isEdited(editor: PhotoEditorInstance | null): boolean {
    const stack = editor as
        (PhotoEditorInstance & {isEmptyUndoStack?: () => boolean}) | null;

    return stack?.isEmptyUndoStack?.() === false;
}

export function PhotoEditorDialog({
    open,
    onOpenChange,
    asset,
    file,
    integration,
    source,
    suggestedName,
    onSaved,
}: ModalProps<boolean> & {
    asset: Asset;
    /** The file the integration is attached to (the original) */
    file: ApiFile;
    integration: WorkspaceIntegration;
    /** The image opened in the editor: the original, or a previous export */
    source: {id: string; url: string};
    suggestedName?: string;
    onSaved?: () => void;
}) {
    const {t} = useTranslation();
    const editorRef = useRef<PhotoEditorInstance | null>(null);
    const [name, setName] = useState(suggestedName ?? '');
    const [saving, setSaving] = useState(false);
    const [progress, setProgress] = useState<number>();
    const [edited, setEdited] = useState(false);
    const canEdit = !!asset.capabilities.edit;

    // The editor is imperative and loaded lazily: poll whether it was used
    useEffect(() => {
        if (!open) {
            setEdited(false);

            return;
        }
        const timer = setInterval(
            () => setEdited(isEdited(editorRef.current)),
            1000
        );

        return () => clearInterval(timer);
    }, [open]);
    useUnsavedChangesPrompt(open && edited && !saving);

    const requestClose = async () => {
        if (saving) {
            return;
        }
        if (!isEdited(editorRef.current) || (await askDiscardChanges())) {
            onOpenChange(false);
        }
    };

    const save = async () => {
        const dataUrl = editorRef.current?.toDataURL();
        if (!dataUrl) {
            toast.error(
                t('tui_photo_editor.not_ready', 'The editor is not ready yet')
            );

            return;
        }
        setSaving(true);
        try {
            const multipart = await multipartUpload(
                dataUrlToFile(dataUrl, `${name}.png`),
                {onProgress: p => setProgress(p.loaded / p.total)}
            );
            await runIntegrationAction(integration.id, 'save', {
                fileId: file.id,
                assetId: asset.id,
                name,
                multipart,
            });
            track(EventCategory.Integration, IntegrationEvent.Run, {
                name: `${integration.integration}:save`,
            });
            toast.success(t('tui_photo_editor.saved', 'Saved!'));
            onSaved?.();
            onOpenChange(false);
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setSaving(false);
            setProgress(undefined);
        }
    };

    return (
        <Dialog open={open} onOpenChange={o => !o && void requestClose()}>
            <DialogContent
                size="full"
                className="gap-0 p-0"
                // The editor holds the pointer: closing is explicit
                onPointerDownOutside={e => e.preventDefault()}
            >
                <DialogHeader className="flex-row items-center gap-3 border-b px-4 py-3 pr-12">
                    <DialogTitle className="truncate">
                        {t('tui_photo_editor.title', 'Photo editor')}
                    </DialogTitle>
                    {canEdit ? (
                        <>
                            <Input
                                className="ml-auto w-64"
                                value={name}
                                aria-label={t(
                                    'tui_photo_editor.file_name',
                                    'File name'
                                )}
                                onChange={e => setName(e.target.value)}
                                placeholder={t(
                                    'tui_photo_editor.file_name',
                                    'File name'
                                )}
                                disabled={saving}
                            />
                            <Button
                                onClick={save}
                                disabled={!name.trim()}
                                loading={saving}
                            >
                                <SaveIcon />{' '}
                                {t('tui_photo_editor.save_as', 'Save as')}
                            </Button>
                        </>
                    ) : null}
                </DialogHeader>
                {progress !== undefined ? (
                    <Progress
                        className="rounded-none"
                        value={Math.round(progress * 100)}
                    />
                ) : null}
                <DialogBody className="mx-0 overflow-hidden bg-media-bg px-0">
                    <PhotoEditor
                        key={source.id}
                        url={source.url}
                        name={asset.name ?? file.id}
                        editorRef={editorRef}
                    />
                </DialogBody>
            </DialogContent>
        </Dialog>
    );
}
