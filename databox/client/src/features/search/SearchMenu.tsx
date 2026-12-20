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
    ScanSearchIcon,
    TagIcon,
    ToggleLeftIcon,
    TrendingUpIcon,
    XIcon,
} from 'lucide-react';
import {Kbd} from '@alchemy/ui/ui/misc';
import {cn} from '@alchemy/ui/utils/cn';
import {Highlight} from '@/components/ui/highlight';
import type {
    AQLQuery,
    AttributeEntity,
    RecentSearch,
    SearchSuggestion,
} from '@/types/api';
import {AttributeType} from '@/types/api';
import {
    isEntityField,
    SuggestionItem,
    ValueSuggestion,
} from './suggest/filterSuggestions';
import type {GroupedSuggestion} from './suggest/groupValueSuggestions';
import {parseAQL} from './aql/parser';
import {
    HumanizedExpression,
    InversedExpression,
} from './conditions/SearchConditionChip';

export type SearchMenuItem =
    | {kind: 'recent'; search: RecentSearch}
    | ({kind: 'popular'} & GroupedSuggestion)
    | {kind: 'suggestion'; item: SuggestionItem}
    /** The text typed, searched in the content of the images */
    | {kind: 'visual'; phrase: string};

/** The columns of the menu, from left to right */
const COLUMN_KEYS = ['suggestions', 'popular', 'recent'] as const;

type ColumnKey = (typeof COLUMN_KEYS)[number];

type MenuColumn = {
    key: ColumnKey;
    /** The items of the column, as indexes in the list of the menu */
    indexes: number[];
};

const COLUMN_OF: Record<SearchMenuItem['kind'], ColumnKey> = {
    suggestion: 'suggestions',
    visual: 'suggestions',
    popular: 'popular',
    recent: 'recent',
};

const COLUMN_TEST_IDS: Record<ColumnKey, string> = {
    suggestions: 'search-suggestions',
    popular: 'search-popular',
    recent: 'search-recent',
};

/** The columns having items, from left to right */
export function menuColumns(items: SearchMenuItem[]): MenuColumn[] {
    return COLUMN_KEYS.map(key => ({
        key,
        indexes: items.flatMap((item, index) =>
            COLUMN_OF[item.kind] === key ? [index] : []
        ),
    })).filter(c => c.indexes.length > 0);
}

export function menuItemKey(item: SearchMenuItem): string {
    switch (item.kind) {
        case 'recent':
            return `recent-${item.search.id}`;
        case 'popular':
            return `popular-${item.suggestion.id}`;
        case 'suggestion':
            return suggestionKey(item.item);
        case 'visual':
            return 'visual';
    }
}

/** The most attributes offered on a line, the others being only counted */
const MAX_FILTERS = 3;

function allFilters(item: SearchMenuItem): ValueSuggestion[] {
    switch (item.kind) {
        case 'recent':
        case 'visual':
            return [];
        case 'popular':
            return item.filters;
        case 'suggestion':
            return item.item.kind === 'text' ? item.item.filters : [];
    }
}

/** The attributes the value of this line can be filtered on, as displayed */
export function menuItemFilters(item: SearchMenuItem): ValueSuggestion[] {
    return allFilters(item).slice(0, MAX_FILTERS);
}

/**
 * The panel under the search input, in columns: the popular terms (empty
 * input) or the suggestions for the text typed, then the recent searches of
 * the user. `items` is the flat list of the items, in display order (left
 * column first).
 */
