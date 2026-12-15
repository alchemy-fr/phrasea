'use client';

import {Fragment, ReactNode, useEffect, useMemo, useRef} from 'react';
import {useTranslation} from 'react-i18next';
import {
    ArrowLeftIcon,
    ChevronRightIcon,
    ClockIcon,
    CornerDownLeftIcon,
    FilterIcon,
    FolderIcon,
    ImageIcon,
    LayersIcon,
    ListIcon,
    TagIcon,
    ToggleLeftIcon,
    TrendingUpIcon,
    XIcon,
} from 'lucide-react';
import {cn} from '@alchemy/ui/utils/cn';
import {Highlight} from '@/components/ui/highlight';
import type {
    AQLQuery,
    AttributeEntity,
    RecentSearch,
    SearchSuggestion,
} from '@/types/api';
import {AttributeType} from '@/types/api';
import {isEntityField, SuggestionItem} from './suggest/filterSuggestions';
import {parseAQL} from './aql/parser';
import {
    HumanizedExpression,
    InversedExpression,
} from './conditions/SearchConditionChip';

export type SearchMenuItem =
    | {kind: 'recent'; search: RecentSearch}
    | {kind: 'popular'; suggestion: SearchSuggestion}
    | {kind: 'suggestion'; item: SuggestionItem};

type Column = {
    key: 'recent' | 'popular' | 'suggestions';
    title: string;
    entries: {item: SearchMenuItem; index: number}[];
};

/**
 * The panel under the search input, in columns: the recent searches of the
 * user, then the popular terms (empty input) or the suggestions for the text
 * typed. `items` is the flat list of the keyboard navigation, in display
 * order (left column first).
 */
export function SearchMenu({
    id,
    items,
    activeIndex,
    optionId,
    onHover,
    onSelect,
    onOpen,
    onRemoveRecent,
    onClearRecent,
}: {
    id: string;
    items: SearchMenuItem[];
    activeIndex: number;
    optionId: (index: number) => string;
    onHover: (index: number) => void;
    onSelect: (item: SearchMenuItem) => void;
    /** Opens the level of a hierarchy value */
    onOpen: (entity: AttributeEntity) => void;
    onRemoveRecent: (search: RecentSearch) => void;
    onClearRecent: () => void;
}) {
    const {t} = useTranslation();

    const columns = useMemo((): Column[] => {
        const recent: Column = {
            key: 'recent',
            title: t('search.menu.recent', 'Recent searches'),
            entries: [],
        };
        const popular: Column = {
            key: 'popular',
            title: t('search.menu.popular', 'Popular terms'),
            entries: [],
        };
        const suggestions: Column = {
            key: 'suggestions',
            title: t('search.menu.suggestions', 'Suggestions'),
            entries: [],
        };
        items.forEach((item, index) => {
            const column =
                item.kind === 'recent'
                    ? recent
                    : item.kind === 'popular'
                      ? popular
                      : suggestions;
            column.entries.push({item, index});
        });

        return [recent, popular, suggestions].filter(c => c.entries.length > 0);
    }, [items, t]);

    // A single column is the list of suggestions as it always was
    const titled = columns.length > 1 || columns[0]?.key !== 'suggestions';

    return (
        <div
            id={id}
            data-testid="search-menu"
            className={cn(
                'absolute top-full left-0 z-30 mt-1 grid max-h-[min(28rem,70vh)] w-full gap-x-2 overflow-y-auto rounded-md border bg-popover p-1 text-sm shadow-lg animate-in fade-in-0 zoom-in-95',
                columns.length > 1 && 'sm:grid-cols-2'
            )}
        >
            {columns.map(column => (
                <div key={column.key} className="min-w-0">
                    {titled ? (
                        <div className="flex items-center justify-between gap-2 px-2 pt-1.5 pb-1">
                            <span className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                {column.title}
                            </span>
                            {column.key === 'recent' ? (
                                <button
                                    type="button"
                                    className="text-xs text-muted-foreground hover:text-foreground hover:underline"
                                    data-testid="search-recent-clear"
                                    onMouseDown={e => e.preventDefault()}
                                    onClick={onClearRecent}
                                >
                                    {t('search.menu.clear_recent', 'Clear')}
                                </button>
                            ) : null}
                        </div>
                    ) : null}
                    <ul
                        role="listbox"
                        aria-label={column.title}
                        data-testid={
                            column.key === 'recent'
                                ? 'search-recent'
                                : column.key === 'popular'
                                  ? 'search-popular'
                                  : 'search-suggestions'
                        }
                    >
                        {column.entries.map(({item, index}) => {
                            const common = {
                                id: optionId(index),
                                active: index === activeIndex,
                                onHover: () => onHover(index),
                                onSelect: () => onSelect(item),
                            };
                            switch (item.kind) {
                                case 'recent':
                                    return (
                                        <RecentRow
                                            key={`recent-${item.search.id}`}
                                            {...common}
                                            search={item.search}
                                            onRemove={() =>
                                                onRemoveRecent(item.search)
                                            }
                                        />
                                    );
                                case 'popular':
                                    return (
                                        <PopularRow
                                            key={`popular-${item.suggestion.id}`}
                                            {...common}
                                            suggestion={item.suggestion}
                                        />
                                    );
                                case 'suggestion': {
                                    const previous = items[index - 1];
                                    const suggestion = item.item;

                                    return (
                                        <SuggestionRow
                                            key={itemKey(item.item)}
                                            {...common}
                                            item={item.item}
                                            separated={
                                                item.item.kind === 'text' &&
                                                previous?.kind ===
                                                    'suggestion' &&
                                                previous.item.kind === 'field'
                                            }
                                            onOpen={
                                                suggestion.kind === 'value' &&
                                                suggestion.hierarchy?.canOpen
                                                    ? () =>
                                                          onOpen(
                                                              suggestion
                                                                  .hierarchy!
                                                                  .entity
                                                          )
                                                    : undefined
                                            }
                                        />
                                    );
                                }
                            }
                        })}
                    </ul>
                </div>
            ))}
        </div>
    );
}

