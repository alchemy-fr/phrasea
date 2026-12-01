import type {ColumnDef} from '@tanstack/react-table';
import type {TFunction} from 'i18next';
import {
    ArrowLeftIcon,
    ImageIcon,
    ImagesIcon,
    ImageUpIcon,
    MoreHorizontalIcon,
    ThumbsDownIcon,
    ThumbsUpIcon,
    XIcon,
} from 'lucide-react';
import type {AttributeEntity, EntityList} from '@/types/api';
import {AttributeEntityStatus} from '@/types/api';
import {Button} from '@alchemy/next-ui/ui/button';
import {Badge} from '@alchemy/next-ui/ui/misc';
import {Flag} from '@/components/ui/flag';
import {ColorSwatch} from '@/components/chips';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@alchemy/next-ui/ui/menu';
import {Spinner} from '@alchemy/next-ui/ui/loader';
import {
    actionsColumn,
    selectionColumn,
} from '@/components/ui/data-table/columns';
import type {CellEditorOption} from '@/components/ui/data-table/types';
import {formatDateTime} from '@/lib/utils/format';
import {cn} from '@alchemy/next-ui/utils/cn';
import {ENTITY_IMAGE_LIMITS} from '@/lib/uploadLimits';
import {isDraft} from './drafts';
import {type EntityMenuActions, EntityMenuItems} from './EntityMenuItems';

export type EntityColumnsOptions = EntityMenuActions & {
    list: EntityList;
    locales: string[];
    t: TFunction;
    /** A photo picked from the image cell, not checked yet */
    onUploadImage: (e: AttributeEntity, file: File) => void;
    /** The values whose photo is being sent */
    uploadingImageIds?: ReadonlySet<string>;
    /**
     * Search results of a hierarchy: an arrow left of the value shows the
     * entity in the tree, and its path follows the value
     */
    onReveal?: (e: AttributeEntity) => void;
};

const TRANSLATIONS = 'translations.';
const SYNONYMS = 'synonyms.';

export const statusOptions = (t: TFunction): CellEditorOption[] => [
    {
        value: String(AttributeEntityStatus.Pending),
        label: t('entity.pending', 'Pending'),
    },
    {
        value: String(AttributeEntityStatus.Approved),
        label: t('entity.approved', 'Approved'),
    },
    {
        value: String(AttributeEntityStatus.Rejected),
        label: t('entity.rejected', 'Rejected'),
    },
];

const synonymsOf = (entity: AttributeEntity, columnId: string): string[] =>
    entity.synonyms?.[columnId.slice(SYNONYMS.length)] ?? [];

/** The synonyms of a cell value (a JSON list); `null` when it is not one */
export function parseSynonyms(value: string): string[] | null {
    let parsed: unknown;
    try {
        parsed = JSON.parse(value);
    } catch {
        return null;
    }
    if (!Array.isArray(parsed)) {
        return null;
    }
    const list = parsed
        .filter((s): s is string => typeof s === 'string')
        .map(s => s.trim())
        .filter(Boolean);

    return list.filter((s, i) => list.indexOf(s) === i);
}

/**
 * Value of a cell as its editor handles it; the synonyms of a locale are a
 * JSON list
 */
export function cellValueOf(entity: AttributeEntity, columnId: string): string {
    if (columnId.startsWith(TRANSLATIONS)) {
        return entity.translations?.[columnId.slice(TRANSLATIONS.length)] ?? '';
    }
    if (columnId.startsWith(SYNONYMS)) {
        return JSON.stringify(synonymsOf(entity, columnId));
    }
    switch (columnId) {
        case 'value':
            return entity.value ?? '';
        case 'note':
            return entity.note ?? '';
        case 'emoji':
            return entity.emoji ?? '';
        case 'color':
            return entity.color ?? '';
        case 'status':
            return String(entity.status);
        default:
            return '';
    }
}

/**
 * The PATCH payload of an edited cell; `null` when the value is invalid (an
 * empty value, synonyms which are not a JSON list).
 */