export function SearchMenu({
    id,
    items,
    activeIndex,
    activeFilter,
    optionId,
    onHover,
    onSelect,
    onFilter,
    onOpen,
    onRemoveRecent,
    onClearRecent,
}: {
    id: string;
    items: SearchMenuItem[];
    activeIndex: number;
    /** The attribute highlighted on the active line, -1 for the line itself */
    activeFilter: number;
    optionId: (index: number) => string;
    onHover: (index: number) => void;
    onSelect: (item: SearchMenuItem) => void;
    onFilter: (filter: ValueSuggestion) => void;
    /** Opens the level of a hierarchy value */
    onOpen: (entity: AttributeEntity) => void;
    onRemoveRecent: (search: RecentSearch) => void;
    onClearRecent: () => void;
}) {
    const {t} = useTranslation();

    const columns = useMemo(() => menuColumns(items), [items]);
    const titles: Record<ColumnKey, string> = {
        suggestions: t('search.menu.suggestions', 'Suggestions'),
        popular: t('search.menu.popular', 'Popular terms'),
        recent: t('search.menu.recent', 'Recent searches'),
    };

    // A single column is the list of suggestions as it always was
    const titled = columns.length > 1 || columns[0]?.key !== 'suggestions';
    const hasFilters = items.some(item => menuItemFilters(item).length > 0);
    const activeItem = items[activeIndex];
    const filter = activeItem && menuItemFilters(activeItem)[activeFilter];
    const filterStatusId = `${id}-filter`;

    return (
        <div
            id={id}
            data-testid="search-menu"
            className="absolute top-full left-0 z-30 mt-1 flex max-h-[min(28rem,70vh)] w-full flex-col rounded-md border bg-popover text-sm shadow-lg animate-in fade-in-0 zoom-in-95"
        >
            <div
                className={cn(
                    'grid min-h-0 gap-x-2 overflow-y-auto p-1',
                    columns.length > 1 && 'sm:grid-cols-2'
                )}
            >
                {columns.map(column => (
                    <div key={column.key} className="min-w-0">
                        {titled ? (
                            <div className="flex items-center justify-between gap-2 px-2 pt-1.5 pb-1">
                                <span className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                    {titles[column.key]}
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
                            aria-label={titles[column.key]}
                            data-testid={COLUMN_TEST_IDS[column.key]}
                        >
                            {column.indexes.map(index => {
                                const item = items[index];
                                const active = index === activeIndex;
                                const key = menuItemKey(item);
                                const filters = allFilters(item);
                                const common = {
                                    id: optionId(index),
                                    active,
                                    describedBy:
                                        active && filter
                                            ? filterStatusId
                                            : undefined,
                                    chips:
                                        filters.length > 0 ? (
                                            <FilterChips
                                                filters={filters}
                                                activeFilter={
                                                    active ? activeFilter : -1
                                                }
                                                onFilter={onFilter}
                                            />
                                        ) : undefined,
                                    onHover: () => onHover(index),
                                    onSelect: () => onSelect(item),
                                };
                                switch (item.kind) {
                                    case 'recent':
                                        return (
                                            <RecentRow
                                                key={key}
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
                                                key={key}
                                                {...common}
                                                suggestion={item.suggestion}
                                            />
                                        );
                                    case 'visual':
                                        return (
                                            <VisualRow
                                                key={key}
                                                {...common}
                                                phrase={item.phrase}
                                                separated={
                                                    column.indexes.length > 1
                                                }
                                            />
                                        );
                                    case 'suggestion': {
                                        const previous = items[index - 1];
                                        const suggestion = item.item;

                                        return (
                                            <SuggestionRow
                                                key={key}
                                                {...common}
                                                item={item.item}
                                                separated={
                                                    item.item.kind === 'text' &&
                                                    previous?.kind ===
                                                        'suggestion' &&
                                                    previous.item.kind ===
                                                        'field'
                                                }
                                                onOpen={
                                                    suggestion.kind ===
                                                        'value' &&
                                                    suggestion.hierarchy
                                                        ?.canOpen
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
            <span id={filterStatusId} role="status" className="sr-only">
                {filter
                    ? t(
                          'search.menu.filter_active',
                          'Filter: {{name}} = {{value}}',
                          {
                              name: filter.definition.displayName,
                              value: filter.label,
                          }
                      )
                    : null}
            </span>
            {hasFilters || columns.length > 1 ? (
                <div
                    className="hidden shrink-0 flex-wrap items-center gap-x-4 gap-y-1 border-t px-3 py-1.5 text-xs text-muted-foreground sm:flex"
                    data-testid="search-menu-hint"
                >
                    <span className="flex items-center gap-1.5">
                        <Kbd>↵</Kbd>
                        {t('search.menu.hint_search_all', 'Search everywhere')}
                    </span>
                    {hasFilters ? (
                        <span className="flex items-center gap-1.5">
                            <Kbd>Tab</Kbd>
                            {t(
                                'search.menu.hint_filter',
                                'Filter by attribute'
                            )}
                        </span>
                    ) : null}
                    {columns.length > 1 ? (
                        <span className="flex items-center gap-1.5">
                            <Kbd>←→</Kbd>
                            {t('search.menu.hint_columns', 'Change column')}
                        </span>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

/**
 * The attributes holding a value, each one filtering on it. They are reached
 * with Tab from the input, which keeps the focus: never focusable themselves.
 */
function FilterChips({
    filters,
    activeFilter,
    onFilter,
}: {
    filters: ValueSuggestion[];
    activeFilter: number;
    onFilter: (filter: ValueSuggestion) => void;
}) {
    const {t} = useTranslation();
    const others = filters.slice(MAX_FILTERS);

    return (
        <span className="ml-auto flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
            {filters.slice(0, MAX_FILTERS).map((filter, index) => {
                const name = filter.definition.displayName;
                const label = t(
                    'search.menu.filter_by',
                    'Filter by {{name}}: {{value}}',
                    {name, value: filter.label}
                );

                return (
                    <button
                        key={filter.field}
                        type="button"
                        tabIndex={-1}
                        className={cn(
                            'flex max-w-32 min-w-0 items-center gap-1 rounded-full border bg-background px-1.5 py-0.5 hover:bg-primary/10 hover:text-foreground',
                            index === activeFilter &&
                                'bg-primary/10 text-foreground ring-2 ring-ring/60'
                        )}
                        aria-label={label}
                        aria-current={index === activeFilter || undefined}
                        title={label}
                        data-testid="search-suggestion-filter"
                        onMouseDown={e => e.preventDefault()}
                        onClick={e => {
                            e.stopPropagation();
                            onFilter(filter);
                        }}
                    >
                        <FilterIcon className="size-3 shrink-0" />
                        <span className="truncate">{name}</span>
                    </button>
                );
            })}
            {others.length > 0 ? (
                <span
                    className="shrink-0 px-1"
                    title={others.map(f => f.definition.displayName).join(', ')}
                >
                    +{others.length}
                </span>
            ) : null}
        </span>
    );
}

type RowProps = {
    id: string;
    active: boolean;
    /** Id of the element describing the highlighted attribute */
    describedBy?: string;
    /** The attributes the line can be filtered on */
    chips?: ReactNode;
    onHover: () => void;
    onSelect: () => void;
};

/** The value takes the width it needs first, the attributes share the rest */
const MAIN_CLASS = 'min-w-0 flex-1';
const MAIN_WITH_CHIPS_CLASS = 'max-w-3/5 shrink-0';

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
    describedBy,
    chips,
    onHover,
    onSelect,
    icon,
    main,
    sub,
    aside,
    separated,
    testId,
}: RowProps & {
    icon: ReactNode;
    main: ReactNode;
    sub?: ReactNode;
    aside?: ReactNode;
    /** Set apart from the previous line */
    separated?: boolean;
    testId: string;
}) {
    const ref = useScrollIntoView<HTMLLIElement>(active);

    return (
        <li
            ref={ref}
            id={id}
            role="option"
            aria-selected={active}
            aria-describedby={describedBy}
            data-testid={testId}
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
            <span className={chips ? MAIN_WITH_CHIPS_CLASS : MAIN_CLASS}>
                <span className="block truncate">{main}</span>
                {sub ? (
                    <span className="block truncate text-xs text-muted-foreground">
                        {sub}
                    </span>
                ) : null}
            </span>
            {chips}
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
            sub={props.chips ? undefined : suggestion.tName}
        />
    );
}

function VisualRow({
    phrase,
    ...props
}: RowProps & {phrase: string; separated: boolean}) {
    const {t} = useTranslation();

    return (
        <MenuRow
            {...props}
            testId="search-visual-item"
            icon={<ScanSearchIcon className={ICON_CLASS} />}
            main={t(
                'search.menu.visual',
                'Search in the images: “{{phrase}}”',
                {
                    phrase,
                }
            )}
        />
    );
}

function suggestionKey(item: SuggestionItem): string {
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
    describedBy,
    chips,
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
            aria-describedby={describedBy}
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
            <span
                className={cn(
                    'truncate',
                    chips ? MAIN_WITH_CHIPS_CLASS : MAIN_CLASS
                )}
            >
                {main}
            </span>
            {chips ?? (
                <span className="shrink-0 text-xs text-muted-foreground">
                    {aside}
                </span>
            )}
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
