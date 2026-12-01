'use client';

import {useEffect, useMemo, useRef, useState} from 'react';
import {flushSync} from 'react-dom';
import {useTranslation} from 'react-i18next';
import {toast} from 'sonner';
import {
    BugIcon,
    CameraIcon,
    ExternalLinkIcon,
    LightbulbIcon,
    MessageCircleQuestionIcon,
    Trash2Icon,
    XIcon,
} from 'lucide-react';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@alchemy/ui/ui/dialog';
import {Button} from '@alchemy/ui/ui/button';
import {FormRow, Input, Textarea} from '@alchemy/ui/ui/input';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {
    Accordion,
    AccordionContent,
    AccordionItem,
    AccordionTrigger,
    Avatar,
} from '@alchemy/ui/ui/misc';
import {AsyncCombobox, type ComboOption} from '@alchemy/ui/form/AsyncCombobox';
import {useAuth} from '@/lib/auth/AuthProvider';
import {
    askDiscardChanges,
    useUnsavedChangesPrompt,
} from '@alchemy/ui/navigation/unsavedChanges';
import {useShortcutLabels} from '@alchemy/ui/hooks/useShortcutLabels';
import {createTicket, searchAssignees} from './api';
import {
    captureScreenshot,
    imageFileToDataUrl,
    isScreenCaptureSupported,
} from './screenshot';
import {
    descriptionMaxLength,
    summaryMaxLength,
    type TicketAssignee,
    type TicketKind,
    type TicketPageContext,
} from './types';

const kindIcons: Record<TicketKind, typeof BugIcon> = {
    bug: BugIcon,
    improvement: LightbulbIcon,
    question: MessageCircleQuestionIcon,
};

function assigneeOption(a: TicketAssignee): ComboOption<TicketAssignee> {
    return {
        value: a.id,
        label: a.displayName,
        item: a,
        render: (
            <span className="flex min-w-0 items-center gap-2">
                <Avatar name={a.displayName} size="sm" />
                <span className="truncate">{a.displayName}</span>
                {a.email ? (
                    <span className="truncate text-xs text-muted-foreground">
                        {a.email}
                    </span>
                ) : null}
            </span>
        ),
    };
}

async function loadAssignees(
    query: string,
    signal: AbortSignal
): Promise<ComboOption<TicketAssignee>[]> {
    const {items} = await searchAssignees(query, signal);

    return items.map(assigneeOption);
}

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Page snapshot, taken when the button was clicked */
    page: TicketPageContext | undefined;
};