export function entityPatchFromCell(
    entity: AttributeEntity,
    columnId: string,
    value: string
): Partial<AttributeEntity> | null {
    if (columnId.startsWith(TRANSLATIONS)) {
        const locale = columnId.slice(TRANSLATIONS.length);
        const translations = {...(entity.translations ?? {})};
        const v = value.trim();
        if (v) {
            translations[locale] = v;
        } else {
            delete translations[locale];
        }

        return {translations};
    }
    if (columnId.startsWith(SYNONYMS)) {
        const locale = columnId.slice(SYNONYMS.length);
        const list = parseSynonyms(value);
        if (!list) {
            return null;
        }
        const synonyms = {...(entity.synonyms ?? {})};
        if (list.length > 0) {
            synonyms[locale] = list;
        } else {
            delete synonyms[locale];
        }

        return {synonyms};
    }
    switch (columnId) {
        case 'value': {
            const v = value.trim();

            return v ? {value: v} : null;
        }
        case 'note':
            return {note: value.trim() || null};
        case 'emoji':
            return {emoji: value.trim() || null};
        case 'color':
            return {color: value || null};
        case 'status':
            return {status: Number(value) as AttributeEntityStatus};
        default:
            return null;
    }
}

function StatusBadge({
    status,
    t,
}: {
    status: AttributeEntityStatus;
    t: TFunction;
}) {
    switch (status) {
        case AttributeEntityStatus.Approved:
            return (
                <Badge variant="success">
                    {t('entity.approved', 'Approved')}
                </Badge>
            );
        case AttributeEntityStatus.Pending:
            return (
                <Badge variant="warning">
                    {t('entity.pending', 'Pending')}
                </Badge>
            );
        default:
            return (
                <Badge variant="destructive">
                    {t('entity.rejected', 'Rejected')}
                </Badge>
            );
    }
}

function pathColumn(t: TFunction): ColumnDef<AttributeEntity, any> {
    return {
        id: 'path',
        accessorFn: e => (e.path ?? []).map(p => p.value).join(' / '),
        header: () => t('entity.path', 'Path'),
        size: 220,
        enableSorting: false,
        cell: ({getValue}) => (
            <span
                className="truncate text-xs text-muted-foreground"
                title={getValue()}
                data-testid="cell-path"
            >
                {getValue()}
            </span>
        ),
    };
}

/** The arrow opening the tree on the level holding the entity */
function revealColumn(
    onReveal: (e: AttributeEntity) => void,
    t: TFunction
): ColumnDef<AttributeEntity, any> {
    return {
        id: 'reveal',
        size: 36,
        enableSorting: false,
        enableResizing: false,
        meta: {skipFocus: true, align: 'center'},
        header: () => null,
        cell: ({row}) => {
            const e = row.original;
            if (isDraft(e)) {
                return null;
            }
            const path = (e.path ?? []).map(p => p.value).join(' / ');

            return (
                <Button
                    variant="ghost"
                    size="icon-xs"
                    title={
                        path
                            ? t(
                                  'entity_hierarchy.reveal_in',
                                  'Show in the tree: {{path}}',
                                  {path}
                              )
                            : t(
                                  'entity_hierarchy.reveal_top',
                                  'Show in the tree: top level'
                              )
                    }
                    aria-label={t(
                        'entity_hierarchy.reveal',
                        'Show in the tree'
                    )}
                    onClick={() => onReveal(e)}
                    data-testid="entity-reveal"
                >
                    <ArrowLeftIcon />
                </Button>
            );
        },
    };
}