type RowProps = {
    id: string;
    active: boolean;
    onHover: () => void;
    onSelect: () => void;
};

/** Keyboard navigation: keeps the highlighted item visible in the panel */
function useScrollIntoView<T extends HTMLElement>(active: boolean) {
    const ref = useRef<T>(null);
    useEffect(() => {
        if (active) {
            ref.current?.scrollIntoView?.({block: 'nearest'});
        }
    }, [active]);

    return ref;
}

function MenuRow({
    id,
    active,
    onHover,
    onSelect,
    icon,
    main,
    sub,
    aside,
    testId,
}: RowProps & {
    icon: ReactNode;
    main: ReactNode;
    sub?: ReactNode;
    aside?: ReactNode;
    testId: string;
}) {
    const ref = useScrollIntoView<HTMLLIElement>(active);

    return (
        <li
            ref={ref}
            id={id}
            role="option"
            aria-selected={active}
            data-testid={testId}
            className={cn(
                'flex cursor-pointer items-center gap-2 rounded-sm px-2 py-1.5',
                active
                    ? 'bg-accent text-accent-foreground'
                    : 'hover:bg-accent/60'
            )}
            onMouseDown={e => e.preventDefault()}
            onMouseEnter={onHover}
            onClick={onSelect}
        >
            {icon}
            <span className="min-w-0 flex-1">
                <span className="block truncate">{main}</span>
                {sub ? (
                    <span className="block truncate text-xs text-muted-foreground">
                        {sub}
                    </span>
                ) : null}
            </span>
            {aside}
        </li>
    );
}

function RecentRow({
    search,
    onRemove,
    ...props
}: RowProps & {search: RecentSearch; onRemove: () => void}) {
    const {t} = useTranslation();
    const query = search.data.query?.trim();
    const conditions = (search.data.conditions ?? []).filter(
        c => !c.disabled && c.query.trim() !== ''
    );

    return (
        <MenuRow
            {...props}
            testId="search-recent-item"
            icon={<ClockIcon className={ICON_CLASS} />}
            main={
                query ? (
                    query
                ) : (
                    <span className="text-muted-foreground italic">
                        {t('search.menu.filters_only', 'Filters only')}
                    </span>
                )
            }
            sub={
                conditions.length > 0 ? (
                    <RecentConditions conditions={conditions} />
                ) : undefined
            }
            aside={
                <button
                    type="button"
                    className="shrink-0 rounded-full p-0.5 text-muted-foreground opacity-60 hover:bg-foreground/10 hover:text-foreground hover:opacity-100"
                    aria-label={t(
                        'search.menu.remove_recent',
                        'Remove from history'
                    )}
                    data-testid="search-recent-remove"
                    onMouseDown={e => e.preventDefault()}
                    onClick={e => {
                        e.stopPropagation();
                        onRemove();
                    }}
                >
                    <XIcon className="size-3.5" />
                </button>
            }
        />
    );
}

/** The active conditions of a recent search, read only */
function RecentConditions({conditions}: {conditions: AQLQuery[]}) {
    return (
        <>
            {conditions.map((c, i) => {
                const ast = parseAQL(c.query);

                return (
                    <Fragment key={`${c.id}-${i}`}>
                        {i > 0 ? ' · ' : null}
                        <InversedExpression inversed={c.inversed}>
                            {ast ? (
                                <HumanizedExpression
                                    expression={ast.expression}
                                />
                            ) : (
                                c.query
                            )}
                        </InversedExpression>
                    </Fragment>
                );
            })}
        </>
    );
}

function PopularRow({
    suggestion,
    ...props
}: RowProps & {suggestion: SearchSuggestion}) {
    return (
        <MenuRow
            {...props}
            testId="search-popular-item"
            icon={<TrendingUpIcon className={ICON_CLASS} />}
            main={suggestion.name}
            sub={suggestion.tName}
        />
    );
}