export function TicketDialog({open, onOpenChange, page}: Props) {
    const {t} = useTranslation();
    const {shortcut} = useShortcutLabels();
    const {user} = useAuth();
    const [kind, setKind] = useState<TicketKind>('bug');
    const [summary, setSummary] = useState('');
    const [description, setDescription] = useState('');
    const [screenshot, setScreenshot] = useState<string | undefined>();
    const [capturing, setCapturing] = useState(false);
    // Hides the dialog while the page is captured, so that it is not on it.
    const [concealed, setConcealed] = useState(false);
    // Resolved on the client only: `navigator` does not exist while rendering
    // on the server.
    const [canCapture, setCanCapture] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [assignee, setAssignee] = useState<TicketAssignee | undefined>();
    // Until the user picks or clears an assignee, a form whose default
    // assignee could not be loaded leaves it to the server.
    const assigneeTouched = useRef(false);
    const assigneePrefilled = useRef(false);
    const assigneeOptions = useMemo(
        () => (assignee ? [assigneeOption(assignee)] : undefined),
        [assignee]
    );

    // The fields survive the dialog being closed: only guard them while open
    const dirty =
        open && (!!summary.trim() || !!description.trim() || !!screenshot);
    useUnsavedChangesPrompt(dirty);

    const requestClose = async () => {
        if (submitting) {
            return;
        }
        if (!dirty || (await askDiscardChanges())) {
            onOpenChange(false);
        }
    };

    useEffect(() => setCanCapture(isScreenCaptureSupported()), []);

    useEffect(() => {
        if (open) {
            setKind('bug');
            setSummary('');
            setDescription('');
            setScreenshot(undefined);
        }
    }, [open]);

    useEffect(() => {
        if (!open) {
            return;
        }
        setAssignee(undefined);
        assigneeTouched.current = false;
        assigneePrefilled.current = false;
        const controller = new AbortController();
        searchAssignees('', controller.signal).then(
            result => {
                assigneePrefilled.current = true;
                if (!assigneeTouched.current) {
                    setAssignee(result.default);
                }
            },
            // The field stays empty, the server applies the default
            () => undefined
        );

        return () => controller.abort();
    }, [open]);

    const changeAssignee = (value: TicketAssignee | undefined) => {
        assigneeTouched.current = true;
        setAssignee(value);
    };

    // Pasting an image (Ctrl+V) attaches it as the screenshot.
    useEffect(() => {
        if (!open) {
            return;
        }
        const onPaste = (e: ClipboardEvent) => {
            const file = Array.from(e.clipboardData?.files ?? []).find(f =>
                f.type.startsWith('image/')
            );
            if (!file) {
                return;
            }
            e.preventDefault();
            imageFileToDataUrl(file).then(setScreenshot, (err: Error) =>
                toast.error(err.message)
            );
        };
        document.addEventListener('paste', onPaste);

        return () => document.removeEventListener('paste', onPaste);
    }, [open]);

    const capture = async () => {
        setCapturing(true);
        // Hidden before the browser starts streaming the tab, so that no frame
        // of the stream shows the dialog.
        flushSync(() => setConcealed(true));
        try {
            setScreenshot(await captureScreenshot());
        } catch (e: any) {
            // The user cancelled the browser picker: nothing to report.
            if (e?.name !== 'NotAllowedError' && e?.name !== 'AbortError') {
                toast.error(
                    e?.message ??
                        t(
                            'ticketing.capture_failed',
                            'Unable to capture the screen'
                        )
                );
            }
        } finally {
            setConcealed(false);
            setCapturing(false);
        }
    };

    const submit = async () => {
        if (!page) {
            return;
        }
        setSubmitting(true);
        const requestedAssignee =
            assigneeTouched.current || assigneePrefilled.current
                ? (assignee?.id ?? null)
                : undefined;
        try {
            const ticket = await createTicket({
                kind,
                summary: summary.trim(),
                description: description.trim(),
                page,
                screenshot,
                assignee: requestedAssignee,
            });
            toast.success(
                t('ticketing.created', 'Ticket {{key}} created', {
                    key: ticket.key,
                }),
                {
                    action: {
                        label: t('ticketing.open_ticket', 'Open'),
                        onClick: () => window.open(ticket.url, '_blank'),
                    },
                }
            );
            if (screenshot && !ticket.screenshotAttached) {
                toast.warning(
                    t(
                        'ticketing.screenshot_failed',
                        'The ticket was created but the screenshot could not be attached'
                    )
                );
            }
            if (requestedAssignee && !ticket.assigned) {
                toast.warning(
                    t(
                        'ticketing.assign_failed',
                        'The ticket was created but could not be assigned'
                    )
                );
            }
            onOpenChange(false);
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setSubmitting(false);
        }
    };

    const KindIcon = kindIcons[kind];

    return (
        <Dialog open={open} onOpenChange={o => !o && void requestClose()}>
            <DialogContent
                size="md"
                className={concealed ? 'invisible' : undefined}
                overlayClassName={concealed ? 'invisible' : undefined}
            >
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <KindIcon className="size-4" />
                        {t('ticketing.title', 'Report an issue')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'ticketing.description',
                            'Your report is sent to our issue tracker along with the page you are on and your session.'
                        )}
                    </DialogDescription>
                </DialogHeader>
                <DialogBody>
                    <FormRow label={t('ticketing.kind', 'Type')}>
                        <SimpleSelect<TicketKind>
                            value={kind}
                            onValueChange={setKind}
                            options={[
                                {
                                    value: 'bug',
                                    label: t('ticketing.kind.bug', 'Bug'),
                                },
                                {
                                    value: 'improvement',
                                    label: t(
                                        'ticketing.kind.improvement',
                                        'Improvement'
                                    ),
                                },
                                {
                                    value: 'question',
                                    label: t(
                                        'ticketing.kind.question',
                                        'Question'
                                    ),
                                },
                            ]}
                        />
                    </FormRow>
                    <FormRow
                        label={t('ticketing.assignee', 'Assignee')}
                        htmlFor="ticket-assignee"
                    >
                        <div className="flex items-center gap-2">
                            <AsyncCombobox<TicketAssignee>
                                id="ticket-assignee"
                                queryKey={['ticketing', 'assignees']}
                                loadOptions={loadAssignees}
                                fixedOptions={assigneeOptions}
                                value={assignee?.id}
                                onChange={(value, option) =>
                                    changeAssignee(
                                        value ? option?.item : undefined
                                    )
                                }
                                placeholder={t(
                                    'ticketing.assignee.placeholder',
                                    'Default assignment'
                                )}
                            />
                            {assignee ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label={t(
                                        'ticketing.assignee.clear',
                                        'Clear the assignee'
                                    )}
                                    onClick={() => changeAssignee(undefined)}
                                >
                                    <XIcon />
                                </Button>
                            ) : null}
                        </div>
                    </FormRow>
                    <FormRow
                        label={t('ticketing.summary', 'Summary')}
                        htmlFor="ticket-summary"
                    >
                        <Input
                            id="ticket-summary"
                            autoFocus
                            maxLength={summaryMaxLength}
                            value={summary}
                            placeholder={t(
                                'ticketing.summary_placeholder',
                                'Short title of the problem'
                            )}
                            onChange={e => setSummary(e.target.value)}
                        />
                    </FormRow>
                    <FormRow
                        label={t('ticketing.details', 'Details')}
                        htmlFor="ticket-description"
                        help={t(
                            'ticketing.details_help',
                            'What did you do, what did you expect, what happened?'
                        )}
                    >
                        <Textarea
                            id="ticket-description"
                            rows={6}
                            maxLength={descriptionMaxLength}
                            value={description}
                            onChange={e => setDescription(e.target.value)}
                        />
                    </FormRow>
                    <FormRow
                        label={t('ticketing.screenshot', 'Screenshot')}
                        help={
                            screenshot
                                ? undefined
                                : canCapture
                                  ? t(
                                        'ticketing.screenshot_help',
                                        'Optional: capture this page, or paste an image ({{shortcut}}).',
                                        {shortcut: shortcut('V')}
                                    )
                                  : t(
                                        'ticketing.screenshot_paste_help',
                                        'Optional: paste an image ({{shortcut}}).',
                                        {shortcut: shortcut('V')}
                                    )
                        }
                    >
                        {screenshot ? (
                            <div className="flex items-start gap-3">
                                {/* eslint-disable-next-line @next/next/no-img-element */}
                                <img
                                    src={screenshot}
                                    alt={t(
                                        'ticketing.screenshot',
                                        'Screenshot'
                                    )}
                                    className="max-h-40 rounded-md border object-contain"
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label={t('common.remove', 'Remove')}
                                    onClick={() => setScreenshot(undefined)}
                                >
                                    <Trash2Icon />
                                </Button>
                            </div>
                        ) : canCapture ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                loading={capturing}
                                onClick={capture}
                            >
                                <CameraIcon />
                                {t('ticketing.capture', 'Capture this page')}
                            </Button>
                        ) : null}
                    </FormRow>
                    <Accordion type="single" collapsible className="border-t">
                        <AccordionItem value="context">
                            <AccordionTrigger>
                                {t(
                                    'ticketing.context',
                                    'Data attached to the ticket'
                                )}
                            </AccordionTrigger>
                            <AccordionContent>
                                <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs text-muted-foreground">
                                    <dt>
                                        {t('ticketing.context.page', 'Page')}
                                    </dt>
                                    <dd className="truncate">{page?.url}</dd>
                                    <dt>
                                        {t('ticketing.context.user', 'User')}
                                    </dt>
                                    <dd className="truncate">
                                        {user?.name ?? user?.username}
                                        {user?.email ? ` (${user.email})` : ''}
                                    </dd>
                                    <dt>
                                        {t(
                                            'ticketing.context.browser',
                                            'Browser'
                                        )}
                                    </dt>
                                    <dd className="truncate">
                                        {page?.userAgent}
                                    </dd>
                                    {page?.errors?.length ? (
                                        <>
                                            <dt>
                                                {t(
                                                    'ticketing.context.errors',
                                                    'Console errors'
                                                )}
                                            </dt>
                                            <dd>{page.errors.length}</dd>
                                        </>
                                    ) : null}
                                </dl>
                            </AccordionContent>
                        </AccordionItem>
                    </Accordion>
                </DialogBody>
                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => void requestClose()}
                    >
                        {t('common.cancel', 'Cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        loading={submitting}
                        disabled={
                            !summary.trim() || !description.trim() || !page
                        }
                    >
                        <ExternalLinkIcon />
                        {t('ticketing.submit', 'Create ticket')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
