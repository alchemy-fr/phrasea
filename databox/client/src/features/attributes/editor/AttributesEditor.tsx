'use client';

import {useEffect, useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {AlertTriangleIcon, PlusIcon, XIcon} from 'lucide-react';
import type {AssetAnnotation, AttributeDefinition} from '@/types/api';
import {AssetTypeFilter} from '@/types/api';
import {AttributeWidget} from '@/features/attributes/widgets/AttributeWidget';
import {
    AttrValue,
    AttributeErrors,
    AttributeIndex,
    DefinitionErrors,
    DefinitionIndex,
} from './attributeEditorModel';
import {getLimitsHelp} from '@/features/attributes/limits';
import {Button} from '@alchemy/ui/ui/button';
import {FieldError, FieldHelp, Label} from '@alchemy/ui/ui/input';
import {Tabs, TabsList, TabsTrigger, Alert} from '@alchemy/ui/ui/misc';
import {NO_LOCALE, isRtl} from '@/lib/utils/locale';
import {idFromIri} from '@/lib/utils/iri';
import {shortId} from '@alchemy/ui/utils/misc';
import {cn} from '@alchemy/ui/utils/cn';
import {Flag} from '@/components/ui/flag';
import {AnnotationTargetButton} from '@/features/annotations/AnnotationTargetButton';
import {ManageEntityListButton} from '@/features/entities/manage/ManageEntityListButton';
import {useInfiniteScroll} from '@alchemy/ui/hooks/useInfiniteScroll';
import {Spinner} from '@alchemy/ui/ui/loader';
import {focusableIn, hasFocusableInStop, nextFieldStop} from './fieldTabbing';

export type OnAttributeChange = (
    definitionId: string,
    locale: string,
    value: AttrValue | AttrValue[] | undefined
) => void;

// Single-line inputs where Enter submits the surrounding form
const SUBMITTING_INPUT_TYPES = [
    'text',
    'search',
    'url',
    'tel',
    'email',
    'password',
    'number',
    'date',
    'month',
    'week',
    'time',
    'datetime-local',
];

/**
 * Enter without modifier in a single-line input of the editor, out of an IME
 * composition and of a combobox (which picks its option with it).
 */
function isPlainEnterInInput(e: React.KeyboardEvent): boolean {
    const target = e.target;

    return (
        e.key === 'Enter' &&
        !e.ctrlKey &&
        !e.altKey &&
        !e.metaKey &&
        !e.shiftKey &&
        !e.nativeEvent.isComposing &&
        target instanceof HTMLInputElement &&
        SUBMITTING_INPUT_TYPES.includes(target.type) &&
        target.getAttribute('role') !== 'combobox'
    );
}

type Props = {
    attributes: AttributeIndex;
    definitions: DefinitionIndex;
    onChange: OnAttributeChange;
    /** The limits the values break (`useAttributeEditor`), shown under their field */
    errors?: AttributeErrors;
    disabled?: boolean;
    target: AssetTypeFilter;
    workspaceLocales?: string[];
    /** More definitions to load, at the end of the form */
    hasMore?: boolean;
    onLoadMore?: () => void;
    loadingMore?: boolean;
};

/**
 * Form of all GUI-editable attribute definitions of a workspace, with locale
 * tabs for translatable ones and add/remove rows for multi-valued ones.
 */
export function AttributesEditor({
    attributes,
    definitions,
    onChange,
    errors,
    disabled,
    target,
    workspaceLocales,
    hasMore = false,
    onLoadMore,
    loadingMore = false,
}: Props) {
    const {t} = useTranslation();
    // The viewport: the form scrolls with its container
    const viewport = useRef<HTMLElement>(null);
    const sentinelRef = useInfiniteScroll(
        viewport,
        onLoadMore,
        hasMore && !loadingMore
    );
    const more = hasMore ? (
        <div ref={sentinelRef} className="flex justify-center py-2">
            {loadingMore ? <Spinner /> : null}
        </div>
    ) : null;
    const list = useMemo(
        () =>
            Object.values(definitions)
                .filter(
                    d =>
                        d.editable &&
                        d.editableInGui &&
                        (!target || !d.target || (d.target & target) !== 0)
                )
                .sort((a, b) => (a.position ?? 0) - (b.position ?? 0)),
        [definitions, target]
    );
    const locales = useMemo(() => {
        const fromDefs = list.flatMap(d =>
            d.translatable ? (d.locales ?? []) : []
        );

        return [...new Set([...(workspaceLocales ?? []), ...fromDefs])];
    }, [list, workspaceLocales]);
    const [currentLocale, setCurrentLocale] = useState<string>(
        locales[0] ?? NO_LOCALE
    );
    const rootRef = useRef<HTMLDivElement>(null);
    // Where Tab was pressed at the end of the loaded fields, waiting for the
    // next ones to focus the first of them
    const tabbedPastEnd = useRef<Element | null>(null);

    useEffect(() => {
        const from = tabbedPastEnd.current;
        const root = rootRef.current;
        if (!from) {
            return;
        }
        if (!root || !from.isConnected) {
            tabbedPastEnd.current = null;
            return;
        }
        const next = nextFieldStop(root, from, false);
        if (next) {
            tabbedPastEnd.current = null;
            focusableIn(next)?.focus();
        } else if (!loadingMore) {
            tabbedPastEnd.current = null;
        }
    }, [list.length, loadingMore]);

    // Moves to the field after `from`, loading the next definitions when
    // `from` is in the last loaded one. Returns whether it did either.
    const toNextField = (root: HTMLElement, from: Element): boolean => {
        const next = nextFieldStop(root, from, false);
        if (next) {
            focusableIn(next)?.focus();

            return true;
        }
        if (hasMore && onLoadMore) {
            tabbedPastEnd.current = from;
            if (!loadingMore) {
                onLoadMore();
            }

            return true;
        }

        return false;
    };

    // Tab goes from a field to the next one, over the secondary buttons
    // (annotations, locales, removal…), and so does Enter in a single-line
    // input, which would otherwise submit the surrounding form. Events from
    // portals (combobox popover, menus) bubble here through React but are
    // left to the browser.
    const onKeyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
        const root = rootRef.current;
        const target = e.target as Element;
        if (
            e.defaultPrevented ||
            e.nativeEvent.isComposing ||
            !root ||
            !root.contains(target)
        ) {
            return;
        }

        if (isPlainEnterInInput(e)) {
            e.preventDefault();
            // From an empty value of a multi-valued field (`data-attr-values`),
            // past its "Add" button (`data-attr-add`)
            const from =
                (target as HTMLInputElement).value === ''
                    ? (target
                          .closest('[data-attr-values]')
                          ?.querySelector('[data-attr-add]') ?? target)
                    : target;
            toNextField(root, from);

            return;
        }

        if (
            e.key !== 'Tab' ||
            e.ctrlKey ||
            e.altKey ||
            e.metaKey ||
            hasFocusableInStop(root, target, e.shiftKey)
        ) {
            return;
        }

        if (e.shiftKey) {
            const previous = nextFieldStop(root, target, true);
            if (previous) {
                e.preventDefault();
                focusableIn(previous)?.focus();
            }
        } else if (toNextField(root, target)) {
            e.preventDefault();
        }
    };

    if (list.length === 0) {
        return (
            more ?? (
                <p className="py-4 text-center text-sm text-muted-foreground">
                    {t('attribute.editor.none', 'No editable attribute')}
                </p>
            )
        );
    }

    return (
        <div ref={rootRef} className="space-y-6" onKeyDown={onKeyDown}>
            {list.map(def => {
                const translatable = def.translatable && locales.length > 0;
                const locale = translatable ? currentLocale : NO_LOCALE;
                const listId = def.entityList
                    ? typeof def.entityList === 'string'
                        ? idFromIri(def.entityList)
                        : def.entityList.id
                    : undefined;
                const defErrors = errors?.[def.id];

                return (
                    <div key={def.id}>
                        <div className="mb-1.5 flex items-center gap-2">
                            <Label htmlFor={`attr-${def.id}`}>
                                {def.displayName ?? def.name}
                            </Label>
                            {!def.canEdit ? (
                                <span className="text-xs text-muted-foreground">
                                    ({t('attribute.read_only', 'read only')})
                                </span>
                            ) : null}
                            {listId ? (
                                <ManageEntityListButton
                                    listId={listId}
                                    className="ml-auto"
                                />
                            ) : null}
                        </div>
                        {translatable ? (
                            <Tabs
                                value={currentLocale}
                                onValueChange={setCurrentLocale}
                                className="mb-2"
                            >
                                <TabsList className="h-8">
                                    {locales.map(l => (
                                        <TabsTrigger
                                            key={l}
                                            value={l}
                                            className="h-6 px-2 text-xs"
                                        >
                                            <Flag locale={l} /> {l}
                                            <LocaleErrorMark
                                                errors={defErrors}
                                                locale={l}
                                                value={attributes[def.id]?.[l]}
                                            />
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
                                        <LocaleErrorMark
                                            errors={defErrors}
                                            locale={NO_LOCALE}
                                            value={
                                                attributes[def.id]?.[NO_LOCALE]
                                            }
                                        />
                                    </TabsTrigger>
                                </TabsList>
                            </Tabs>
                        ) : def.translatable ? (
                            <Alert
                                variant="warning"
                                icon={<AlertTriangleIcon />}
                                className="mb-2 py-2"
                            >
                                {t(
                                    'attribute.no_locale',
                                    'This attribute is translatable but the workspace has no enabled locale.'
                                )}
                            </Alert>
                        ) : null}
                        <AttributeField
                            definition={def}
                            locale={locale}
                            value={attributes[def.id]?.[locale]}
                            onChange={v => onChange(def.id, locale, v)}
                            disabled={disabled || !def.canEdit}
                            errors={defErrors}
                        />
                    </div>
                );
            })}
            {more}
        </div>
    );
}

export function AttributeField({
    definition,
    locale,
    value,
    onChange,
    disabled,
    errors,
}: {
    definition: AttributeDefinition;
    locale: string;
    value: AttrValue | AttrValue[] | undefined;
    onChange: (v: AttrValue | AttrValue[] | undefined) => void;
    disabled?: boolean;
    errors?: DefinitionErrors;
}) {
    const {t} = useTranslation();
    const rtl = isRtl(locale === NO_LOCALE ? undefined : locale);
    const name = definition.displayName ?? definition.name;
    const help = getLimitsHelp(definition, t);
    const helpId = `attr-${definition.id}-help`;
    const entriesError = errors?.localeEntries[locale] ?? errors?.entries;
    const entriesErrorId = `attr-${definition.id}-entries-error`;
    // What describes every value of the field: its limits, and the error on
    // their number
    const fieldDescription = [
        entriesError ? entriesErrorId : null,
        help ? helpId : null,
    ].filter(Boolean);
    const valueErrorId = (index?: number) =>
        `attr-${definition.id}${index === undefined ? '' : `-${index}`}-error`;
    const valueAria = (item: AttrValue | undefined, errorId: string) => {
        const error = item ? errors?.values[item.id] : undefined;

        return {
            'aria-describedby':
                [error ? errorId : null, ...fieldDescription]
                    .filter(Boolean)
                    .join(' ') || undefined,
            'aria-invalid': !!error || !!entriesError,
        };
    };
    const fieldMessages = (
        <>
            <FieldError id={entriesErrorId}>{entriesError}</FieldError>
            <FieldHelp id={helpId}>{help}</FieldHelp>
        </>
    );
    // Shapes drawn over the asset: for definitions allowing them, and for
    // values that already carry some (an integration may have added them)
    const annotationButton = (
        item: AttrValue | undefined,
        onAnnotationsChange: (annotations: AssetAnnotation[]) => void,
        suffix = ''
    ) =>
        definition.annotationsEnabled || item?.annotations?.length ? (
            <AnnotationTargetButton
                targetKey={`attribute-${definition.id}-${locale}${suffix}`}
                annotations={item?.annotations ?? []}
                editable={!disabled}
                onChange={onAnnotationsChange}
                label={name}
                attributeId={
                    item && !item.id.startsWith('new-') ? item.id : undefined
                }
                disabled={disabled || !item}
                size="icon-sm"
            />
        ) : null;

    if (definition.multiple) {
        const list = (value as AttrValue[] | undefined) ?? [];

        // Enter in the last value, when filled, adds the next one (an empty
        // value is dropped on save; Enter in it goes to the next field)
        const onValueKeyDown = (e: React.KeyboardEvent) => {
            if (
                isPlainEnterInInput(e) &&
                (e.target as HTMLInputElement).value !== ''
            ) {
                e.preventDefault();
                onChange([...list, {id: `new-${shortId()}`, value: ''}]);
            }
        };

        return (
            <div className="space-y-2" data-attr-values>
                {list.map((item, i) => (
                    <div key={item.id} className="flex items-start gap-2">
                        <div className="min-w-0 flex-1" data-attr-stop>
                            <InvalidWrapper
                                item={item}
                                onCorrect={() =>
                                    onChange(
                                        list.map((x, j) =>
                                            j === i
                                                ? {
                                                      ...x,
                                                      invalid: false,
                                                      value: '',
                                                  }
                                                : x
                                        )
                                    )
                                }
                            >
                                <AttributeWidget
                                    id={`attr-${definition.id}-${i}`}
                                    definition={definition}
                                    value={item.value}
                                    onChange={v =>
                                        onChange(
                                            list.map((x, j) =>
                                                j === i ? {...x, value: v} : x
                                            )
                                        )
                                    }
                                    disabled={disabled}
                                    rtl={rtl}
                                    autoFocus={
                                        item.id.startsWith('new-') &&
                                        i === list.length - 1
                                    }
                                    onKeyDown={
                                        i === list.length - 1
                                            ? onValueKeyDown
                                            : undefined
                                    }
                                    {...valueAria(item, valueErrorId(i))}
                                />
                            </InvalidWrapper>
                            <FieldError id={valueErrorId(i)}>
                                {errors?.values[item.id]}
                            </FieldError>
                        </div>
                        {annotationButton(
                            item,
                            annotations =>
                                onChange(
                                    list.map((x, j) =>
                                        j === i ? {...x, annotations} : x
                                    )
                                ),
                            `-${item.id}`
                        )}
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            disabled={disabled}
                            onClick={() =>
                                onChange(list.filter((_, j) => j !== i))
                            }
                            aria-label={t('common.remove', 'Remove')}
                        >
                            <XIcon />
                        </Button>
                    </div>
                ))}
                <Button
                    data-attr-stop
                    data-attr-add
                    variant="outline"
                    size="sm"
                    disabled={disabled}
                    aria-describedby={fieldDescription.join(' ') || undefined}
                    onClick={() =>
                        onChange([...list, {id: `new-${shortId()}`, value: ''}])
                    }
                >
                    <PlusIcon />{' '}
                    {t('attribute.add_value', 'Add {{name}}', {
                        name: definition.displayName ?? definition.name,
                    })}
                </Button>
                {fieldMessages}
            </div>
        );
    }

    const single = value as AttrValue | undefined;
    const singleAnnotationButton = annotationButton(single, annotations =>
        onChange(
            single
                ? {...single, annotations}
                : {id: `new-${shortId()}`, value: '', annotations}
        )
    );

    const widget = (
        <div data-attr-stop>
            <InvalidWrapper
                item={single}
                onCorrect={() =>
                    onChange({
                        id: single?.id ?? `new-${shortId()}`,
                        value: '',
                        invalid: false,
                    })
                }
            >
                <AttributeWidget
                    id={`attr-${definition.id}`}
                    definition={definition}
                    value={single?.value}
                    onChange={v =>
                        onChange(
                            v === undefined || v === ''
                                ? single?.id && !single.id.startsWith('new-')
                                    ? {...single, value: undefined}
                                    : undefined
                                : {
                                      ...single,
                                      id: single?.id ?? `new-${shortId()}`,
                                      value: v,
                                  }
                        )
                    }
                    disabled={disabled}
                    rtl={rtl}
                    {...valueAria(single, valueErrorId())}
                />
            </InvalidWrapper>
            <FieldError id={valueErrorId()}>
                {single ? errors?.values[single.id] : undefined}
            </FieldError>
            {fieldMessages}
        </div>
    );

    if (!singleAnnotationButton) {
        return widget;
    }

    return (
        <div className="flex items-start gap-2">
            <div className="flex-1">{widget}</div>
            {singleAnnotationButton}
        </div>
    );
}

/**
 * Tells that the values of a language break a limit, the language shown or not.
 */
function LocaleErrorMark({
    errors,
    locale,
    value,
}: {
    errors: DefinitionErrors | undefined;
    locale: string;
    value: AttrValue | AttrValue[] | undefined;
}) {
    const {t} = useTranslation();
    if (!errors) {
        return null;
    }
    const values = Array.isArray(value) ? value : value ? [value] : [];
    if (
        !errors.localeEntries[locale] &&
        !values.some(v => errors.values[v.id])
    ) {
        return null;
    }

    return (
        <AlertTriangleIcon
            className="size-3 text-destructive"
            role="img"
            aria-label={t('attribute.limits.locale_error', 'Invalid values')}
        />
    );
}

function InvalidWrapper({
    item,
    onCorrect,
    children,
}: {
    item: AttrValue | undefined;
    onCorrect: () => void;
    children: React.ReactNode;
}) {
    const {t} = useTranslation();
    if (!item?.invalid) {
        return <>{children}</>;
    }

    return (
        <div
            className={cn(
                'rounded-md border border-warning/60 bg-warning/10 p-2'
            )}
        >
            <div className="mb-1 flex items-center gap-2 text-xs text-warning-foreground">
                <AlertTriangleIcon className="size-3.5" />
                {t('attribute.invalid_value', 'Invalid value: {{value}}', {
                    value: String(item.value),
                })}
                <Button
                    variant="outline"
                    size="sm"
                    className="ml-auto h-6 text-xs"
                    onClick={onCorrect}
                >
                    {t('attribute.correct', 'Correct')}
                </Button>
            </div>
        </div>
    );
}