function itemKey(item: SuggestionItem): string {
    switch (item.kind) {
        case 'text':
            return `text-${item.suggestion.t}-${item.suggestion.id}`;
        case 'field':
            return `field-${item.key}`;
        case 'value':
            return `value-${item.field}-${String(item.value)}`;
        case 'raw':
            return `raw-${item.field}`;
        case 'up':
            return `up-${item.field}`;
    }
}

function SuggestionRow({
    id,
    item,
    active,
    separated,
    onHover,
    onSelect,
    onOpen,
}: RowProps & {
    item: SuggestionItem;
    separated: boolean;
    /** Opens the level of a hierarchy value */
    onOpen?: () => void;
}) {
    const {t} = useTranslation();
    const ref = useScrollIntoView<HTMLLIElement>(active);

    let icon: ReactNode;
    let main: ReactNode;
    let aside: ReactNode;
    let title: string | undefined;
    switch (item.kind) {
        case 'text':
            icon = <SuggestionIcon type={item.suggestion.t} />;
            main = (
                <Highlight text={item.suggestion.hl || item.suggestion.name} />
            );
            aside = item.suggestion.tName;
            break;
        case 'field':
            icon = <FilterIcon className={ICON_CLASS} />;
            main = <Highlight text={item.hl} />;
            aside = (
                <>
                    {item.definition.displayName}
                    <span className="ml-1 opacity-70">
                        {item.definition.builtIn
                            ? t('search.condition.built_in', 'Built-in')
                            : t('search.condition.attributes', 'Attributes')}
                    </span>
                </>
            );
            title = t('search.suggest.field_hint', 'Filter by {{name}}', {
                name: item.definition.displayName,
            });
            break;
        case 'value':
            icon =
                item.definition.type === AttributeType.Boolean ? (
                    <ToggleLeftIcon className={ICON_CLASS} />
                ) : isEntityField(item.definition) ? (
                    <TagIcon className={ICON_CLASS} />
                ) : (
                    <ListIcon className={ICON_CLASS} />
                );
            main = <Highlight text={item.hl || item.label} />;
            aside = item.definition.displayName;
            if (item.hierarchy) {
                const {path, selectable} = item.hierarchy;
                main = (
                    <span
                        className={cn(!selectable && 'text-muted-foreground')}
                    >
                        {main}
                        {path ? (
                            <span className="ml-2 text-xs text-muted-foreground">
                                {path}
                            </span>
                        ) : null}
                    </span>
                );
                title = path ? `${item.label} (${path})` : item.label;
                if (onOpen) {
                    const openLabel = t(
                        'form.entity.hierarchy_open',
                        'Show the values under {{value}}',
                        {value: item.label}
                    );
                    aside = (
                        <button
                            type="button"
                            className="rounded-sm p-0.5 hover:bg-foreground/10"
                            aria-label={openLabel}
                            title={openLabel}
                            onClick={e => {
                                e.stopPropagation();
                                onOpen();
                            }}
                        >
                            <ChevronRightIcon className="size-4" />
                        </button>
                    );
                }
            }
            break;
        case 'up':
            icon = <ArrowLeftIcon className={ICON_CLASS} />;
            main = <span className="text-muted-foreground">{item.label}</span>;
            title = t('form.entity.hierarchy_up', 'Upper level');
            aside = title;
            break;
        case 'raw':
            icon = <CornerDownLeftIcon className={ICON_CLASS} />;
            main = <span className="font-mono text-xs">{item.query}</span>;
            aside = t('search.suggest.press_enter', 'Enter');
            break;
    }

    return (
        <li
            ref={ref}
            id={id}
            role="option"
            aria-selected={active}
            title={title}
            data-testid={`search-suggestion-${item.kind}`}
            className={cn(
                'flex cursor-pointer items-center gap-2 rounded-sm px-2 py-1.5',
                active
                    ? 'bg-accent text-accent-foreground'
                    : 'hover:bg-accent/60',
                separated && 'mt-1 border-t pt-2'
            )}
            onMouseDown={e => e.preventDefault()}
            onMouseEnter={onHover}
            onClick={onSelect}
        >
            {icon}
            <span className="min-w-0 flex-1 truncate">{main}</span>
            <span className="shrink-0 text-xs text-muted-foreground">
                {aside}
            </span>
        </li>
    );
}

const ICON_CLASS = 'size-4 shrink-0 text-muted-foreground';

function SuggestionIcon({type}: {type: SearchSuggestion['t']}) {
    switch (type) {
        case 'collection':
            return <FolderIcon className={ICON_CLASS} />;
        case 'workspace':
            return <LayersIcon className={ICON_CLASS} />;
        default:
            return <ImageIcon className={ICON_CLASS} />;
    }
}