export function buildEntityColumns(
    o: EntityColumnsOptions
): ColumnDef<AttributeEntity, any>[] {
    const {list, locales, t} = o;
    const notDraft = (e: AttributeEntity) => !isDraft(e);
    const columns: ColumnDef<AttributeEntity, any>[] = [
        selectionColumn<AttributeEntity>({
            selectAll: t('table.select_all', 'Select all'),
            selectRow: t('table.select_row', 'Select row'),
        }),
        ...(o.onReveal ? [revealColumn(o.onReveal, t)] : []),
        {
            id: 'value',
            accessorKey: 'value',
            header: () => t('entity.value', 'Value'),
            size: 240,
            meta: {
                editor: 'text',
                // The search results are already filtered on the value
                ...(o.onReveal
                    ? {}
                    : {
                          filter: 'text' as const,
                          filterPlaceholder: t(
                              'entity.filter_value',
                              'Filter values'
                          ),
                      }),
                getValue: e => cellValueOf(e, 'value'),
            },
            cell: ({row}) => {
                const e = row.original;

                return (
                    <span
                        data-testid="cell-value"
                        className={cn(
                            'flex min-w-0 items-center gap-1.5 truncate',
                            e.status === AttributeEntityStatus.Pending &&
                                'italic'
                        )}
                    >
                        {e.color ? (
                            <span
                                className="inline-block size-2.5 shrink-0 rounded-full"
                                style={{backgroundColor: e.color}}
                            />
                        ) : null}
                        {e.emoji ? <span>{e.emoji}</span> : null}
                        <span className="truncate">{e.value}</span>
                    </span>
                );
            },
        },
        // The ancestors, placeholders left out
        ...(o.onReveal ? [pathColumn(t)] : []),
        {
            id: 'note',
            accessorFn: e => e.note ?? '',
            header: () => t('entity.note', 'Note'),
            size: 180,
            meta: {
                editor: 'text',
                filter: 'text',
                filterPlaceholder: t('entity.filter_note', 'Filter notes'),
                editable: notDraft,
            },
            cell: ({getValue}) => (
                <span className="truncate text-muted-foreground">
                    {getValue()}
                </span>
            ),
        },
    ];

    if (list.withEmojis) {
        columns.push({
            id: 'emoji',
            accessorFn: e => e.emoji ?? '',
            header: () => t('entity.emoji', 'Emoji'),
            size: 64,
            enableSorting: false,
            meta: {editor: 'emoji', align: 'center', editable: notDraft},
        });
    }
    if (list.withColors) {
        columns.push({
            id: 'color',
            accessorFn: e => e.color ?? '',
            header: () => t('entity.color', 'Color'),
            size: 90,
            enableSorting: false,
            meta: {editor: 'color', editable: notDraft},
            cell: ({getValue}) =>
                getValue() ? <ColorSwatch color={getValue()} /> : null,
        });
    }
    if (list.withImages) {
        // The photo is sent as soon as it is picked, from a button shown over
        // the thumbnail on hover or focus
        columns.push({
            id: 'image',
            accessorFn: e => e.thumbnail ?? '',
            header: () => t('entity.image', 'Photo'),
            size: 64,
            enableSorting: false,
            meta: {align: 'center'},
            cell: ({row}) => {
                const e = row.original;
                if (isDraft(e)) {
                    return null;
                }
                const uploading = o.uploadingImageIds?.has(e.id);
                const label = e.thumbnail
                    ? t('entity.image.change', 'Change the photo…')
                    : t('entity.image.add', 'Add a photo…');

                return (
                    <span className="group/image relative mx-auto flex size-7 items-center justify-center">
                        {e.thumbnail ? (
                            // eslint-disable-next-line @next/next/no-img-element
                            <img
                                src={e.thumbnail}
                                alt=""
                                loading="lazy"
                                className={cn(
                                    'size-7 rounded-full object-cover',
                                    uploading && 'opacity-40'
                                )}
                                data-testid="cell-image"
                            />
                        ) : !uploading ? (
                            <ImageIcon className="size-4 text-muted-foreground/40" />
                        ) : null}
                        {uploading ? (
                            <span
                                className="absolute inset-0 flex items-center justify-center"
                                title={t(
                                    'entity.image.uploading',
                                    'Sending the photo…'
                                )}
                                data-testid="cell-image-uploading"
                            >
                                <Spinner className="size-4" />
                            </span>
                        ) : (
                            // Not a cell click: neither the focus nor the
                            // edition of the cell
                            <label
                                title={label}
                                data-testid="cell-image-upload"
                                onClick={ev => ev.stopPropagation()}
                                onDoubleClick={ev => ev.stopPropagation()}
                                className="absolute inset-0 flex cursor-pointer items-center justify-center rounded-full bg-background/80 opacity-0 group-hover/image:opacity-100 focus-within:opacity-100 focus-within:ring-2 focus-within:ring-ring/60"
                            >
                                <ImageUpIcon className="size-4" />
                                <input
                                    type="file"
                                    accept={ENTITY_IMAGE_LIMITS.accept}
                                    aria-label={label}
                                    className="sr-only"
                                    onChange={ev => {
                                        const file = ev.target.files?.[0];
                                        ev.target.value = '';
                                        if (file) {
                                            o.onUploadImage(e, file);
                                        }
                                    }}
                                />
                            </label>
                        )}
                    </span>
                );
            },
        });
    }
    if (list.withTranslations) {
        for (const locale of locales) {
            const id = `${TRANSLATIONS}${locale}`;
            columns.push({
                id,
                accessorFn: e => cellValueOf(e, id),
                header: () => (
                    <span className="flex items-center gap-1">
                        <Flag locale={locale} /> {locale}
                    </span>
                ),
                size: 160,
                enableSorting: false,
                meta: {editor: 'text', editable: notDraft},
                cell: ({getValue}) => (
                    <span className="truncate">{getValue()}</span>
                ),
            });
        }
    }
    if (list.withSynonyms) {
        for (const locale of locales) {
            const id = `${SYNONYMS}${locale}`;
            columns.push({
                id,
                accessorFn: e => synonymsOf(e, id),
                header: () => (
                    <span
                        className="flex items-center gap-1"
                        title={t('entity.synonyms', 'Synonyms')}
                    >
                        ≈ <Flag locale={locale} /> {locale}
                    </span>
                ),
                size: 180,
                enableSorting: false,
                meta: {
                    editor: 'tags',
                    editable: notDraft,
                    getValue: e => cellValueOf(e, id),
                },
                cell: ({getValue}) => (
                    <span className="flex min-w-0 gap-1 overflow-hidden">
                        {(getValue() as string[]).map((s, i) => (
                            <span
                                key={`${s}-${i}`}
                                className="max-w-full shrink-0 truncate rounded-full bg-secondary px-2 py-0.5 text-xs"
                            >
                                {s}
                            </span>
                        ))}
                    </span>
                ),
            });
        }
    }

    columns.push(
        {
            id: 'status',
            accessorKey: 'status',
            header: () => t('entity.status', 'Status'),
            size: 120,
            meta: {
                editor: 'select',
                options: statusOptions(t),
                editable: notDraft,
                getValue: e => cellValueOf(e, 'status'),
            },
            cell: ({row}) =>
                isDraft(row.original) ? null : (
                    <StatusBadge status={row.original.status} t={t} />
                ),
        },
        {
            id: 'usage',
            accessorFn: e => e.usage?.attributes,
            header: () => (
                <span
                    title={t(
                        'entity.usage_hint',
                        'Attribute values referencing this value (not sortable)'
                    )}
                >
                    {t('entity.usage', 'Usage')}
                </span>
            ),
            size: 80,
            enableSorting: false,
            meta: {align: 'right'},
            cell: ({getValue}) => (
                <span className="tabular-nums">{getValue() ?? ''}</span>
            ),
        },
        {
            id: 'updatedAt',
            accessorKey: 'updatedAt',
            header: () => t('entity.updated_at', 'Updated'),
            size: 160,
            cell: ({getValue}) => (
                <span className="truncate text-xs text-muted-foreground">
                    {formatDateTime(getValue(), 'short')}
                </span>
            ),
        },
        actionsColumn<AttributeEntity>(
            e =>
                isDraft(e) ? (
                    o.onDiscardDraft ? (
                        <Button
                            variant="ghost"
                            size="icon-xs"
                            data-testid="entity-discard-draft"
                            aria-label={t('common.remove', 'Remove')}
                            title={t('common.remove', 'Remove')}
                            onClick={() => o.onDiscardDraft?.(e)}
                        >
                            <XIcon />
                        </Button>
                    ) : null
                ) : (
                    <span className="flex items-center gap-0.5">
                        {e.status !== AttributeEntityStatus.Approved ? (
                            <Button
                                variant="ghost"
                                size="icon-xs"
                                data-testid="entity-approve"
                                aria-label={t('entity.approve', 'Approve')}
                                title={t('entity.approve', 'Approve')}
                                onClick={() =>
                                    o.onSetStatus(
                                        [e],
                                        AttributeEntityStatus.Approved
                                    )
                                }
                            >
                                <ThumbsUpIcon />
                            </Button>
                        ) : null}
                        {e.status !== AttributeEntityStatus.Rejected ? (
                            <Button
                                variant="ghost"
                                size="icon-xs"
                                data-testid="entity-reject"
                                aria-label={t('entity.reject', 'Reject')}
                                title={t('entity.reject', 'Reject')}
                                onClick={() =>
                                    o.onSetStatus(
                                        [e],
                                        AttributeEntityStatus.Rejected
                                    )
                                }
                            >
                                <ThumbsDownIcon />
                            </Button>
                        ) : null}
                        <Button
                            variant="ghost"
                            size="icon-xs"
                            data-testid="entity-preview"
                            aria-label={t(
                                'entity.preview',
                                'Assets using this value'
                            )}
                            title={t(
                                'entity.preview',
                                'Assets using this value'
                            )}
                            onClick={() => o.onPreview(e)}
                        >
                            <ImagesIcon />
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="ghost"
                                    size="icon-xs"
                                    data-testid="entity-actions"
                                    aria-label={t('common.more', 'More')}
                                >
                                    <MoreHorizontalIcon />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <EntityMenuItems
                                    entities={[e]}
                                    list={list}
                                    variant="dropdown"
                                    actions={o}
                                />
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </span>
                ),
            140
        )
    );

    return columns;
}
